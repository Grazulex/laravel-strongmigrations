<?php

declare(strict_types=1);

namespace Grazulex\StrongMigrations\Data;

use Grazulex\StrongMigrations\Support\SafeMigrationSequence;

final readonly class Violation
{
    /**
     * @param  array<MigrationStep>  $steps  Safe multi-step migration sequence, empty when none is suggested
     */
    public function __construct(
        public string $ruleId,
        public Severity $severity,
        public string $message,
        public ?string $safeAlternative = null,
        public ?string $table = null,
        public ?string $column = null,
        public array $steps = [],
    ) {}

    public function hasSteps(): bool
    {
        return $this->steps !== [];
    }

    /**
     * The text shown to the user: the rendered step-by-step sequence when the
     * violation carries one, the safe alternative otherwise.
     */
    public function suggestion(): ?string
    {
        if ($this->hasSteps()) {
            return SafeMigrationSequence::render($this->steps);
        }

        return $this->safeAlternative;
    }
}
