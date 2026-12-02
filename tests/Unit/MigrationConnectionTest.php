<?php

declare(strict_types=1);

use Grazulex\StrongMigrations\Exceptions\DangerousOperationException;
use Illuminate\Database\Events\MigrationStarted;

function connectionMigration(?string $connection): object
{
    $property = $connection === null ? '' : "protected \$connection = '{$connection}';";
    $file = sys_get_temp_dir().'/2030_01_01_000000_connection_'.uniqid().'.php';
    file_put_contents($file, <<<PHP
    <?php
    use Illuminate\Database\Migrations\Migration;
    use Illuminate\Database\Schema\Blueprint;
    use Illuminate\Support\Facades\Schema;

    return new class extends Migration {
        {$property}

        public function up(): void
        {
            Schema::table('orders', function (Blueprint \$table) {
                \$table->index('customer_id');
            });
        }
    };
    PHP);

    $GLOBALS['connection_migration_files'][] = $file;

    return require $file;
}

afterEach(function (): void {
    foreach ($GLOBALS['connection_migration_files'] ?? [] as $file) {
        @unlink($file);
    }

    $GLOBALS['connection_migration_files'] = [];
});

beforeEach(function (): void {
    // A PostgreSQL connection that is never opened: the driver name is read
    // from the configuration, and timeouts are disabled.
    config()->set('database.connections.reporting', [
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'database' => 'reporting',
        'username' => 'app',
        'password' => '',
    ]);
    config()->set('strong-migrations.timeouts', ['statement_timeout' => null, 'lock_timeout' => null, 'lock_wait_timeout' => null]);
});

it('checks a migration with the driver of its own connection', function (): void {
    expect(fn () => event(new MigrationStarted(connectionMigration('reporting'), 'up')))
        ->toThrow(DangerousOperationException::class, 'add_index_non_concurrent');
});

it('checks a migration without connection with the default connection driver', function (): void {
    // The default test connection is SQLite: no PostgreSQL rule applies.
    event(new MigrationStarted(connectionMigration(null), 'up'));

    expect(true)->toBeTrue();
});

it('lets database_driver override the migration connection driver', function (): void {
    config()->set('strong-migrations.database_driver', 'sqlite');

    event(new MigrationStarted(connectionMigration('reporting'), 'up'));

    expect(true)->toBeTrue();
});
