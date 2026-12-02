<?php

declare(strict_types=1);

use Grazulex\StrongMigrations\Analyzer\MigrationAnalyzer;
use Grazulex\StrongMigrations\Data\DatabaseContext;
use Grazulex\StrongMigrations\Data\Operation;
use Grazulex\StrongMigrations\Data\OperationType;
use Grazulex\StrongMigrations\Data\Severity;
use Grazulex\StrongMigrations\Data\Violation;
use Grazulex\StrongMigrations\Exceptions\DangerousOperationException;
use Grazulex\StrongMigrations\Rules\RuleEngine;
use Grazulex\StrongMigrations\StrongMigrations;
use Illuminate\Database\Events\MigrationStarted;

beforeEach(function (): void {
    StrongMigrations::reset();
});

afterEach(function (): void {
    StrongMigrations::reset();
});

function customCheckIndexOperation(): Operation
{
    return new Operation(type: OperationType::AddIndex, details: ['columns' => ['email'], 'column_count' => 1]);
}

it('runs custom checks and turns StrongMigrations::stop() into a violation', function (): void {
    StrongMigrations::addCheck(function (Operation $operation, DatabaseContext $context): void {
        if ($operation->type === OperationType::AddIndex) {
            StrongMigrations::stop('Indexes need a DBA review.');
        }
    });

    $violations = (new RuleEngine)->check([customCheckIndexOperation()], new DatabaseContext('mysql'));

    expect($violations)->toHaveCount(1)
        ->and($violations[0]->ruleId)->toBe('custom_check')
        ->and($violations[0]->severity)->toBe(Severity::High)
        ->and($violations[0]->message)->toBe('Indexes need a DBA review.');
});

it('passes the operation and the database context to custom checks', function (): void {
    $seen = [];
    StrongMigrations::addCheck(function (Operation $operation, DatabaseContext $context) use (&$seen): void {
        $seen[] = [$operation->type, $context->driver];
    });

    (new RuleEngine)->check([customCheckIndexOperation()], new DatabaseContext('pgsql'));

    expect($seen)->toBe([[OperationType::AddIndex, 'pgsql']]);
});

it('accepts violations returned by custom checks', function (): void {
    StrongMigrations::addCheck(fn (Operation $operation): Violation => new Violation('team_rule', Severity::Medium, 'Returned violation'));
    StrongMigrations::addCheck(fn (Operation $operation): array => [new Violation('team_rule_2', Severity::Low, 'Second')]);
    StrongMigrations::addCheck(fn (Operation $operation): null => null);

    $violations = (new RuleEngine)->check([customCheckIndexOperation()], new DatabaseContext('mysql'));

    expect(array_map(static fn (Violation $v): string => $v->ruleId, $violations))->toBe(['team_rule', 'team_rule_2']);
});

it('does not run custom checks on operations inside safetyAssured', function (): void {
    $calls = 0;
    StrongMigrations::addCheck(function () use (&$calls): void {
        $calls++;
    });

    $operation = new Operation(type: OperationType::AddIndex, insideSafetyAssured: true);

    expect((new RuleEngine)->check([$operation], new DatabaseContext('mysql')))->toBe([])
        ->and($calls)->toBe(0);
});

it('skips custom checks when custom_check is disabled', function (): void {
    StrongMigrations::addCheck(fn () => StrongMigrations::stop('nope'));

    $engine = new RuleEngine;
    $engine->setDisabledChecks(['custom_check']);

    expect($engine->check([customCheckIndexOperation()], new DatabaseContext('mysql')))->toBe([]);
});

it('lets other exceptions thrown by a custom check propagate', function (): void {
    StrongMigrations::addCheck(fn () => throw new LogicException('broken check'));

    (new RuleEngine)->check([customCheckIndexOperation()], new DatabaseContext('mysql'));
})->throws(LogicException::class, 'broken check');

it('blocks a migration rejected by a custom check', function (): void {
    StrongMigrations::addCheck(function (Operation $operation): void {
        if ($operation->type === OperationType::AddIndex) {
            StrongMigrations::stop('Indexes need a DBA review.');
        }
    });

    $file = sys_get_temp_dir().'/2030_01_01_000000_custom_check_'.uniqid().'.php';
    file_put_contents($file, <<<'PHP'
    <?php
    use Illuminate\Database\Migrations\Migration;
    use Illuminate\Database\Schema\Blueprint;
    use Illuminate\Support\Facades\Schema;

    return new class extends Migration {
        public function up(): void
        {
            Schema::table('users', function (Blueprint $table) {
                $table->index('email');
            });
        }
    };
    PHP);

    try {
        expect(fn () => event(new MigrationStarted(require $file, 'up')))
            ->toThrow(DangerousOperationException::class, '[custom_check] Indexes need a DBA review.');
    } finally {
        unlink($file);
    }
});

it('reports custom check violations through the container rule engine', function (): void {
    StrongMigrations::addCheck(function (Operation $operation): void {
        StrongMigrations::stop('Custom policy violated.');
    });

    $operations = (new MigrationAnalyzer)->analyzeCode(<<<'PHP'
    <?php
    Schema::table('users', function (Blueprint $table) {
        $table->index('email');
    });
    PHP);

    expect(app(RuleEngine::class)->check($operations, new DatabaseContext('sqlite')))->toHaveCount(1);
});
