<?php

declare(strict_types=1);

use Grazulex\StrongMigrations\Analyzer\MigrationAnalyzer;
use Grazulex\StrongMigrations\Data\DatabaseContext;
use Grazulex\StrongMigrations\Data\MigrationStep;
use Grazulex\StrongMigrations\Data\Operation;
use Grazulex\StrongMigrations\Data\OperationType;
use Grazulex\StrongMigrations\Data\Severity;
use Grazulex\StrongMigrations\Data\Violation;
use Grazulex\StrongMigrations\Exceptions\DangerousOperationException;
use Grazulex\StrongMigrations\Reporters\ConsoleReporter;
use Grazulex\StrongMigrations\Reporters\JsonReporter;
use Grazulex\StrongMigrations\Rules\Common\RemoveColumnRule;
use Grazulex\StrongMigrations\Rules\MySQL\AddColumnWithDefaultRule;
use Grazulex\StrongMigrations\Rules\MySQL\SetNotNullRule as MySqlSetNotNullRule;
use Grazulex\StrongMigrations\Rules\PostgreSQL\AddColumnWithVolatileDefaultRule;
use Grazulex\StrongMigrations\Rules\PostgreSQL\AddForeignKeyRule;
use Grazulex\StrongMigrations\Rules\PostgreSQL\SetNotNullRule as PostgresSetNotNullRule;
use Grazulex\StrongMigrations\Rules\RuleEngine;
use Grazulex\StrongMigrations\Support\SafeMigrationSequence;

/**
 * @param  array<MigrationStep>  $steps
 */
function stepsCode(array $steps): string
{
    return implode("\n", array_map(fn (MigrationStep $step): string => $step->code ?? '', $steps));
}

beforeEach(function (): void {
    app()->setLocale('en');
});

it('keeps violations without steps backward compatible', function (): void {
    $violation = new Violation(
        ruleId: 'custom',
        severity: Severity::Low,
        message: 'Message',
        safeAlternative: 'Do it differently',
    );

    expect($violation->steps)->toBe([])
        ->and($violation->hasSteps())->toBeFalse()
        ->and($violation->suggestion())->toBe('Do it differently');
});

it('does not suggest steps for rules without a multi-step sequence', function (): void {
    $violation = (new RemoveColumnRule)->check(
        new Operation(type: OperationType::RemoveColumn, column: 'legacy'),
        new DatabaseContext('mysql'),
    );

    expect($violation)->not->toBeNull()
        ->and($violation?->steps)->toBe([])
        ->and($violation?->suggestion())->toBe($violation?->safeAlternative);
});

it('mysql: suggests nullable, backfill, then NOT NULL for a column with a default', function (): void {
    $operation = new Operation(
        type: OperationType::AddColumn,
        column: 'status',
        details: ['column_type' => 'string', 'has_default' => true, 'is_nullable' => false, 'has_default_not_null' => true],
    );

    $violation = (new AddColumnWithDefaultRule)->check($operation, new DatabaseContext('mysql', '5.7.40'));

    expect($violation)->not->toBeNull();

    $steps = $violation->steps;

    expect($steps)->toHaveCount(3)
        ->and($steps[0]->code)->toContain("\$table->string('status')->nullable()->default('default_value');")
        ->and($steps[0]->safetyAssured)->toBeFalse()
        ->and($steps[1]->code)->toContain("DB::table('your_table')->whereNull('status')->chunkById(1000")
        ->and($steps[1]->code)->toContain("->update(['status' => 'default_value'])")
        ->and($steps[1]->separateMigration)->toBeTrue()
        ->and($steps[2]->code)->toContain('StrongMigrations::safetyAssured(function () {')
        ->and($steps[2]->code)->toContain("\$table->string('status')->default('default_value')->nullable(false)->change();")
        ->and($steps[2]->safetyAssured)->toBeTrue();
});

it('mysql: suggests a backfill before setting NOT NULL', function (): void {
    $operation = new Operation(
        type: OperationType::SetNotNull,
        column: 'email',
        details: ['column_type' => 'string', 'has_change' => true],
    );

    $violation = (new MySqlSetNotNullRule)->check($operation, new DatabaseContext('mysql', '8.0.35'));

    expect($violation)->not->toBeNull();

    $steps = $violation->steps;

    expect($steps)->toHaveCount(3)
        ->and($steps[0]->code)->toBeNull()
        ->and($steps[0]->description)->toContain('`email`')
        ->and($steps[1]->code)->toContain("whereNull('email')")
        ->and($steps[2]->code)->toContain("\$table->string('email')->nullable(false)->change();")
        ->and($steps[2]->safetyAssured)->toBeTrue();
});

