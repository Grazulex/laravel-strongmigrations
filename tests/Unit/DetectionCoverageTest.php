<?php

declare(strict_types=1);

use Grazulex\StrongMigrations\Analyzer\MigrationAnalyzer;
use Grazulex\StrongMigrations\Data\DatabaseContext;
use Grazulex\StrongMigrations\Data\Operation;
use Grazulex\StrongMigrations\Data\OperationType;
use Grazulex\StrongMigrations\Data\Violation;
use Grazulex\StrongMigrations\Rules\RuleEngine;

function coverageMigration(string $body, string $uses = "use Illuminate\\Support\\Facades\\Schema;\nuse Illuminate\\Support\\Facades\\DB;"): string
{
    return "<?php\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\n{$uses}\n\nreturn new class extends Migration {\n    public function up(): void\n    {\n        {$body}\n    }\n};\n";
}

/**
 * @return array<string>
 */
function coverageRuleIds(string $code, string $driver): array
{
    $operations = (new MigrationAnalyzer)->analyzeCode($code);

    return array_map(
        static fn (Violation $v): string => $v->ruleId,
        app(RuleEngine::class)->check($operations, new DatabaseContext($driver)),
    );
}

/**
 * @return array<Operation>
 */
function coverageOperations(string $code): array
{
    return (new MigrationAnalyzer)->analyzeCode($code);
}

it('reports dangerous calls on aliased facades', function (string $body, string $uses, string $rule): void {
    expect(coverageRuleIds(coverageMigration($body, $uses), 'mysql'))->toContain($rule);
})->with([
    'Schema alias drop' => ["S::drop('users');", 'use Illuminate\Support\Facades\Schema as S;', 'create_table_force'],
    'Schema alias rename' => ["S::rename('users', 'accounts');", 'use Illuminate\Support\Facades\Schema as S;', 'rename_table'],
    'fully qualified Schema' => ["\\Illuminate\\Support\\Facades\\Schema::dropIfExists('users');", '', 'create_table_force'],
    'DB alias statement' => ["Database::statement('DROP TABLE users');", 'use Illuminate\Support\Facades\DB as Database;', 'raw_sql'],
    'safetyAssured alias still honoured' => ["SM::safetyAssured(fn () => null); Schema::drop('users');", "use Grazulex\\StrongMigrations\\StrongMigrations as SM;\nuse Illuminate\\Support\\Facades\\Schema;", 'create_table_force'],
]);

it('honours safetyAssured imported under an alias', function (): void {
    $code = coverageMigration(
        "SM::safetyAssured(function () { Schema::drop('users'); });",
        "use Grazulex\\StrongMigrations\\StrongMigrations as SM;\nuse Illuminate\\Support\\Facades\\Schema;",
    );

    expect(coverageRuleIds($code, 'mysql'))->toBe([]);
});

it('reports raw SQL run through a connection object', function (string $body): void {
    expect(coverageRuleIds(coverageMigration($body), 'pgsql'))->toContain('raw_sql');
})->with([
    "DB::connection('pgsql')->statement('DROP TABLE users');",
    "DB::connection()->unprepared('ALTER TABLE users DROP COLUMN email');",
    "DB::connection()->affectingStatement('ALTER TABLE users DROP COLUMN email');",
    "Schema::getConnection()->statement('DROP TABLE users');",
    "Schema::connection('pgsql')->getConnection()->statement('DROP TABLE users');",
    "DB::connection()->getPdo()->exec('DROP TABLE users');",
    "DB::getPdo()->exec('DROP TABLE users');",
    "DB::affectingStatement('ALTER TABLE users DROP COLUMN email');",
]);

it('reports DDL passed to raw data or read queries', function (string $body): void {
    expect(coverageRuleIds(coverageMigration($body), 'mysql'))->toContain('raw_sql');
})->with([
    "DB::update('ALTER TABLE users DROP COLUMN email');",
    "DB::delete('DROP TABLE users');",
    "DB::insert('TRUNCATE users');",
    "DB::select('DROP TABLE users');",
    "DB::connection()->update('ALTER TABLE users DROP COLUMN email');",
]);

