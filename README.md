# Laravel Strong Migrations

> [!TIP]
> **What Laravel Strong Migrations does for you** — Catch the migration that would lock your `users` table for ten minutes *before* it reaches production. Static analysis of your migrations with database-specific rules, in `block` or `warn` mode, ready for CI.
>
> **This package is free and maintained on my own time.** If it saves you hours, a small contribution helps me keep it going:
> [💖 GitHub Sponsors](https://github.com/sponsors/Grazulex) · [☕ Buy Me a Coffee](https://buymeacoffee.com/grazulex) · [PayPal](https://paypal.me/strauven)

[![Tests](https://github.com/grazulex/laravel-strongmigrations/actions/workflows/tests.yml/badge.svg)](https://github.com/grazulex/laravel-strongmigrations/actions/workflows/tests.yml)
[![Code Quality](https://github.com/grazulex/laravel-strongmigrations/actions/workflows/code-quality.yml/badge.svg)](https://github.com/grazulex/laravel-strongmigrations/actions/workflows/code-quality.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/grazulex/laravel-strongmigrations.svg)](https://packagist.org/packages/grazulex/laravel-strongmigrations)
[![PHP Version](https://img.shields.io/packagist/php-v/grazulex/laravel-strongmigrations.svg)](https://packagist.org/packages/grazulex/laravel-strongmigrations)
[![License](https://img.shields.io/packagist/l/grazulex/laravel-strongmigrations.svg)](https://packagist.org/packages/grazulex/laravel-strongmigrations)

Detect dangerous migrations before they hit production. Inspired by the Rails [strong_migrations](https://github.com/ankane/strong_migrations) gem.

Laravel Strong Migrations analyzes your migration files using AST parsing (nikic/php-parser) and warns you about operations that could cause downtime, data loss, or lock contention on large tables.

## Features

- **16+ built-in rules** covering common dangerous operations
- **Database-aware** — version-specific rules for MySQL, MariaDB, and PostgreSQL
- **Two modes** — `block` (prevents migration) or `warn` (displays warning)
- **Safe migration sequences** — step-by-step fixes for blocking operations (add as nullable, backfill, add the constraint afterwards)
- **AST-based analysis** — no migration execution required
- **CI/CD ready** — JSON and GitHub Actions output formats
- **Customizable** — disable rules, add custom checks, bypass with `safetyAssured`
- **Multilingual** — English and French translations included

## Installation

```bash
composer require grazulex/laravel-strongmigrations
```

Publish the configuration:

```bash
php artisan strong-migrations:install
```

## How It Works

Strong Migrations listens to Laravel's `MigrationStarted` event. When you run `php artisan migrate`, each migration is parsed and checked against the rule engine **before** it executes.

If a dangerous operation is detected:
- In **block** mode (default): an exception is thrown with a safe alternative
- In **warn** mode: a warning is displayed, migration proceeds

## Rules

### Common Rules (All Databases)

| Rule ID | Detects | Severity |
|---------|---------|----------|
| `remove_column` | Dropping a column | High |
| `rename_column` | Renaming a column | High |
| `rename_table` | Renaming a table | High |
| `create_table_force` | `dropIfExists` before `create` | High |
| `backfill_in_migration` | Data + schema changes in same migration | Medium |
| `add_auto_increment` | Adding auto-increment columns | Medium |
| `raw_sql` | Raw SQL statements | Warning |
| `wide_index` | Index with > 3 columns | Low |

### MySQL / MariaDB Rules

| Rule ID | Detects | Severity |
|---------|---------|----------|
| `add_column_with_default` | Adding NOT NULL column with default (< MySQL 8.0.12 / MariaDB 10.3.2) | High |
| `change_column_type` | Changing column type (table rewrite) | High |
| `set_not_null_mysql` | Setting NOT NULL constraint | Medium |

### PostgreSQL Rules

| Rule ID | Detects | Severity |
|---------|---------|----------|
| `add_index_non_concurrent` | Adding index without CONCURRENTLY | High |
| `add_foreign_key` | Adding foreign key (locks both tables) | High |
| `add_check_constraint` | Adding check constraint | Medium |
| `add_unique_constraint` | Adding unique constraint | Medium |
| `json_column` | Using `json` instead of `jsonb` | Low |
| `set_not_null_pgsql` | Setting NOT NULL (full table scan) | Medium |
| `add_column_volatile_default` | Adding a column with a volatile default (table rewrite) | High |

`add_index_non_concurrent`, `add_unique_constraint`, `add_foreign_key` and `add_column_volatile_default` only report changes to existing tables. Indexes, unique constraints and foreign keys declared inside `Schema::create()` (including `Schema::connection(...)->create()`) are not reported: the table is new and empty, so `CONCURRENTLY` or `NOT VALID` brings nothing there.

### What the Analyzer Recognizes

- `Schema` and `DB` facades, including when imported under an alias (`use Illuminate\Support\Facades\Schema as S;`) and through `Schema::connection(...)`.
- Raw SQL run through `DB::statement()`, `DB::unprepared()`, `DB::affectingStatement()`, on a connection (`DB::connection()->statement()`, `Schema::getConnection()->statement()`) or through `getPdo()->exec()`. A statement other than a plain `UPDATE` / `INSERT` / `DELETE` / read passed to `DB::update()`, `DB::insert()`, `DB::delete()` or `DB::select()` is reported as raw SQL too.
- Column drops through `dropColumn()`, `Schema::dropColumns()` and the helpers `dropTimestamps()`, `dropSoftDeletes()`, `dropRememberToken()`, `dropMorphs()`; table drops and renames through `Schema::drop()`, `Schema::dropAllTables()`, `$table->drop()`, `Schema::rename()` and `$table->rename()`.
- Any `->change()`, whatever the column type; `index()`, `unique()`, `primary()`, `fullText()`, `spatialIndex()` and `rawIndex()`.
- Blueprint calls written in a closure or in an arrow function (`fn (Blueprint $table) => ...`).

The analysis is static: SQL built at runtime, code called from another class or trait, or schema changes made through other objects are not seen. Review such migrations by hand.

### Volatile Defaults on PostgreSQL

Since PostgreSQL 11, adding a column with a constant or stable default (`'active'`, `0`, `now()`, `CURRENT_TIMESTAMP`, `->useCurrent()`) only updates the catalog and is instant. A **volatile** default must be computed for every existing row, so PostgreSQL rewrites the whole table under an `ACCESS EXCLUSIVE` lock, whatever the version and whether the column is nullable or not. `add_column_volatile_default` reports these columns:

```php
Schema::table('users', function (Blueprint $table) {
    $table->uuid('public_id')->default(DB::raw('gen_random_uuid()'));                 // reported
    $table->timestamp('seen_at')->nullable()->default(new Expression('clock_timestamp()')); // reported
    $table->timestamp('created_at')->useCurrent();                                    // not reported (stable)
});
```

The rule inspects raw defaults written with `DB::raw('...')` or `new Expression('...')` and recognizes these volatile functions: `gen_random_uuid()`, `uuidv4()`, `uuidv7()`, `uuid_generate_v1()`, `uuid_generate_v1mc()`, `uuid_generate_v4()`, `uuid_generate_v7()`, `gen_random_bytes()`, `random()`, `random_normal()`, `clock_timestamp()`, `timeofday()` and `nextval()`. Plain string defaults are quoted by Laravel and never evaluated as SQL, so they are not reported. Columns declared inside `Schema::create()` are not reported either: the table is new and empty. On PostgreSQL versions older than 11 (not supported by this package), any default rewrites the table.

The detected expression is available to custom checks: `AddColumn` operations carry `default_expression` and `volatile_default` in their details.

### Foreign Keys and Index Removals

Foreign keys are detected both with `$table->foreign('user_id')->references('id')->on('users')` and with the `foreignId()` shorthand. `foreignId()`, `foreignIdFor()`, `foreignUuid()` and `foreignUlid()` create a foreign key (an `add_foreign_key` operation) when chained with `->constrained()` or `->references()->on()`. A plain `$table->foreignId('user_id')` with neither only adds a column, so it is not reported as a foreign key.

```php
Schema::table('posts', function (Blueprint $table) {
    $table->foreignId('user_id')->constrained();               // add_foreign_key on user_id
    $table->foreignId('author_id')->constrained('users');      // add_foreign_key, referenced table "users"
    $table->foreignIdFor(Team::class, 'team_id')->constrained(); // add_foreign_key on team_id
});
```

The analyzer also emits removal operations that custom checks can consume (see [Custom Checks](#custom-checks)):

| Blueprint method | Operation type(s) |
|------------------|-------------------|
| `dropForeign()`, `dropForeignIdFor()` | `OperationType::RemoveForeignKey` |
| `dropConstrainedForeignId()`, `dropConstrainedForeignIdFor()` | `OperationType::RemoveForeignKey` + `OperationType::RemoveColumn` |
| `dropIndex()`, `dropUnique()`, `dropPrimary()`, `dropFullText()`, `dropSpatialIndex()` | `OperationType::RemoveIndex` |

`RemoveIndex` operations carry `index_type` (`index`, `unique`, `primary`, `fulltext` or `spatial`), `index_name` and `columns` in their details; `RemoveForeignKey` operations carry `foreign_key_name` and `columns`. When a column list is given (for example `dropForeign(['user_id'])`), the first column is also set as the operation column. Because `dropConstrainedForeignId()` drops the column too, it is reported by the `remove_column` rule.

### Safe Migration Sequences

For blocking operations that can be split, the violation comes with a step-by-step sequence: add the column as nullable, backfill the existing rows, then add the constraint in a later migration. The snippets use the column name and column type found in the migration, and the default expression when it is a raw one.

| Rule ID | Suggested sequence |
|---------|--------------------|
| `add_column_with_default` | Add as nullable with the default → backfill → set `NOT NULL` |
| `add_column_volatile_default` | Add as nullable without default → set the default for new rows → backfill → (if the column was `NOT NULL`) `NOT VALID` check, validate, set `NOT NULL` |
| `set_not_null_mysql` | Deploy code that always writes the column → backfill → set `NOT NULL` |
| `set_not_null_pgsql` | Deploy code that always writes the column → backfill → `NOT VALID` check → validate → set `NOT NULL` and drop the check |
| `add_foreign_key` | Add the column without the constraint (for `foreignId()->constrained()`) → add the foreign key as `NOT VALID` → validate |

Example, for `$table->string('email')->nullable(false)->change()` on PostgreSQL:

```
Safe migration sequence:

Step 1 - Deploy application code that always writes a value to `email`.

Step 2 - Backfill existing rows of `email` in batches, in a migration that contains no schema change. [own migration]

    DB::table('your_table')->whereNull('email')->chunkById(1000, function ($rows) {
        DB::table('your_table')
            ->whereIn('id', $rows->pluck('id'))
            ->update(['email' => 'default_value']);
    });

Step 3 - Add a NOT NULL check constraint on `email` as NOT VALID: new writes are checked, existing rows are not scanned. [own migration]

    StrongMigrations::safetyAssured(function () {
        DB::statement('ALTER TABLE your_table ADD CONSTRAINT your_table_email_not_null CHECK (email IS NOT NULL) NOT VALID');
    });

(steps 4 and 5: validate the constraint, then set NOT NULL and drop the check)
```

The `->change()` steps repeat the column definition written in your migration (length, precision, `unsigned()`, `charset()`, `comment()`... and `default()`): Laravel rebuilds the whole column on `->change()`, so a missing modifier would alter the column or drop its default. Foreign key steps keep the referenced column and the `ON DELETE` / `ON UPDATE` actions. Always review the generated code before using it.

Steps marked `[own migration]` go in their own migration file, deployed one after the other. Steps that still match a rule (raw `DB::statement()` calls, the final `->nullable(false)->change()`) are already wrapped in `StrongMigrations::safetyAssured()`: once the rows are backfilled and the constraint validated, they no longer lock the table for long. The backfill step has no schema change, so it does not trigger `backfill_in_migration`.

Operations inside `Schema::table()` do not carry the table name, so the snippets use the `your_table` placeholder; `'default_value'` stands for a plain default value that the analyzer does not read. Replace both before using the code. The backfill snippet assumes an `id` primary key.

When a violation carries a sequence, the console output, `migrate:analyze` and the exception thrown in `block` mode show the sequence instead of the shorter safe alternative. Both stay available in PHP (`$violation->steps`, an array of `MigrationStep`, and `$violation->safeAlternative`) and in the JSON output (`steps` and `safe_alternative`). `$violation->suggestion()` returns the text that is shown. Each JSON step has `description`, `code`, `separate_migration` and `safety_assured`; `steps` is an empty list for the other rules. Step descriptions are translated under the `steps` key of the lang files.

Custom rules can attach their own sequence by passing `steps:` to `new Violation(...)`.

Once the whole sequence is deployed everywhere, you can move [`start_after`](#configuration) past these migrations so they are no longer analyzed.

## Usage

### Automatic Protection

Once installed, Strong Migrations automatically checks all migrations during `php artisan migrate`:

```
$ php artisan migrate

Dangerous operation detected in migration: 2025_01_15_000001_drop_email.php

[remove_column] Removing column `email` that is used by the application
will cause errors until application servers are restarted.

Safe alternative:

Step 1 - Ignore the column in your Eloquent model:
    protected static array $ignoredColumns = ['email'];

Step 2 - Deploy the code.

Step 3 - Create a migration that drops the column, wrapped in:
    StrongMigrations::safetyAssured(function () { ... });
```

### Artisan Commands

#### Check all migrations

```bash
# Text output (default)
php artisan migrate:check

# JSON output (for CI/CD)
php artisan migrate:check --format=json

# GitHub Actions annotations
php artisan migrate:check --format=github

# Custom path
php artisan migrate:check --path=database/migrations
```

`migrate:check` honours the `start_after` baseline: migration files whose timestamp is lower than or equal to `start_after` are skipped, exactly like the migration listener does.

#### Analyze a specific migration

```bash
php artisan migrate:analyze 2025_01_15_000001_drop_email.php
```

### Bypassing Checks

When you've verified a migration is safe, wrap it in `safetyAssured`:

```php
use Grazulex\StrongMigrations\StrongMigrations;

return new class extends Migration
{
    public function up(): void
    {
        StrongMigrations::safetyAssured(function () {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('legacy_field');
            });
        });
    }
};
```

### Custom Checks

Add custom rules in a service provider:

```php
use Grazulex\StrongMigrations\StrongMigrations;

StrongMigrations::addCheck(function (Operation $operation, DatabaseContext $context) {
    if ($operation->type === OperationType::AddColumn && $operation->column === 'metadata') {
        StrongMigrations::stop('Use `data` instead of `metadata` for consistency.');
    }
});
```

Custom checks run for every operation outside `safetyAssured`, in the migration listener, `migrate:check` and `migrate:analyze`. Calling `StrongMigrations::stop()` reports a `custom_check` violation (severity High) with your message; a check can also return a `Violation` (or an array of them). Add `custom_check` to `disabled_checks` to turn them all off.

### Custom Messages

Override the default message for the next violation:

```php
StrongMigrations::setMessage('This migration has been reviewed and approved by the DBA team.');
```

## Configuration

```php
// config/strong-migrations.php
return [
    // Enable/disable the package
    'enabled' => env('STRONG_MIGRATIONS_ENABLED', true),

    // 'block' or 'warn' (any value other than 'warn' blocks)
    'mode' => env('STRONG_MIGRATIONS_MODE', 'block'),

    // Override auto-detected database driver
    'database_driver' => env('STRONG_MIGRATIONS_DRIVER'),

    // Override auto-detected database version
    'database_version' => env('STRONG_MIGRATIONS_VERSION'),

    // Skip migrations up to this timestamp, inclusive (format: YYYY_MM_DD_HHMMSS).
    // Applies to both `php artisan migrate` and `php artisan migrate:check`.
    'start_after' => null,

    // Disable specific rules by ID
    'disabled_checks' => [
        // 'remove_column',
        // 'raw_sql',
    ],

    // Session timeouts applied while each migration runs (null = untouched)
    'timeouts' => [
        'statement_timeout' => '1h',   // PostgreSQL
        'lock_timeout' => '10s',        // PostgreSQL
        'lock_wait_timeout' => 10,      // MySQL / MariaDB (seconds)
    ],
];
```

### Messages and locale

Violation messages follow the application locale (`app()->getLocale()`); there is no package-specific locale setting. English and French are included. Publish the lang files to customize them or add a language:

```bash
php artisan vendor:publish --tag=strong-migrations-lang
```

Earlier versions of the published config contained `safe_by_default`, `table_size_threshold` and `locale`. These keys were never read and had no effect; they have been removed and can be safely deleted from a published `config/strong-migrations.php`.

### Timeouts

When a migration starts, the configured timeouts are set on the migration's connection, so a migration waiting on a busy table fails fast instead of queueing every other query behind it. When the migration ends, the previous session values are restored.

| Driver | Settings | Query |
|--------|----------|-------|
| PostgreSQL | `statement_timeout`, `lock_timeout` | `set_config(...)` (same as `SET`) |
| MySQL / MariaDB | `lock_wait_timeout` | `SET SESSION lock_wait_timeout = ...` |
| SQLite / others | — | nothing is executed |

PostgreSQL values accept an integer (milliseconds) or a string with a unit (`'10s'`, `'1h'`). The MySQL value is a whole number of seconds. Set any key to `null` to leave that setting untouched. Timeouts are applied regardless of `safetyAssured` and `start_after`, and are not applied when the package is disabled (`enabled => false`).

## CI/CD Integration

### GitHub Actions

```yaml
- name: Check migrations
  run: php artisan migrate:check --format=github
```

This outputs annotations that appear directly on pull request diffs.

### Generic CI

```yaml
- name: Check migrations
  run: php artisan migrate:check --format=json
```

Returns exit code 1 if any violations are found.

## Supported Databases

| Database | Version | Notes |
|----------|---------|-------|
| MySQL | 5.7+ | Version-aware rules (8.0.12+ allows instant ADD COLUMN) |
| MariaDB | 10.2+ | Version-aware rules (10.3.2+ allows instant ADD COLUMN) |
| PostgreSQL | 12+ | CONCURRENTLY, foreign key, constraint and volatile default rules |
| SQLite | Any | Reduced rule set (safe for development) |

## Requirements

- PHP 8.4+
- Laravel 12.x or 13.x

## Testing

```bash
composer test
```

## Code Quality

```bash
composer phpstan    # PHPStan level 8
composer pint       # Laravel Pint
```

## Contributing

Please see [CONTRIBUTING.md](CONTRIBUTING.md) for details.

## Security

If you discover a security vulnerability, please see [SECURITY.md](SECURITY.md).

## Support This Package

Laravel Strong Migrations is free, open source and maintained on my own time. If it saves you hours, here is how you can give back:

- ⭐ **Star the repository** — it helps other developers find it
- 🐦 **Share it** with your team and network
- 💖 **[Sponsor on GitHub](https://github.com/sponsors/Grazulex)**, **[buy me a coffee](https://buymeacoffee.com/grazulex)** or **[donate via PayPal](https://paypal.me/strauven)** — every contribution funds maintenance, new features and Laravel upgrades

## License

The MIT License (MIT). Please see [LICENSE.md](LICENSE.md) for more information.
