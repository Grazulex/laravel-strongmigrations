<?php

declare(strict_types=1);

use Grazulex\StrongMigrations\Analyzer\MigrationAnalyzer;
use Grazulex\StrongMigrations\Data\DatabaseContext;
use Grazulex\StrongMigrations\Data\MigrationStep;
use Grazulex\StrongMigrations\Data\Violation;
use Grazulex\StrongMigrations\Rules\RuleEngine;

/**
 * @return array<MigrationStep>
 */
function definitionSteps(string $statement, string $ruleId, DatabaseContext $context): array
{
    $code = "<?php\nuse Illuminate\\Support\\Facades\\DB;\nuse Illuminate\\Support\\Facades\\Schema;\n\nSchema::table('invoices', function (Blueprint \$table) {\n    {$statement}\n});\n";
    $violations = app(RuleEngine::class)->check((new MigrationAnalyzer)->analyzeCode($code), $context);
    $matching = array_values(array_filter($violations, static fn (Violation $v): bool => $v->ruleId === $ruleId));

    expect($matching)->toHaveCount(1);

    return $matching[0]->steps;
}

function definitionLastCode(array $steps): string
{
    return (string) end($steps)->code;
}

it('mysql NOT NULL: keeps precision, unsigned and default of the changed column', function (): void {
    $steps = definitionSteps(
        "\$table->decimal('amount', 12, 4)->unsigned()->default(0)->nullable(false)->change();",
        'set_not_null_mysql',
        new DatabaseContext('mysql', '8.0.35'),
    );

    expect(definitionLastCode($steps))->toContain("\$table->decimal('amount', 12, 4)->unsigned()->default(0)->nullable(false)->change();")
        ->and($steps[1]->code)->toContain("->update(['amount' => 0])");
});

it('mysql NOT NULL: keeps length, charset, collation and comment', function (): void {
    $steps = definitionSteps(
        "\$table->string('code', 1000)->charset('utf8mb4')->collation('utf8mb4_bin')->comment('External code')->nullable(false)->change();",
        'set_not_null_mysql',
        new DatabaseContext('mysql', '8.0.35'),
    );

    expect(definitionLastCode($steps))->toContain("\$table->string('code', 1000)->charset('utf8mb4')->collation('utf8mb4_bin')->comment('External code')->nullable(false)->change();");
});

it('mysql NOT NULL: keeps enum values and named arguments', function (): void {
    $steps = definitionSteps(
        "\$table->enum('status', ['draft', 'sent'])->default('draft')->nullable(false)->change();",
        'set_not_null_mysql',
        new DatabaseContext('mysql', '8.0.35'),
    );

    expect(definitionLastCode($steps))->toContain("\$table->enum('status', ['draft', 'sent'])->default('draft')->nullable(false)->change();");

    $named = definitionSteps(
        "\$table->decimal('total', total: 10, places: 3)->nullable(false)->change();",
        'set_not_null_mysql',
        new DatabaseContext('mysql', '8.0.35'),
    );

    expect(definitionLastCode($named))->toContain("\$table->decimal('total', total: 10, places: 3)->nullable(false)->change();");
});

it('pgsql NOT NULL: keeps the definition and the default', function (): void {
    $steps = definitionSteps(
        "\$table->string('status', 20)->default('active')->nullable(false)->change();",
        'set_not_null_pgsql',
        new DatabaseContext('pgsql', '16.2'),
    );

    expect(definitionLastCode($steps))->toContain("\$table->string('status', 20)->default('active')->nullable(false)->change();");
});

it('mysql add column with default: uses the declared definition and default value', function (): void {
    $steps = definitionSteps(
        "\$table->decimal('rate', 5, 3)->default(1.5);",
        'add_column_with_default',
        new DatabaseContext('mysql', '5.7.40'),
    );

    expect($steps[0]->code)->toContain("\$table->decimal('rate', 5, 3)->nullable()->default(1.5);")
        ->and($steps[1]->code)->toContain("->update(['rate' => 1.5])")
        ->and($steps[2]->code)->toContain("\$table->decimal('rate', 5, 3)->default(1.5)->nullable(false)->change();");
});

it('pgsql volatile default: keeps the volatile default in the final change()', function (): void {
    $steps = definitionSteps(
        "\$table->uuid('public_id')->default(DB::raw('gen_random_uuid()'));",
        'add_column_volatile_default',
        new DatabaseContext('pgsql', '16.2'),
    );

    expect(definitionLastCode($steps))->toContain("\$table->uuid('public_id')->default(DB::raw('gen_random_uuid()'))->nullable(false)->change();");
});

it('pgsql foreign key: keeps the referenced column and the ON DELETE / ON UPDATE actions', function (): void {
    $steps = definitionSteps(
        "\$table->foreign('team_uuid')->references('uuid')->on('teams')->cascadeOnDelete()->onUpdate('restrict');",
        'add_foreign_key',
        new DatabaseContext('pgsql', '16.2'),
    );

    expect($steps[0]->code)->toContain('FOREIGN KEY (team_uuid) REFERENCES teams (uuid) ON DELETE CASCADE ON UPDATE RESTRICT NOT VALID');

    $constrained = definitionSteps(
        "\$table->foreignId('owner_id')->constrained('users', 'legacy_id')->nullOnDelete();",
        'add_foreign_key',
        new DatabaseContext('pgsql', '16.2'),
    );

    expect($constrained[0]->code)->toContain("\$table->foreignId('owner_id')->nullable();")
        ->and($constrained[1]->code)->toContain('REFERENCES users (legacy_id) ON DELETE SET NULL NOT VALID');
});

it('ignores a foreign key action that is not a plain SQL keyword', function (): void {
    $steps = definitionSteps(
        "\$table->foreign('user_id')->references('id')->on('users')->onDelete('cascade; drop table users');",
        'add_foreign_key',
        new DatabaseContext('pgsql', '16.2'),
    );

    expect($steps[0]->code)->toContain('REFERENCES users (id) NOT VALID')
        ->and($steps[0]->code)->not->toContain('drop table');
});
