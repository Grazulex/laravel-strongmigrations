<?php

declare(strict_types=1);

namespace Grazulex\StrongMigrations\Support;

use Grazulex\StrongMigrations\Data\MigrationStep;
use Grazulex\StrongMigrations\Data\Operation;
use Illuminate\Support\Str;

/**
 * Builds the safe multi-step migration sequences suggested for blocking
 * operations: add the column as nullable, backfill the existing rows, then
 * add the constraint in a later migration.
 *
 * Table and column names come from the analyzed operation. When the analyzer
 * cannot resolve them (for example inside Schema::table()), the placeholders
 * `your_table` and `default_value` are used.
 */
class SafeMigrationSequence
{
    public const string TABLE_PLACEHOLDER = 'your_table';

    public const string VALUE_PLACEHOLDER = "'default_value'";

    private const int BATCH_SIZE = 1000;

    /**
     * MySQL / MariaDB: a NOT NULL column with a default rewrites the table
     * before MySQL 8.0.12 / MariaDB 10.3.2.
     *
     * @return array<MigrationStep>
     */
    public static function addColumnWithDefault(Operation $operation): array
    {
        $table = self::table($operation);
        $column = self::column($operation);
        $value = self::defaultValue($operation) ?? self::VALUE_PLACEHOLDER;
        $definition = self::columnDefinition($operation);

        return [
            new MigrationStep(
                description: self::trans('add_nullable_with_default', ['column' => $column]),
                code: self::schemaTable($table, "{$definition}->nullable()->default({$value});"),
            ),
            self::backfillStep($table, $column, $value),
            new MigrationStep(
                description: self::trans('not_null_mysql', ['column' => $column]),
                code: self::safetyAssured(self::schemaTable($table, "{$definition}->default({$value})->nullable(false)->change();")),
                safetyAssured: true,
            ),
        ];
    }

    /**
     * PostgreSQL: a volatile default rewrites the whole table.
     *
     * @return array<MigrationStep>
     */
    public static function addColumnWithVolatileDefault(Operation $operation): array
    {
        $table = self::table($operation);
        $column = self::column($operation);
        $expression = $operation->details['default_expression'] ?? null;
        $expression = is_string($expression) ? $expression : 'gen_random_uuid()';
        $definition = self::columnDefinition($operation);

        $steps = [
            new MigrationStep(
                description: self::trans('add_nullable', ['column' => $column]),
                code: self::schemaTable($table, "{$definition}->nullable();"),
            ),
            new MigrationStep(
                description: self::trans('set_default', ['column' => $column]),
                code: self::safetyAssured(self::statement("ALTER TABLE {$table} ALTER COLUMN {$column} SET DEFAULT {$expression}")),
                separateMigration: false,
                safetyAssured: true,
            ),
            self::backfillStep($table, $column, "DB::raw('".self::escape($expression)."')"),
        ];

        if (($operation->details['has_default_not_null'] ?? false) === true) {
            // ->change() rewrites the default as well: keep the one set above.
            $withDefault = $definition."->default(DB::raw('".self::escape($expression)."'))";
            array_push($steps, ...self::postgresNotNullSteps($table, $column, $withDefault));
        }

        return $steps;
    }

    /**
     * MySQL / MariaDB: setting NOT NULL copies the table.
     *
     * @return array<MigrationStep>
     */
    public static function setNotNullMySql(Operation $operation): array
    {
        $table = self::table($operation);
        $column = self::column($operation);
        $definition = self::columnDefinition($operation).self::defaultModifier($operation);

        return [
            self::deployCodeStep($column),
            self::backfillStep($table, $column, self::defaultValue($operation) ?? self::VALUE_PLACEHOLDER),
            new MigrationStep(
                description: self::trans('not_null_mysql', ['column' => $column]),
                code: self::safetyAssured(self::schemaTable($table, "{$definition}->nullable(false)->change();")),
                safetyAssured: true,
            ),
        ];
    }

