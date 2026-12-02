<?php

declare(strict_types=1);

namespace Grazulex\StrongMigrations\Analyzer;

use Grazulex\StrongMigrations\Data\Operation;
use Grazulex\StrongMigrations\Data\OperationType;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeVisitorAbstract;
use PhpParser\PrettyPrinter\Standard;

class OperationExtractor extends NodeVisitorAbstract
{
    private const COLUMN_TYPE_METHODS = [
        'string', 'text', 'integer', 'bigInteger', 'smallInteger', 'tinyInteger',
        'mediumInteger', 'unsignedBigInteger', 'unsignedInteger', 'unsignedSmallInteger',
        'unsignedTinyInteger', 'unsignedMediumInteger', 'float', 'double', 'decimal',
        'unsignedDecimal', 'boolean', 'date', 'dateTime', 'dateTimeTz', 'time', 'timeTz',
        'timestamp', 'timestampTz', 'char', 'longText', 'mediumText', 'tinyText',
        'binary', 'uuid', 'ulid', 'enum', 'set', 'year',
    ];

    private const AUTO_INCREMENT_METHODS = [
        'increments', 'bigIncrements', 'smallIncrements', 'tinyIncrements',
        'mediumIncrements', 'id',
    ];

    /**
     * Blueprint methods that create a foreign id column which can be turned
     * into a foreign key with ->constrained() or ->references().
     */
    private const FOREIGN_ID_METHODS = [
        'foreignId', 'foreignIdFor', 'foreignUuid', 'foreignUlid',
    ];

    /**
     * Blueprint methods that drop an index, keyed by method name and holding
     * the kind of index being dropped.
     */
    private const DROP_INDEX_METHODS = [
        'dropIndex' => 'index',
        'dropUnique' => 'unique',
        'dropPrimary' => 'primary',
        'dropFullText' => 'fulltext',
        'dropSpatialIndex' => 'spatial',
    ];

    /**
     * Blueprint methods that build an index other than a plain ->index(),
     * keyed by method name and holding the kind of index.
     */
    private const OTHER_INDEX_METHODS = [
        'primary' => 'primary',
        'fullText' => 'fulltext',
        'fulltext' => 'fulltext',
        'spatialIndex' => 'spatial',
        'rawIndex' => 'raw',
    ];

    /**
     * Blueprint helpers that drop well-known columns, keyed by method name and
     * holding the columns dropped when called without argument.
     */
    private const DROP_COLUMN_HELPERS = [
        'dropTimestamps' => ['created_at', 'updated_at'],
        'dropTimestampsTz' => ['created_at', 'updated_at'],
        'dropSoftDeletes' => ['deleted_at'],
        'dropSoftDeletesTz' => ['deleted_at'],
        'dropRememberToken' => ['remember_token'],
        'dropMorphs' => [],
        'dropNullableMorphs' => [],
    ];

    /**
     * Chain methods that are not part of the column definition repeated by
     * the suggested safe sequences: nullability, default and change() are
     * added by the sequence itself, and index / foreign key modifiers belong
     * to other operations.
     */
    private const NON_DEFINITION_METHODS = [
        'nullable', 'default', 'change',
        'index', 'unique', 'primary', 'fullText', 'fulltext', 'spatialIndex',
        'constrained', 'references', 'on',
        'onDelete', 'onUpdate', 'cascadeOnDelete', 'restrictOnDelete', 'nullOnDelete', 'noActionOnDelete',
        'cascadeOnUpdate', 'restrictOnUpdate', 'nullOnUpdate', 'noActionOnUpdate',
    ];

    /**
     * Foreign key action shortcuts, keyed by method name and holding the
     * clause and the SQL action.
     */
    private const FOREIGN_KEY_ACTIONS = [
        'cascadeOnDelete' => ['on_delete', 'cascade'],
        'restrictOnDelete' => ['on_delete', 'restrict'],
        'nullOnDelete' => ['on_delete', 'set null'],
        'noActionOnDelete' => ['on_delete', 'no action'],
        'cascadeOnUpdate' => ['on_update', 'cascade'],
        'restrictOnUpdate' => ['on_update', 'restrict'],
        'nullOnUpdate' => ['on_update', 'set null'],
        'noActionOnUpdate' => ['on_update', 'no action'],
    ];

    /**
     * Connection methods that run a raw SQL statement.
     */
    private const RAW_STATEMENT_METHODS = ['statement', 'unprepared', 'affectingStatement'];

    /**
     * Connection methods that run a raw data query (UPDATE, INSERT, DELETE).
     * Any SQL can be passed to them, so DDL found there is raw SQL as well.
     */
    private const RAW_DATA_METHODS = ['update', 'insert', 'delete'];

    /**
     * Connection methods that run a raw read query. A statement other than
     * a read passed to them still runs, so it is reported as raw SQL.
     */
    private const RAW_READ_METHODS = ['select', 'selectOne', 'scalar', 'cursor', 'selectFromWriteConnection'];

