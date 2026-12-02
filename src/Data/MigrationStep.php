<?php

declare(strict_types=1);

namespace Grazulex\StrongMigrations\Data;

/**
 * One step of a safe multi-step migration sequence suggested for a blocking
 * operation (for example: add the column as nullable, backfill, then add the
 * constraint).
 */
final readonly class MigrationStep
{
    /**
     * @param  string  $description  What the step does and why
     * @param  string|null  $code  Code to put in the migration (or application) for this step
     * @param  bool  $separateMigration  Whether this step must ship in its own migration
     * @param  bool  $safetyAssured  Whether the step still matches a rule and must be wrapped in StrongMigrations::safetyAssured()
     */
    public function __construct(
        public string $description,
        public ?string $code = null,
        public bool $separateMigration = true,
        public bool $safetyAssured = false,
    ) {}

    /**
     * @return array{description: string, code: string|null, separate_migration: bool, safety_assured: bool}
     */
    public function toArray(): array
    {
        return [
            'description' => $this->description,
            'code' => $this->code,
            'separate_migration' => $this->separateMigration,
            'safety_assured' => $this->safetyAssured,
        ];
    }
}