    /**
     * PostgreSQL: setting NOT NULL scans every row under an ACCESS EXCLUSIVE lock.
     *
     * @return array<MigrationStep>
     */
    public static function setNotNullPostgres(Operation $operation): array
    {
        $table = self::table($operation);
        $column = self::column($operation);

        return [
            self::deployCodeStep($column),
            self::backfillStep($table, $column, self::defaultValue($operation) ?? self::VALUE_PLACEHOLDER),
            ...self::postgresNotNullSteps($table, $column, self::columnDefinition($operation).self::defaultModifier($operation)),
        ];
    }

    /**
     * PostgreSQL: adding a foreign key validates every row while blocking
     * writes on both tables.
     *
     * @return array<MigrationStep>
     */
    public static function addForeignKeyPostgres(Operation $operation): array
    {
        $table = self::table($operation);
        $column = self::column($operation);
        $referencedTable = self::referencedTable($operation);
        $referencedColumn = self::detail($operation, 'referenced_column') ?? 'id';
        $actions = self::foreignKeyActions($operation);
        $constraint = "{$table}_{$column}_foreign";
        $steps = [];

        // foreignId()->constrained() creates the column and the constraint at
        // once: the column is added on its own first.
        if (in_array($operation->details['column_type'] ?? null, ['foreignId', 'foreignIdFor', 'foreignUuid', 'foreignUlid'], true)) {
            $steps[] = new MigrationStep(
                description: self::trans('add_foreign_key_column', ['column' => $column]),
                code: self::schemaTable($table, self::columnDefinition($operation).'->nullable();'),
            );
        }

        $steps[] = new MigrationStep(
            description: self::trans('foreign_key_not_valid', ['column' => $column]),
            code: self::safetyAssured(self::statement(
                "ALTER TABLE {$table} ADD CONSTRAINT {$constraint} FOREIGN KEY ({$column}) REFERENCES {$referencedTable} ({$referencedColumn}){$actions} NOT VALID",
            )),
            separateMigration: $steps === [],
            safetyAssured: true,
        );

        $steps[] = new MigrationStep(
            description: self::trans('validate_foreign_key'),
            code: self::safetyAssured(self::statement("ALTER TABLE {$table} VALIDATE CONSTRAINT {$constraint}")),
            safetyAssured: true,
        );

        return $steps;
    }

    /**
     * Render a sequence as plain text, as shown by the console reporter, the
     * migrate:analyze command and the exception thrown in block mode.
     *
     * @param  array<MigrationStep>  $steps
     */
    public static function render(array $steps): string
    {
        $lines = [self::trans('header'), ''];

        foreach (array_values($steps) as $index => $step) {
            $title = self::trans('step', ['number' => (string) ($index + 1), 'description' => $step->description]);

            if ($step->separateMigration) {
                $title .= ' '.self::trans('own_migration');
            }

            $lines[] = $title;

            if ($step->code !== null) {
                $lines[] = '';
                foreach (explode("\n", $step->code) as $codeLine) {
                    $lines[] = $codeLine === '' ? '' : '    '.$codeLine;
                }
            }

            $lines[] = '';
        }

        return mb_rtrim(implode("\n", $lines));
    }

    /**
     * @return array<MigrationStep>
     */
    private static function postgresNotNullSteps(string $table, string $column, string $definition): array
    {
        $constraint = "{$table}_{$column}_not_null";

        return [
            new MigrationStep(
                description: self::trans('check_not_valid', ['column' => $column]),
                code: self::safetyAssured(self::statement(
                    "ALTER TABLE {$table} ADD CONSTRAINT {$constraint} CHECK ({$column} IS NOT NULL) NOT VALID",
                )),
                safetyAssured: true,
            ),
            new MigrationStep(
                description: self::trans('validate_check'),
                code: self::safetyAssured(self::statement("ALTER TABLE {$table} VALIDATE CONSTRAINT {$constraint}")),
                safetyAssured: true,
            ),
            new MigrationStep(
                description: self::trans('not_null_pgsql', ['column' => $column]),
                code: self::safetyAssured(
                    self::schemaTable($table, "{$definition}->nullable(false)->change();")
                    ."\n".self::statement("ALTER TABLE {$table} DROP CONSTRAINT {$constraint}"),
                ),
                safetyAssured: true,
            ),
        ];
    }