    /**
     * PostgreSQL functions marked VOLATILE. A column added with such a
     * function as its default value forces a full table rewrite, because the
     * value has to be computed for every existing row.
     */
    private const VOLATILE_DEFAULT_FUNCTIONS = [
        'gen_random_uuid', 'uuidv4', 'uuidv7',
        'uuid_generate_v1', 'uuid_generate_v1mc', 'uuid_generate_v4', 'uuid_generate_v7',
        'gen_random_bytes', 'random', 'random_normal',
        'clock_timestamp', 'timeofday', 'nextval',
    ];

    /**
     * Schema builder methods that do not mutate the schema. These must NOT be
     * counted as schema-mutating operations: read-only introspection (a guard
     * such as Schema::hasTable() does not lock anything), connection
     * selectors, and session/builder settings.
     */
    private const SCHEMA_NON_MUTATING_METHODS = [
        // Introspection
        'hasTable', 'hasColumn', 'hasColumns', 'hasIndex', 'hasView',
        'getColumnListing', 'getColumnType', 'getColumns', 'getTables',
        'getTableListing', 'getViews', 'getIndexes', 'getIndexListing',
        'getForeignKeys', 'getTypes', 'getSchemas', 'getCurrentSchemaName',
        'getCurrentSchemaListing',
        // Connection selectors
        'connection', 'getConnection', 'setConnection',
        // Session / builder settings
        'disableForeignKeyConstraints', 'enableForeignKeyConstraints',
        'withoutForeignKeyConstraints', 'defaultStringLength',
        'defaultMorphKeyType', 'morphUsingUuids', 'morphUsingUlids',
        'blueprintResolver', 'useNativeSchemaOperationsIfPossible',
    ];

    /**
     * @var array<Operation>
     */
    private array $operations = [];

    private bool $insideSafetyAssured = false;

    private bool $hasSchemaOperations = false;

    private bool $hasDataOperations = false;

    /**
     * Whether the schema/data operations that trigger the backfill heuristic
     * occurred outside a StrongMigrations::safetyAssured() block. Only an
     * unassured combination should raise the (otherwise unsuppressable)
     * backfill_in_migration violation.
     */
    private bool $hasUnassuredSchemaOperations = false;

    private bool $hasUnassuredDataOperations = false;

    /**
     * Stack of the Schema::create() calls currently being traversed, keyed by
     * the object id of the call node and holding the created table name.
     * Index, unique and foreign key operations found inside such a call target
     * a table that does not exist yet, so they cannot lock existing rows.
     *
     * @var array<int, string|null>
     */
    private array $createTableStack = [];

    /**
     * Stack of the Schema::create() / Schema::table() calls currently being
     * traversed, keyed by the object id of the call node and holding the
     * table name. Used to name the table of Blueprint drop() / rename().
     *
     * @var array<int, string|null>
     */
    private array $tableStack = [];

    /**
     * @return array<Operation>
     */
    public function getOperations(): array
    {
        $operations = $this->operations;

        if ($this->hasSchemaOperations && $this->hasDataOperations) {
            $operations[] = new Operation(
                type: OperationType::Backfill,
                insideSafetyAssured: ! $this->hasUnassuredSchemaOperations && ! $this->hasUnassuredDataOperations,
            );
        }

        return $operations;
    }

    public function enterNode(Node $node): ?int
    {
        if ($this->isSafetyAssuredCall($node)) {
            $this->insideSafetyAssured = true;

            return null;
        }

        if ($node instanceof StaticCall) {
            $this->processStaticCall($node);
        }

        // Schema::connection('x')->foo(...): the actual schema method is the
        // MethodCall chained on the connection selector.
        if ($node instanceof MethodCall && $this->isSchemaConnectionCall($node->var)) {
            $methodName = $this->resolveMethodName($node);
            if ($methodName !== null) {
                $this->processSchemaCall($methodName, $node);
            }
        }

        // DB::connection('x')->statement(...), Schema::getConnection()->...:
        // raw SQL run on a connection object instead of the DB facade.
        if ($node instanceof MethodCall && $this->isConnectionExpression($node->var)) {
            $methodName = $this->resolveMethodName($node);
            if ($methodName !== null) {
                $this->processDbCall($methodName, $node);
            }
        }

        // ->getPdo()->exec('...') bypasses Laravel entirely.
        if ($node instanceof MethodCall && $this->resolveMethodName($node) === 'exec' && $this->isGetPdoCall($node->var)) {
            $this->addRawSqlOperation($this->getFirstStringArg($node));
        }

        // Process method chains from the outermost call
        // Only process if this MethodCall is NOT the var of another MethodCall
        // (i.e., it's the top of the chain): a statement, a returned value or
        // the body of an arrow function (fn (Blueprint $table) => ...).
        if (($node instanceof Node\Stmt\Expression || $node instanceof Node\Stmt\Return_ || $node instanceof Node\Expr\ArrowFunction)
            && $node->expr instanceof MethodCall) {
            $this->processMethodChainFromTop($node->expr);
        }

        // Handle standalone MethodCalls (non-chain calls like dropColumn, renameColumn)
        if ($node instanceof MethodCall) {
            $this->processStandaloneMethodCall($node);
        }

        return null;
    }

