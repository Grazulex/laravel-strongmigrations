<?php

declare(strict_types=1);

use Grazulex\StrongMigrations\Exceptions\DangerousOperationException;
use Illuminate\Database\Events\MigrationStarted;

function modeDispatch(mixed $mode): ?Throwable
{
    config()->set('strong-migrations.mode', $mode);

    $file = sys_get_temp_dir().'/2030_01_01_000000_mode_'.uniqid().'.php';
    file_put_contents($file, <<<'PHP'
    <?php
    use Illuminate\Database\Migrations\Migration;
    use Illuminate\Database\Schema\Blueprint;
    use Illuminate\Support\Facades\Schema;

    return new class extends Migration {
        public function up(): void
        {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('email');
            });
        }
    };
    PHP);

    try {
        event(new MigrationStarted(require $file, 'up'));

        return null;
    } catch (DangerousOperationException $exception) {
        return $exception;
    } finally {
        unlink($file);
    }
}

it('blocks in block mode and with any value other than warn', function (mixed $mode): void {
    expect(modeDispatch($mode))->toBeInstanceOf(DangerousOperationException::class);
})->with(['block', 'BLOCK', 'blocking', 'warning', '', null, true, 1]);

it('only lets the migration run in warn mode', function (string $mode): void {
    expect(modeDispatch($mode))->toBeNull();
})->with(['warn', 'WARN', ' warn ']);