it('pgsql: suggests backfill, NOT VALID check, validation, then NOT NULL', function (): void {
    $operation = new Operation(
        type: OperationType::SetNotNull,
        table: 'users',
        column: 'email',
        details: ['column_type' => 'string', 'has_change' => true],
    );

    $violation = (new PostgresSetNotNullRule)->check($operation, new DatabaseContext('pgsql', '16.2'));

    expect($violation)->not->toBeNull();

    $code = stepsCode($violation->steps);

    expect($violation->steps)->toHaveCount(5)
        ->and($code)->toContain("DB::table('users')->whereNull('email')")
        ->and($code)->toContain("DB::statement('ALTER TABLE users ADD CONSTRAINT users_email_not_null CHECK (email IS NOT NULL) NOT VALID');")
        ->and($code)->toContain("DB::statement('ALTER TABLE users VALIDATE CONSTRAINT users_email_not_null');")
        ->and($code)->toContain("\$table->string('email')->nullable(false)->change();")
        ->and($code)->toContain("DB::statement('ALTER TABLE users DROP CONSTRAINT users_email_not_null');");

    // The check constraint must be added before it is validated.
    expect(mb_strpos($code, 'NOT VALID'))->toBeLessThan(mb_strpos($code, 'VALIDATE CONSTRAINT'));
});

it('pgsql: a nullable volatile default column gets no NOT NULL steps', function (): void {
    $operation = new Operation(
        type: OperationType::AddColumn,
        column: 'public_id',
        details: ['column_type' => 'uuid', 'is_nullable' => true, 'volatile_default' => true, 'default_expression' => 'gen_random_uuid()'],
    );

    $violation = (new AddColumnWithVolatileDefaultRule)->check($operation, new DatabaseContext('pgsql', '16.2'));

    expect($violation)->not->toBeNull();

    $steps = $violation->steps;
    $code = stepsCode($steps);

    expect($steps)->toHaveCount(3)
        ->and($steps[0]->code)->toContain("\$table->uuid('public_id')->nullable();")
        ->and($steps[1]->code)->toContain("DB::statement('ALTER TABLE your_table ALTER COLUMN public_id SET DEFAULT gen_random_uuid()');")
        ->and($steps[1]->separateMigration)->toBeFalse()
        ->and($steps[2]->code)->toContain("->update(['public_id' => DB::raw('gen_random_uuid()')])")
        ->and($code)->not->toContain('NOT VALID');
});

it('pgsql: a NOT NULL volatile default column gets the NOT NULL steps', function (): void {
    $operation = new Operation(
        type: OperationType::AddColumn,
        column: 'public_id',
        details: [
            'column_type' => 'uuid',
            'is_nullable' => false,
            'has_default_not_null' => true,
            'volatile_default' => true,
            'default_expression' => 'gen_random_uuid()',
        ],
    );

    $violation = (new AddColumnWithVolatileDefaultRule)->check($operation, new DatabaseContext('pgsql', '16.2'));

    expect($violation)->not->toBeNull();

    $code = stepsCode($violation->steps);

    expect($violation->steps)->toHaveCount(6)
        ->and($code)->toContain('CHECK (public_id IS NOT NULL) NOT VALID')
        // ->change() would drop the default set in step 2 if it was not repeated.
        ->and($code)->toContain("\$table->uuid('public_id')->default(DB::raw('gen_random_uuid()'))->nullable(false)->change();");
});

it('escapes quotes of the default expression in the generated code', function (): void {
    $operation = new Operation(
        type: OperationType::AddColumn,
        column: 'number',
        details: ['column_type' => 'integer', 'is_nullable' => true, 'volatile_default' => true, 'default_expression' => "nextval('invoice_seq')"],
    );

    $code = stepsCode(SafeMigrationSequence::addColumnWithVolatileDefault($operation));

    expect($code)->toContain("SET DEFAULT nextval(\\'invoice_seq\\')');")
        ->and($code)->toContain("DB::raw('nextval(\\'invoice_seq\\')')");
});

it('pgsql: suggests adding the column first, then a NOT VALID foreign key', function (): void {
    $operation = new Operation(
        type: OperationType::AddForeignKey,
        column: 'user_id',
        details: ['column_type' => 'foreignId', 'constrained' => true, 'referenced_table' => null],
    );

    $violation = (new AddForeignKeyRule)->check($operation, new DatabaseContext('pgsql', '16.2'));

    expect($violation)->not->toBeNull();

    $steps = $violation->steps;

    expect($steps)->toHaveCount(3)
        ->and($steps[0]->code)->toContain("\$table->foreignId('user_id')->nullable();")
        ->and($steps[1]->code)->toContain('ADD CONSTRAINT your_table_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) NOT VALID')
        ->and($steps[1]->separateMigration)->toBeFalse()
        ->and($steps[2]->code)->toContain('VALIDATE CONSTRAINT your_table_user_id_foreign')
        ->and($steps[2]->separateMigration)->toBeTrue();
});