    public function leaveNode(Node $node): ?int
    {
        if ($this->isSafetyAssuredCall($node)) {
            $this->insideSafetyAssured = false;
        }

        if ($node instanceof StaticCall || $node instanceof MethodCall) {
            unset($this->createTableStack[spl_object_id($node)], $this->tableStack[spl_object_id($node)]);
        }

        return null;
    }

    private function isSafetyAssuredCall(Node $node): bool
    {
        if (! $node instanceof StaticCall) {
            return false;
        }

        $className = $this->resolveClassName($node);
        $methodName = $this->resolveMethodName($node);

        return ($className === 'StrongMigrations' || str_ends_with($className ?? '', '\StrongMigrations'))
            && $methodName === 'safetyAssured';
    }

    private function isSchemaConnectionCall(Node $node): bool
    {
        if (! $node instanceof StaticCall) {
            return false;
        }

        $className = $this->resolveClassName($node);

        return $className !== null
            && ($className === 'Schema' || str_ends_with($className, '\Schema'))
            && $this->resolveMethodName($node) === 'connection';
    }

    /**
     * Whether the expression is a database connection: DB::connection(...),
     * Schema::getConnection() or Schema::connection(...)->getConnection().
     */
    private function isConnectionExpression(Node $node): bool
    {
        if ($node instanceof StaticCall) {
            $method = $this->resolveMethodName($node);

            return ($this->isFacade($node, 'DB') && $method === 'connection')
                || ($this->isFacade($node, 'Schema') && $method === 'getConnection');
        }

        return $node instanceof MethodCall
            && $this->resolveMethodName($node) === 'getConnection'
            && $this->isSchemaConnectionCall($node->var);
    }

    private function isGetPdoCall(Node $node): bool
    {
        if ($node instanceof StaticCall) {
            return $this->isFacade($node, 'DB') && $this->resolveMethodName($node) === 'getPdo';
        }

        return $node instanceof MethodCall && $this->resolveMethodName($node) === 'getPdo';
    }

    private function isFacade(StaticCall $node, string $facade): bool
    {
        $className = $this->resolveClassName($node);

        return $className !== null && ($className === $facade || str_ends_with($className, '\\'.$facade));
    }

    private function processStaticCall(StaticCall $node): void
    {
        $className = $this->resolveClassName($node);
        $methodName = $this->resolveMethodName($node);

        if ($className === null || $methodName === null) {
            return;
        }

        if ($className === 'Schema' || str_ends_with($className, '\Schema')) {
            $this->processSchemaCall($methodName, $node);
        }

        if ($className === 'DB' || str_ends_with($className, '\DB')) {
            $this->processDbCall($methodName, $node);
        }
    }

    private function processSchemaCall(string $method, StaticCall|MethodCall $node): void
    {
        // Introspection, connection selectors and settings do not mutate the
        // schema and must not flag the migration as schema work.
        if (in_array($method, self::SCHEMA_NON_MUTATING_METHODS, true)) {
            return;
        }

        $this->hasSchemaOperations = true;
        if (! $this->insideSafetyAssured) {
            $this->hasUnassuredSchemaOperations = true;
        }

        if ($method === 'create') {
            $this->createTableStack[spl_object_id($node)] = $this->getFirstStringArg($node);
        }

        if ($method === 'create' || $method === 'table') {
            $this->tableStack[spl_object_id($node)] = $this->getFirstStringArg($node);
        }

        match ($method) {
            'rename' => $this->addRenameTableOperation($node),
            'drop', 'dropIfExists' => $this->addDropTableOperation($node),
            'dropColumns' => $this->addSchemaDropColumnsOperation($node),
            'dropAllTables', 'dropAllViews', 'dropAllTypes' => $this->operations[] = new Operation(
                type: OperationType::DropTable,
                table: '*',
                details: ['method' => $method],
                insideSafetyAssured: $this->insideSafetyAssured,
            ),
            default => null,
        };
    }

    private function processDbCall(string $method, StaticCall|MethodCall $node): void
    {
        if (in_array($method, self::RAW_STATEMENT_METHODS, true)) {
            $sql = $this->getFirstStringArg($node);
            $this->addRawSqlOperation($sql);

            if ($sql !== null && preg_match('/^\s*(UPDATE|INSERT|DELETE)\b/i', $sql)) {
                $this->markDataOperation();
            }
        }

        if (in_array($method, self::RAW_DATA_METHODS, true)) {
            $sql = $this->getFirstStringArg($node);
            $this->markDataOperation();

            // DB::update('ALTER TABLE ...') runs any statement: report it.
            if ($sql === null || preg_match('/^\s*(UPDATE|INSERT|DELETE|REPLACE|WITH)\b/i', $sql) !== 1) {
                $this->addRawSqlOperation($sql);
            }
        }

        if (in_array($method, self::RAW_READ_METHODS, true)) {
            $sql = $this->getFirstStringArg($node);

            if ($sql === null || preg_match('/^\s*(SELECT|WITH|SHOW|EXPLAIN|DESCRIBE|PRAGMA|VALUES|TABLE)\b/i', $sql) !== 1) {
                $this->addRawSqlOperation($sql);
            }
        }

        if ($method === 'table') {
            $this->markDataOperation();
        }
    }