it('does not report plain data or read queries as raw SQL', function (string $body): void {
    expect(coverageRuleIds(coverageMigration($body), 'mysql'))->not->toContain('raw_sql');
})->with([
    "DB::update('UPDATE users SET active = 1');",
    "DB::insert('INSERT INTO settings (name) VALUES (?)', ['x']);",
    "DB::delete('DELETE FROM sessions');",
    "DB::select('SELECT 1');",
    "DB::connection()->table('users')->update(['active' => 1]);",
]);

it('treats raw data queries as data operations for the backfill rule', function (): void {
    $code = coverageMigration("Schema::table('users', function (Blueprint \$table) { \$table->string('nickname')->nullable(); });\nDB::update('UPDATE users SET nickname = name');");

    expect(coverageRuleIds($code, 'mysql'))->toContain('backfill_in_migration');
});

it('reports columns dropped through Blueprint helpers', function (string $call, array $columns): void {
    $operations = coverageOperations(coverageMigration("Schema::table('users', function (Blueprint \$table) { \$table->{$call}; });"));

    $removed = array_values(array_filter($operations, static fn (Operation $op): bool => $op->type === OperationType::RemoveColumn));

    expect(array_map(static fn (Operation $op): ?string => $op->column, $removed))->toBe($columns)
        ->and($removed[0]->table)->toBe('users');
})->with([
    'dropTimestamps' => ['dropTimestamps()', ['created_at', 'updated_at']],
    'dropTimestampsTz' => ['dropTimestampsTz()', ['created_at', 'updated_at']],
    'dropSoftDeletes' => ['dropSoftDeletes()', ['deleted_at']],
    'dropSoftDeletes custom' => ["dropSoftDeletes('archived_at')", ['archived_at']],
    'dropSoftDeletesTz' => ['dropSoftDeletesTz()', ['deleted_at']],
    'dropRememberToken' => ['dropRememberToken()', ['remember_token']],
    'dropMorphs' => ["dropMorphs('owner')", ['owner_type', 'owner_id']],
    'dropNullableMorphs' => ["dropNullableMorphs('owner')", ['owner_type', 'owner_id']],
]);

it('reports Schema::dropColumns()', function (): void {
    $operations = coverageOperations(coverageMigration("Schema::dropColumns('users', ['email', 'phone']);"));

    expect(array_map(static fn (Operation $op): array => [$op->type, $op->table, $op->column], $operations))->toBe([
        [OperationType::RemoveColumn, 'users', 'email'],
        [OperationType::RemoveColumn, 'users', 'phone'],
    ]);
    expect(coverageRuleIds(coverageMigration("Schema::connection('mysql')->dropColumns('users', 'email');"), 'mysql'))->toBe(['remove_column']);
});

it('reports Blueprint drop() and rename() and Schema::dropAll*()', function (string $body, string $rule): void {
    expect(coverageRuleIds(coverageMigration($body), 'mysql'))->toContain($rule);
})->with([
    ["Schema::table('users', function (Blueprint \$table) { \$table->drop(); });", 'create_table_force'],
    ["Schema::table('users', function (Blueprint \$table) { \$table->dropIfExists(); });", 'create_table_force'],
    ["Schema::table('users', function (Blueprint \$table) { \$table->rename('accounts'); });", 'rename_table'],
    ['Schema::dropAllTables();', 'create_table_force'],
    ['Schema::dropAllViews();', 'create_table_force'],
    ['Schema::dropAllTypes();', 'create_table_force'],
]);

it('names the table of Blueprint drop() and rename()', function (): void {
    $drop = coverageOperations(coverageMigration("Schema::table('users', function (Blueprint \$table) { \$table->drop(); });"));
    $rename = coverageOperations(coverageMigration("Schema::table('users', function (Blueprint \$table) { \$table->rename('accounts'); });"));

    expect($drop[0]->type)->toBe(OperationType::DropTable)
        ->and($drop[0]->table)->toBe('users')
        ->and($rename[0]->details)->toBe(['from' => 'users', 'to' => 'accounts']);
});