it('pgsql: a plain foreign() call only gets the constraint steps', function (): void {
    $operation = new Operation(
        type: OperationType::AddForeignKey,
        column: 'author_id',
    );

    $steps = SafeMigrationSequence::addForeignKeyPostgres($operation);

    expect($steps)->toHaveCount(2)
        ->and($steps[0]->code)->toContain('REFERENCES other_table (id) NOT VALID')
        ->and($steps[0]->separateMigration)->toBeTrue();
});

it('uses the referenced table of constrained()', function (): void {
    $operation = new Operation(
        type: OperationType::AddForeignKey,
        column: 'author_id',
        details: ['column_type' => 'foreignId', 'constrained' => true, 'referenced_table' => 'users'],
    );

    expect(stepsCode(SafeMigrationSequence::addForeignKeyPostgres($operation)))
        ->toContain('FOREIGN KEY (author_id) REFERENCES users (id) NOT VALID');
});

it('builds the steps from an analyzed migration', function (): void {
    $code = <<<'PHP'
    <?php
    use Illuminate\Database\Migrations\Migration;
    use Illuminate\Database\Schema\Blueprint;
    use Illuminate\Support\Facades\Schema;

    return new class extends Migration {
        public function up(): void
        {
            Schema::table('users', function (Blueprint $table) {
                $table->string('email')->nullable(false)->change();
            });
        }
    };
    PHP;

    $engine = new RuleEngine;
    $engine->addRule(new PostgresSetNotNullRule);

    $violations = $engine->check((new MigrationAnalyzer)->analyzeCode($code), new DatabaseContext('pgsql', '16.2'));

    expect($violations)->toHaveCount(1)
        ->and($violations[0]->hasSteps())->toBeTrue()
        ->and(stepsCode($violations[0]->steps))->toContain("\$table->string('email')->nullable(false)->change();");
});

it('renders the sequence with numbered steps', function (): void {
    $rendered = SafeMigrationSequence::render([
        new MigrationStep(description: 'First', code: "line 1\nline 2"),
        new MigrationStep(description: 'Second', separateMigration: false),
    ]);

    expect($rendered)->toBe(implode("\n", [
        'Safe migration sequence:',
        '',
        'Step 1 - First [own migration]',
        '',
        '    line 1',
        '    line 2',
        '',
        'Step 2 - Second',
    ]));
});

it('renders the sequence in the application locale', function (): void {
    app()->setLocale('fr');

    $rendered = SafeMigrationSequence::render([new MigrationStep(description: 'Premiere')]);

    expect($rendered)->toContain('Sequence de migration sure :')
        ->and($rendered)->toContain('Etape 1 - Premiere [migration separee]');
});

it('shows the sequence in console output and in the block mode exception', function (): void {
    $violation = (new PostgresSetNotNullRule)->check(
        new Operation(type: OperationType::SetNotNull, column: 'email', details: ['column_type' => 'string']),
        new DatabaseContext('pgsql', '16.2'),
    );

    expect($violation)->not->toBeNull();

    $console = (new ConsoleReporter)->report([$violation], 'migration.php');
    $exception = DangerousOperationException::fromViolations([$violation], 'migration.php');

    expect($console)->toContain('Safe migration sequence:')
        ->and($console)->toContain('Step 1 - ')
        ->and($exception->getMessage())->toContain('Safe migration sequence:')
        ->and($exception->getMessage())->toContain('VALIDATE CONSTRAINT your_table_email_not_null');
});

it('exposes the steps in json output', function (): void {
    $violation = new Violation(
        ruleId: 'set_not_null_pgsql',
        severity: Severity::High,
        message: 'Message',
        safeAlternative: 'Alternative',
        steps: [new MigrationStep(description: 'Backfill', code: 'DB::table(...)', separateMigration: true, safetyAssured: false)],
    );

    $data = json_decode((new JsonReporter)->report([$violation], 'migration.php'), true);

    expect($data['violations'][0]['safe_alternative'])->toBe('Alternative')
        ->and($data['violations'][0]['steps'])->toBe([
            ['description' => 'Backfill', 'code' => 'DB::table(...)', 'separate_migration' => true, 'safety_assured' => false],
        ]);
});

it('outputs an empty steps list in json when no sequence is suggested', function (): void {
    $violation = new Violation(ruleId: 'raw_sql', severity: Severity::Warning, message: 'Message');

    $data = json_decode((new JsonReporter)->report([$violation], 'migration.php'), true);

    expect($data['violations'][0]['steps'])->toBe([]);
});