    private function addRawSqlOperation(?string $sql): void
    {
        $this->operations[] = new Operation(
            type: OperationType::RawSql,
            details: ['sql' => $sql],
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    private function markDataOperation(): void
    {
        $this->hasDataOperations = true;
        if (! $this->insideSafetyAssured) {
            $this->hasUnassuredDataOperations = true;
        }
    }

    /**
     * Process standalone method calls (not part of a column definition chain)
     */
    private function processStandaloneMethodCall(MethodCall $node): void
    {
        $methodName = $this->resolveMethodName($node);
        if ($methodName === null) {
            return;
        }

        if (isset(self::DROP_INDEX_METHODS[$methodName])) {
            $this->addDropIndexOperation($node, self::DROP_INDEX_METHODS[$methodName]);

            return;
        }

        if (isset(self::DROP_COLUMN_HELPERS[$methodName])) {
            $this->addDropColumnHelperOperations($node, $methodName);

            return;
        }

        // $table->drop(), $table->dropIfExists() and $table->rename('new')
        // inside Schema::table(). Calls on the Schema facade or on
        // Schema::connection() are handled by processSchemaCall().
        if ($node->var instanceof Node\Expr\Variable && $node->var->name !== 'this') {
            match ($methodName) {
                'drop', 'dropIfExists' => $this->addBlueprintDropTableOperation($node),
                'rename' => $this->addBlueprintRenameTableOperation($node),
                default => null,
            };
        }

        match ($methodName) {
            'dropColumn' => $this->addDropColumnOperation($node),
            'renameColumn' => $this->addRenameColumnOperation($node),
            'dropForeign' => $this->addDropForeignOperation($node),
            'dropForeignIdFor' => $this->addDropForeignIdForOperation($node, dropColumn: false),
            'dropConstrainedForeignId' => $this->addDropConstrainedForeignIdOperation($node),
            'dropConstrainedForeignIdFor' => $this->addDropForeignIdForOperation($node, dropColumn: true),
            default => null,
        };
    }

    /**
     * Process a method chain from its outermost (topmost) call.
     * Walks down via ->var to collect all method names and find the column type.
     */
    private function processMethodChainFromTop(MethodCall $node): void
    {
        $chainMethods = $this->collectChainMethods($node);

        // Check for specific standalone operations first
        $methodNames = array_column($chainMethods, 'name');

        // $table->foreignId('user_id')->constrained() (or ->references()->on())
        // creates a foreign key. Other modifiers in the same chain, such as
        // ->index() or ->unique(), are still processed below.
        $this->processForeignIdChain($chainMethods);

        // ->change() modifies an existing column, whatever its type and the
        // other modifiers of the chain (->index(), ->unique()...).
        if (in_array('change', $methodNames, true)) {
            $this->addChangeColumnOperations($chainMethods);
        }

        if (in_array('index', $methodNames, true)) {
            $this->addIndexOperation($this->findMethodCallInChain($node, 'index'));

            return;
        }

        if (in_array('unique', $methodNames, true)) {
            $this->addUniqueOperation($this->findMethodCallInChain($node, 'unique'));

            return;
        }

        foreach (self::OTHER_INDEX_METHODS as $indexMethod => $indexType) {
            if (in_array($indexMethod, $methodNames, true)) {
                $this->addIndexOperation($this->findMethodCallInChain($node, $indexMethod), $indexType);

                return;
            }
        }

        if (in_array('change', $methodNames, true)) {
            return;
        }

        if (in_array('foreign', $methodNames, true)) {
            $this->addForeignKeyOperation($this->findMethodCallInChain($node, 'foreign'), $chainMethods);

            return;
        }

        if (in_array('json', $methodNames, true)) {
            $jsonCall = $this->findMethodCallInChain($node, 'json');
            $this->addJsonColumnOperation($jsonCall);

            return;
        }

        // Find the column type method in the chain
        $columnTypeMethod = null;
        $columnTypeCall = null;
        foreach ($chainMethods as $info) {
            if (in_array($info['name'], self::AUTO_INCREMENT_METHODS, true)) {
                $this->operations[] = new Operation(
                    type: OperationType::AddColumn,
                    column: $this->getFirstStringArg($info['node']),
                    details: ['auto_increment' => true, 'column_type' => $info['name']],
                    insideSafetyAssured: $this->insideSafetyAssured,
                );

                return;
            }

            if (in_array($info['name'], self::COLUMN_TYPE_METHODS, true)) {
                $columnTypeMethod = $info['name'];
                $columnTypeCall = $info['node'];
            }
        }

        if ($columnTypeMethod === null || $columnTypeCall === null) {
            return;
        }

        $columnName = $this->getFirstStringArg($columnTypeCall);

        $hasDefault = in_array('default', $methodNames, true);
        [$isNullable] = $this->resolveNullable($chainMethods);

        $details = [
            'column_type' => $columnTypeMethod,
            'has_default' => $hasDefault,
            'is_nullable' => $isNullable,
            'has_change' => false,
        ];

        if (! $hasDefault) {
            return;
        }

        $defaultExpression = $this->resolveDefaultExpression($chainMethods);
        $volatileDefault = $defaultExpression !== null && $this->isVolatileExpression($defaultExpression);

        // A nullable column with a plain default is only reported when the
        // default is volatile (it then rewrites the table on PostgreSQL).
        if ($isNullable && ! $volatileDefault) {
            return;
        }

        if (! $isNullable) {
            $details['has_default_not_null'] = true;
        }

        if ($defaultExpression !== null) {
            $details['default_expression'] = $defaultExpression;
        }

        if ($volatileDefault) {
            $details['volatile_default'] = true;
        }

        $this->operations[] = new Operation(
            type: OperationType::AddColumn,
            table: $this->currentCreatedTable(),
            column: $columnName,
            details: array_merge($details, $this->definitionDetails($chainMethods), $this->newTableDetails()),
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    /**
     * The column definition as written in the migration, without the
     * modifiers listed in NON_DEFINITION_METHODS (`definition`), and the
     * source of its ->default() argument (`default_source`). The suggested
     * safe sequences repeat them, so that a ->change() keeps the length,
     * precision, unsigned, charset, comment and default of the column.
     *
     * @param  array<array{name: string, node: MethodCall}>  $chainMethods
     * @return array<string, string>
     */
    private function definitionDetails(array $chainMethods): array
    {
        if ($chainMethods === []) {
            return [];
        }

        $definition = '$table';
        $defaultSource = null;

        foreach (array_reverse($chainMethods, true) as $index => $info) {
            $isTypeCall = $index === array_key_last($chainMethods);

            if ($info['name'] === 'default') {
                $defaultSource = $this->printArguments($info['node']);
            }

            if (! $isTypeCall && in_array($info['name'], self::NON_DEFINITION_METHODS, true)) {
                continue;
            }

            $definition .= '->'.$info['name'].'('.$this->printArguments($info['node']).')';
        }

        $details = ['definition' => $definition];

        if ($defaultSource !== null && $defaultSource !== '') {
            $details['default_source'] = $defaultSource;
        }

        return $details;
    }

    /**
     * Foreign key details used by the suggested sequence: referenced column
     * and ON DELETE / ON UPDATE actions.
     *
     * @param  array<array{name: string, node: MethodCall}>  $chainMethods
     * @return array<string, string>
     */
    private function foreignKeyDetails(array $chainMethods): array
    {
        $details = [];

        foreach ($chainMethods as $info) {
            $name = $info['name'];

            if ($name === 'references') {
                $column = $this->getFirstStringArg($info['node']);
                if ($column !== null) {
                    $details['referenced_column'] = $column;
                }
            } elseif ($name === 'constrained') {
                $args = $info['node']->getArgs();
                $column = isset($args[1]) ? $this->resolveStringValue($args[1]->value) : null;
                if ($column !== null) {
                    $details['referenced_column'] = $column;
                }
            } elseif ($name === 'onDelete' || $name === 'onUpdate') {
                $action = $this->getFirstStringArg($info['node']);
                if ($action !== null) {
                    $details[$name === 'onDelete' ? 'on_delete' : 'on_update'] = $action;
                }
            } elseif (isset(self::FOREIGN_KEY_ACTIONS[$name])) {
                [$clause, $action] = self::FOREIGN_KEY_ACTIONS[$name];
                $details[$clause] = $action;
            }
        }

        return $details;
    }

    private function printArguments(MethodCall $node): string
    {
        $printer = new Standard;
        $arguments = [];

        foreach ($node->getArgs() as $arg) {
            $arguments[] = ($arg->name !== null ? $arg->name->toString().': ' : '')
                .($arg->unpack ? '...' : '')
                .$printer->prettyPrintExpr($arg->value);
        }

        return implode(', ', $arguments);
    }

    /**
     * Emit the ChangeColumn operation (and SetNotNull for ->nullable(false))
     * of a ->change() chain. The column type is the first method called on
     * the Blueprint, whatever it is.
     *
     * @param  array<array{name: string, node: MethodCall}>  $chainMethods
     */
    private function addChangeColumnOperations(array $chainMethods): void
    {
        $typeCall = $chainMethods[array_key_last($chainMethods)];
        $columnName = $this->getFirstStringArg($typeCall['node']);
        [$isNullable, $hasNullableFalse] = $this->resolveNullable($chainMethods);

        $details = array_merge([
            'column_type' => $typeCall['name'],
            'has_default' => in_array('default', array_column($chainMethods, 'name'), true),
            'is_nullable' => $isNullable,
            'has_change' => true,
        ], $this->definitionDetails($chainMethods));

        $this->operations[] = new Operation(
            type: OperationType::ChangeColumn,
            column: $columnName,
            details: $details,
            insideSafetyAssured: $this->insideSafetyAssured,
        );

        if ($hasNullableFalse) {
            $this->operations[] = new Operation(
                type: OperationType::SetNotNull,
                column: $columnName,
                details: $details,
                insideSafetyAssured: $this->insideSafetyAssured,
            );
        }
    }

    /**
     * @param  array<array{name: string, node: MethodCall}>  $chainMethods
     * @return array{bool, bool} [is nullable, has ->nullable(false)]
     */
    private function resolveNullable(array $chainMethods): array
    {
        $isNullable = false;
        $hasNullableFalse = false;

        foreach ($chainMethods as $info) {
            if ($info['name'] !== 'nullable') {
                continue;
            }

            $args = $info['node']->getArgs();
            if ($args === []) {
                $isNullable = true;

                continue;
            }

            $argValue = $args[0]->value;
            if ($argValue instanceof Node\Expr\ConstFetch && mb_strtolower($argValue->name->toString()) === 'false') {
                $hasNullableFalse = true;
            } else {
                $isNullable = true;
            }
        }

        return [$isNullable, $hasNullableFalse];
    }

    /**
     * Return the SQL of a raw default value: ->default(DB::raw('...')) or
     * ->default(new Expression('...')). Plain scalar defaults are quoted by
     * Laravel and never evaluated as SQL, so they return null.
     *
     * @param  array<array{name: string, node: MethodCall}>  $chainMethods
     */
    private function resolveDefaultExpression(array $chainMethods): ?string
    {
        foreach ($chainMethods as $info) {
            if ($info['name'] !== 'default') {
                continue;
            }

            $args = $info['node']->getArgs();
            if (! isset($args[0])) {
                return null;
            }

            $value = $args[0]->value;

            if ($value instanceof StaticCall) {
                $className = $this->resolveClassName($value);
                $isDbRaw = $className !== null
                    && ($className === 'DB' || str_ends_with($className, '\DB'))
                    && $this->resolveMethodName($value) === 'raw';

                return $isDbRaw ? $this->getFirstStringArg($value) : null;
            }

            if ($value instanceof Node\Expr\New_ && $value->class instanceof Node\Name) {
                $className = $value->class->toString();
                $isExpression = $className === 'Expression' || str_ends_with($className, '\Expression');
                $args = $value->getArgs();

                return $isExpression && isset($args[0]) ? $this->resolveStringValue($args[0]->value) : null;
            }

            return null;
        }

        return null;
    }

    private function isVolatileExpression(string $expression): bool
    {
        $functions = implode('|', array_map(
            static fn (string $function): string => preg_quote($function, '/'),
            self::VOLATILE_DEFAULT_FUNCTIONS,
        ));

        return preg_match('/\b(?:'.$functions.')\s*\(/i', $expression) === 1;
    }

    /**
     * Collect all method names and their nodes in a chain by walking down via ->var
     *
     * @return array<array{name: string, node: MethodCall}>
     */
    private function collectChainMethods(MethodCall $node): array
    {
        $methods = [];
        $current = $node;

        while ($current instanceof MethodCall) {
            $name = $this->resolveMethodName($current);
            if ($name !== null) {
                $methods[] = ['name' => $name, 'node' => $current];
            }
            $current = $current->var;
        }

        return $methods;
    }

    private function findMethodCallInChain(MethodCall $node, string $targetMethod): MethodCall
    {
        $current = $node;
        while ($current instanceof MethodCall) {
            if ($this->resolveMethodName($current) === $targetMethod) {
                return $current;
            }
            $current = $current->var;
        }

        return $node;
    }

    private function addIndexOperation(MethodCall $node, string $indexType = 'index'): void
    {
        $indexColumns = $this->resolveIndexColumns($node);

        $this->operations[] = new Operation(
            type: OperationType::AddIndex,
            table: $this->currentCreatedTable(),
            details: array_merge(
                ['columns' => $indexColumns, 'column_count' => count($indexColumns), 'index_type' => $indexType],
                $this->newTableDetails(),
            ),
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    private function addUniqueOperation(MethodCall $node): void
    {
        $columnName = $this->getFirstStringArg($node);

        $this->operations[] = new Operation(
            type: OperationType::AddUniqueConstraint,
            table: $this->currentCreatedTable(),
            column: $columnName,
            details: $this->newTableDetails(),
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    /**
     * @param  array<array{name: string, node: MethodCall}>  $chainMethods
     */
    private function addForeignKeyOperation(MethodCall $node, array $chainMethods = []): void
    {
        $columnName = $this->getFirstStringArg($node);

        $onCall = null;
        foreach ($chainMethods as $info) {
            if ($info['name'] === 'on') {
                $onCall = $info['node'];
            }
        }

        $details = $this->foreignKeyDetails($chainMethods);
        if ($onCall !== null && $this->getFirstStringArg($onCall) !== null) {
            $details['referenced_table'] = $this->getFirstStringArg($onCall);
        }

        $this->operations[] = new Operation(
            type: OperationType::AddForeignKey,
            table: $this->currentCreatedTable(),
            column: $columnName,
            details: array_merge($details, $this->newTableDetails()),
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    /**
     * Emit an AddForeignKey operation for foreignId()->constrained() and
     * foreignId()->references()->on() chains.
     *
     * @param  array<array{name: string, node: MethodCall}>  $chainMethods
     */
    private function processForeignIdChain(array $chainMethods): void
    {
        $foreignIdCall = null;
        $foreignIdMethod = null;
        $constrainedCall = null;
        $referencesCall = null;
        $onCall = null;

        foreach ($chainMethods as $info) {
            if (in_array($info['name'], self::FOREIGN_ID_METHODS, true)) {
                $foreignIdCall = $info['node'];
                $foreignIdMethod = $info['name'];
            }

            if ($info['name'] === 'constrained') {
                $constrainedCall = $info['node'];
            } elseif ($info['name'] === 'references') {
                $referencesCall = $info['node'];
            } elseif ($info['name'] === 'on') {
                $onCall = $info['node'];
            }
        }

        if ($foreignIdCall === null || ($constrainedCall === null && $referencesCall === null)) {
            return;
        }

        $columnName = $this->resolveForeignIdColumn($foreignIdCall, $foreignIdMethod);

        $referencedTable = null;
        if ($constrainedCall !== null) {
            $referencedTable = $this->getFirstStringArg($constrainedCall);
        } elseif ($onCall !== null) {
            $referencedTable = $this->getFirstStringArg($onCall);
        }

        $this->operations[] = new Operation(
            type: OperationType::AddForeignKey,
            table: $this->currentCreatedTable(),
            column: $columnName,
            details: array_merge(
                [
                    'column_type' => $foreignIdMethod,
                    'constrained' => $constrainedCall !== null,
                    'referenced_table' => $referencedTable,
                ],
                $this->foreignKeyDetails($chainMethods),
                $foreignIdMethod === 'foreignIdFor' ? [] : $this->definitionDetails($chainMethods),
                $this->newTableDetails(),
            ),
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    /**
     * foreignIdFor(Model::class, 'column') takes the column name as its second
     * argument; the other foreign id methods take it as their first one.
     */
    private function resolveForeignIdColumn(MethodCall $node, ?string $method): ?string
    {
        if ($method !== 'foreignIdFor') {
            return $this->getFirstStringArg($node);
        }

        $args = $node->getArgs();

        return isset($args[1]) ? $this->resolveStringValue($args[1]->value) : null;
    }

    private function addDropIndexOperation(MethodCall $node, string $indexType): void
    {
        $target = $this->resolveDropTarget($node);

        $this->operations[] = new Operation(
            type: OperationType::RemoveIndex,
            column: $target['columns'][0] ?? null,
            details: [
                'index_type' => $indexType,
                'index_name' => $target['name'],
                'columns' => $target['columns'],
            ],
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    private function addDropForeignOperation(MethodCall $node): void
    {
        $target = $this->resolveDropTarget($node);

        $this->addRemoveForeignKeyOperation($target['columns'][0] ?? null, $target['name'], $target['columns']);
    }

    private function addDropConstrainedForeignIdOperation(MethodCall $node): void
    {
        $columnName = $this->getFirstStringArg($node);

        $this->addRemoveForeignKeyOperation($columnName, null, $columnName === null ? [] : [$columnName]);
        $this->addDropColumnOperation($node);
    }

    private function addDropForeignIdForOperation(MethodCall $node, bool $dropColumn): void
    {
        $columnName = $this->resolveForeignIdColumn($node, 'foreignIdFor');

        $this->addRemoveForeignKeyOperation($columnName, null, $columnName === null ? [] : [$columnName]);

        if ($dropColumn) {
            $this->operations[] = new Operation(
                type: OperationType::RemoveColumn,
                column: $columnName,
                insideSafetyAssured: $this->insideSafetyAssured,
            );
        }
    }

    /**
     * @param  array<string>  $columns
     */
    private function addRemoveForeignKeyOperation(?string $columnName, ?string $foreignKeyName, array $columns): void
    {
        $this->operations[] = new Operation(
            type: OperationType::RemoveForeignKey,
            column: $columnName,
            details: [
                'foreign_key_name' => $foreignKeyName,
                'columns' => $columns,
            ],
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    /**
     * Laravel drop methods accept either the index name (a string) or the
     * list of indexed columns (an array) from which the name is derived.
     *
     * @return array{name: string|null, columns: array<string>}
     */
    private function resolveDropTarget(MethodCall $node): array
    {
        $args = $node->getArgs();
        if (! isset($args[0])) {
            return ['name' => null, 'columns' => []];
        }

        $arg = $args[0]->value;

        if ($arg instanceof Node\Expr\Array_) {
            return ['name' => null, 'columns' => $this->resolveIndexColumns($node)];
        }

        return ['name' => $this->resolveStringValue($arg), 'columns' => []];
    }

    private function isInsideCreateTable(): bool
    {
        return $this->createTableStack !== [];
    }

    private function currentCreatedTable(): ?string
    {
        $lastKey = array_key_last($this->createTableStack);

        return $lastKey === null ? null : $this->createTableStack[$lastKey];
    }

    /**
     * @return array<string, bool>
     */
    private function newTableDetails(): array
    {
        return $this->isInsideCreateTable() ? ['new_table' => true] : [];
    }

    private function addJsonColumnOperation(MethodCall $node): void
    {
        $columnName = $this->getFirstStringArg($node);

        $this->operations[] = new Operation(
            type: OperationType::AddColumn,
            column: $columnName,
            details: ['column_type' => 'json'],
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    private function addRenameTableOperation(StaticCall|MethodCall $node): void
    {
        $args = $node->getArgs();
        $from = isset($args[0]) ? $this->resolveStringValue($args[0]->value) : null;
        $to = isset($args[1]) ? $this->resolveStringValue($args[1]->value) : null;

        $this->operations[] = new Operation(
            type: OperationType::RenameTable,
            table: $from,
            details: ['from' => $from, 'to' => $to],
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    private function addDropTableOperation(StaticCall|MethodCall $node): void
    {
        $tableName = $this->getFirstStringArg($node);

        $this->operations[] = new Operation(
            type: OperationType::DropTable,
            table: $tableName,
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    private function addSchemaDropColumnsOperation(StaticCall|MethodCall $node): void
    {
        $args = $node->getArgs();
        $table = $this->getFirstStringArg($node);
        $columns = [];

        if (isset($args[1])) {
            $value = $args[1]->value;
            if ($value instanceof Node\Expr\Array_) {
                foreach ($value->items as $item) {
                    $columns[] = $this->resolveStringValue($item->value);
                }
            } else {
                $columns[] = $this->resolveStringValue($value);
            }
        }

        foreach ($columns === [] ? [null] : $columns as $column) {
            $this->operations[] = new Operation(
                type: OperationType::RemoveColumn,
                table: $table,
                column: $column,
                insideSafetyAssured: $this->insideSafetyAssured,
            );
        }
    }

    private function addDropColumnHelperOperations(MethodCall $node, string $method): void
    {
        $columns = self::DROP_COLUMN_HELPERS[$method];
        $argument = $this->getFirstStringArg($node);

        if ($method === 'dropMorphs' || $method === 'dropNullableMorphs') {
            $columns = $argument === null ? [null] : [$argument.'_type', $argument.'_id'];
        } elseif ($argument !== null && str_starts_with($method, 'dropSoftDeletes')) {
            $columns = [$argument];
        }

        foreach ($columns as $column) {
            $this->operations[] = new Operation(
                type: OperationType::RemoveColumn,
                table: $this->currentTable(),
                column: $column,
                details: ['method' => $method],
                insideSafetyAssured: $this->insideSafetyAssured,
            );
        }
    }

    private function addBlueprintDropTableOperation(MethodCall $node): void
    {
        $this->operations[] = new Operation(
            type: OperationType::DropTable,
            table: $this->getFirstStringArg($node) ?? $this->currentTable(),
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    private function addBlueprintRenameTableOperation(MethodCall $node): void
    {
        $from = $this->currentTable();
        $to = $this->getFirstStringArg($node);

        $this->operations[] = new Operation(
            type: OperationType::RenameTable,
            table: $from,
            details: ['from' => $from, 'to' => $to],
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    private function currentTable(): ?string
    {
        $lastKey = array_key_last($this->tableStack);

        return $lastKey === null ? null : $this->tableStack[$lastKey];
    }

    private function addDropColumnOperation(MethodCall $node): void
    {
        $columnName = $this->getFirstStringArg($node);

        $this->operations[] = new Operation(
            type: OperationType::RemoveColumn,
            column: $columnName,
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    private function addRenameColumnOperation(MethodCall $node): void
    {
        $args = $node->getArgs();
        $from = isset($args[0]) ? $this->resolveStringValue($args[0]->value) : null;
        $to = isset($args[1]) ? $this->resolveStringValue($args[1]->value) : null;

        $this->operations[] = new Operation(
            type: OperationType::RenameColumn,
            column: $from,
            details: ['from' => $from, 'to' => $to],
            insideSafetyAssured: $this->insideSafetyAssured,
        );
    }

    /**
     * @return array<string>
     */
    private function resolveIndexColumns(MethodCall $node): array
    {
        $args = $node->getArgs();
        if (! isset($args[0])) {
            return [];
        }

        $arg = $args[0]->value;

        if ($arg instanceof String_) {
            return [$arg->value];
        }

        if ($arg instanceof Node\Expr\Array_) {
            $columns = [];
            foreach ($arg->items as $item) {
                if ($item->value instanceof String_) {
                    $columns[] = $item->value->value;
                }
            }

            return $columns;
        }

        return [];
    }

    private function resolveClassName(StaticCall $node): ?string
    {
        if ($node->class instanceof Node\Name) {
            return $node->class->toString();
        }

        return null;
    }

    private function resolveMethodName(StaticCall|MethodCall $node): ?string
    {
        if ($node->name instanceof Node\Identifier) {
            return $node->name->toString();
        }

        return null;
    }

    private function getFirstStringArg(StaticCall|MethodCall $node): ?string
    {
        $args = $node->getArgs();
        if (! isset($args[0])) {
            return null;
        }

        return $this->resolveStringValue($args[0]->value);
    }

    private function resolveStringValue(Node\Expr $expr): ?string
    {
        if ($expr instanceof String_) {
            return $expr->value;
        }

        return null;
    }
}