it('does not double count Schema::connection()->drop()', function (): void {
    $operations = coverageOperations(coverageMigration("Schema::connection('mysql')->drop('users');"));

    expect($operations)->toHaveCount(1);
});

it('reports operations written in arrow functions', function (string $body, string $driver, string $rule): void {
    expect(coverageRuleIds(coverageMigration($body), $driver))->toContain($rule);
})->with([
    'change' => ["Schema::table('users', fn (Blueprint \$table) => \$table->string('email', 100)->change());", 'mysql', 'change_column_type'],
    'index' => ["Schema::table('users', fn (Blueprint \$table) => \$table->index('email'));", 'pgsql', 'add_index_non_concurrent'],
    'unique' => ["Schema::table('users', fn (Blueprint \$table) => \$table->unique('email'));", 'pgsql', 'add_unique_constraint'],
    'foreign key' => ["Schema::table('posts', fn (Blueprint \$table) => \$table->foreignId('user_id')->constrained());", 'pgsql', 'add_foreign_key'],
    'not null' => ["Schema::table('users', fn (Blueprint \$table) => \$table->string('email')->nullable(false)->change());", 'mysql', 'set_not_null_mysql'],
]);

it('still skips index rules in arrow functions inside Schema::create', function (): void {
    $code = coverageMigration("Schema::create('users', fn (Blueprint \$table) => \$table->index('email'));");

    expect(coverageRuleIds($code, 'pgsql'))->toBe([]);
});

it('reports a type change whatever the column type', function (string $definition): void {
    $code = coverageMigration("Schema::table('users', function (Blueprint \$table) { \$table->{$definition}->change(); });");

    expect(coverageRuleIds($code, 'mysql'))->toContain('change_column_type');
})->with([
    "json('payload')",
    "jsonb('payload')",
    "ipAddress('ip')",
    "macAddress('mac')",
    "foreignId('team_id')",
    "geometry('area')",
    "string('email', 100)->index()",
    "string('email', 100)->unique()",
]);

it('keeps reporting the index added in a change() chain', function (): void {
    $code = coverageMigration("Schema::table('users', function (Blueprint \$table) { \$table->string('email', 100)->unique()->change(); });");

    expect(coverageRuleIds($code, 'pgsql'))->toContain('change_column_type')
        ->and(coverageRuleIds($code, 'pgsql'))->toContain('add_unique_constraint');
});

it('reports other index kinds added to an existing PostgreSQL table', function (string $call, string $type): void {
    $code = coverageMigration("Schema::table('users', function (Blueprint \$table) { \$table->{$call}; });");
    $operations = coverageOperations($code);

    expect($operations[0]->type)->toBe(OperationType::AddIndex)
        ->and($operations[0]->details['index_type'])->toBe($type)
        ->and(coverageRuleIds($code, 'pgsql'))->toBe(['add_index_non_concurrent']);
})->with([
    ["fullText('body')", 'fulltext'],
    ["primary('uuid')", 'primary'],
    ["spatialIndex('location')", 'spatial'],
    ["rawIndex('lower(email)', 'users_email_lower')", 'raw'],
    ["uuid('public_id')->primary()", 'primary'],
    ["text('body')->fulltext()", 'fulltext'],
]);

it('does not report other index kinds inside Schema::create', function (): void {
    $code = coverageMigration("Schema::create('users', function (Blueprint \$table) { \$table->uuid('id'); \$table->primary('id'); \$table->fullText('bio'); });");

    expect(coverageRuleIds($code, 'pgsql'))->toBe([]);
});

it('does not apply wide_index to primary keys', function (): void {
    $code = coverageMigration("Schema::table('users', function (Blueprint \$table) { \$table->primary(['a', 'b', 'c', 'd']); });");

    expect(coverageRuleIds($code, 'mysql'))->toBe([]);
});
