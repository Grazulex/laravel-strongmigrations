<?php

declare(strict_types=1);

use Grazulex\StrongMigrations\Data\DatabaseContext;
use Grazulex\StrongMigrations\Data\Operation;
use Grazulex\StrongMigrations\Data\OperationType;
use Grazulex\StrongMigrations\Rules\Common\RemoveColumnRule;

it('does not ship config keys that are never read', function (string $key): void {
    $config = require __DIR__.'/../../config/strong-migrations.php';

    expect($config)->toBeArray()->not->toHaveKey($key);
})->with(['safe_by_default', 'table_size_threshold', 'locale']);

it('ships only the supported config keys', function (): void {
    $config = require __DIR__.'/../../config/strong-migrations.php';

    expect(array_keys($config))->toBe([
        'enabled',
        'mode',
        'database_driver',
        'database_version',
        'start_after',
        'disabled_checks',
        'timeouts',
    ]);
});

it('writes violation messages in the application locale', function (): void {
    $rule = new RemoveColumnRule;
    $operation = new Operation(type: OperationType::RemoveColumn, column: 'legacy');
    $context = new DatabaseContext('mysql');

    app()->setLocale('en');
    $english = $rule->check($operation, $context);

    app()->setLocale('fr');
    $french = $rule->check($operation, $context);

    expect($english)->not->toBeNull()
        ->and($english?->message)->toContain('Removing column `legacy`')
        ->and($french)->not->toBeNull()
        ->and($french?->message)->toContain('Supprimer la colonne `legacy`');
});