    private static function deployCodeStep(string $column): MigrationStep
    {
        return new MigrationStep(
            description: self::trans('deploy_code', ['column' => $column]),
            separateMigration: false,
        );
    }

    private static function backfillStep(string $table, string $column, string $value): MigrationStep
    {
        $batchSize = self::BATCH_SIZE;
        $code = <<<PHP
DB::table('{$table}')->whereNull('{$column}')->chunkById({$batchSize}, function (\$rows) {
    DB::table('{$table}')
        ->whereIn('id', \$rows->pluck('id'))
        ->update(['{$column}' => {$value}]);
});
PHP;

        return new MigrationStep(
            description: self::trans('backfill', ['column' => $column]),
            code: $code,
        );
    }

    private static function schemaTable(string $table, string $statement): string
    {
        return "Schema::table('{$table}', function (Blueprint \$table) {\n    {$statement}\n});";
    }

    private static function statement(string $sql): string
    {
        return "DB::statement('".self::escape($sql)."');";
    }

    private static function safetyAssured(string $code): string
    {
        $indented = implode("\n", array_map(
            static fn (string $line): string => $line === '' ? '' : '    '.$line,
            explode("\n", $code),
        ));

        return "StrongMigrations::safetyAssured(function () {\n{$indented}\n});";
    }

    /**
     * The column definition: the one written in the analyzed migration when
     * known (length, precision, unsigned, charset... are kept, so that a
     * ->change() does not alter the column), else `$table->type('column')`.
     */
    private static function columnDefinition(Operation $operation): string
    {
        $definition = self::detail($operation, 'definition');
        if ($definition !== null) {
            return $definition;
        }

        $type = $operation->details['column_type'] ?? null;
        $type = is_string($type) && $type !== '' ? $type : 'string';

        // foreignIdFor() expects a model class: fall back to foreignId().
        if ($type === 'foreignIdFor') {
            $type = 'foreignId';
        }

        return "\$table->{$type}('".self::column($operation)."')";
    }

    /**
     * The default value of the analyzed column as PHP code, or null when the
     * migration does not set one.
     */
    private static function defaultValue(Operation $operation): ?string
    {
        $expression = self::detail($operation, 'default_expression');
        if ($expression !== null) {
            return "DB::raw('".self::escape($expression)."')";
        }

        return self::detail($operation, 'default_source');
    }

    /**
     * ->default(...) to repeat in a ->change(): without it, Laravel drops
     * the existing default of the column.
     */
    private static function defaultModifier(Operation $operation): string
    {
        $value = self::defaultValue($operation);

        return $value === null ? '' : "->default({$value})";
    }

    private static function foreignKeyActions(Operation $operation): string
    {
        $actions = '';

        foreach (['on_delete' => 'ON DELETE', 'on_update' => 'ON UPDATE'] as $key => $clause) {
            $action = self::detail($operation, $key);
            if ($action !== null && preg_match('/^[a-z ]+$/i', $action) === 1) {
                $actions .= " {$clause} ".mb_strtoupper($action);
            }
        }

        return $actions;
    }

    private static function detail(Operation $operation, string $key): ?string
    {
        $value = $operation->details[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function referencedTable(Operation $operation): string
    {
        $referenced = $operation->details['referenced_table'] ?? null;
        if (is_string($referenced) && $referenced !== '') {
            return $referenced;
        }

        // ->constrained() without argument guesses the table from the column
        // name, like Laravel does: user_id references users.
        $column = $operation->column;
        if (($operation->details['constrained'] ?? false) === true && $column !== null && str_ends_with($column, '_id')) {
            return Str::plural(Str::beforeLast($column, '_id'));
        }

        return 'other_table';
    }

    private static function table(Operation $operation): string
    {
        return $operation->table ?? self::TABLE_PLACEHOLDER;
    }

    private static function column(Operation $operation): string
    {
        return $operation->column ?? 'unknown';
    }

    private static function escape(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private static function trans(string $key, array $replace = []): string
    {
        $translated = __('strong-migrations::messages.steps.'.$key, $replace);

        return is_string($translated) ? $translated : 'strong-migrations::messages.steps.'.$key;
    }
}
