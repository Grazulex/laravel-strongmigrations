<?php

declare(strict_types=1);

namespace Grazulex\StrongMigrations\Rules;

use Grazulex\StrongMigrations\Contracts\RuleInterface;
use Grazulex\StrongMigrations\Data\DatabaseContext;
use Grazulex\StrongMigrations\Data\Operation;
use Grazulex\StrongMigrations\Data\Severity;
use Grazulex\StrongMigrations\Data\Violation;
use Grazulex\StrongMigrations\Exceptions\DangerousOperationException;
use Grazulex\StrongMigrations\StrongMigrations;

class RuleEngine
{
    /**
     * Rule id of the violations raised by checks registered with
     * StrongMigrations::addCheck(). It can be listed in `disabled_checks`.
     */
    public const string CUSTOM_CHECK_ID = 'custom_check';

    /**
     * @var array<RuleInterface>
     */
    private array $rules = [];

    /**
     * @var array<string>
     */
    private array $disabledChecks = [];

    public function addRule(RuleInterface $rule): void
    {
        $this->rules[] = $rule;
    }

    /**
     * @param  array<string>  $checks
     */
    public function setDisabledChecks(array $checks): void
    {
        $this->disabledChecks = $checks;
    }

    /**
     * @param  array<Operation>  $operations
     * @return array<Violation>
     */
    public function check(array $operations, DatabaseContext $context): array
    {
        $violations = [];

        foreach ($operations as $operation) {
            if ($operation->insideSafetyAssured) {
                continue;
            }

            foreach ($this->rules as $rule) {
                if ($this->isRuleDisabled($rule)) {
                    continue;
                }

                if (! $this->ruleAppliesForDriver($rule, $context->driver)) {
                    continue;
                }

                $violation = $rule->check($operation, $context);
                if ($violation !== null) {
                    $violations[] = $violation;
                }
            }

            array_push($violations, ...$this->runCustomChecks($operation, $context));
        }

        return $violations;
    }

    /**
     * Run the checks registered with StrongMigrations::addCheck(). A check
     * reports a problem by calling StrongMigrations::stop() or by returning
     * a Violation (or a list of them).
     *
     * @return array<Violation>
     */
    private function runCustomChecks(Operation $operation, DatabaseContext $context): array
    {
        if (in_array(self::CUSTOM_CHECK_ID, $this->disabledChecks, true)) {
            return [];
        }

        $violations = [];

        foreach (StrongMigrations::getCustomChecks() as $check) {
            try {
                $result = $check($operation, $context);
            } catch (DangerousOperationException $exception) {
                $violations[] = new Violation(
                    ruleId: self::CUSTOM_CHECK_ID,
                    severity: Severity::High,
                    message: $exception->getMessage(),
                    table: $operation->table,
                    column: $operation->column,
                );

                continue;
            }

            foreach (is_array($result) ? $result : [$result] as $violation) {
                if ($violation instanceof Violation) {
                    $violations[] = $violation;
                }
            }
        }

        return $violations;
    }

    private function isRuleDisabled(RuleInterface $rule): bool
    {
        return in_array($rule->id(), $this->disabledChecks, true);
    }

    private function ruleAppliesForDriver(RuleInterface $rule, string $driver): bool
    {
        $appliesTo = $rule->appliesTo();

        if ($appliesTo === [] || $appliesTo === ['*']) {
            return true;
        }

        return in_array($driver, $appliesTo, true);
    }
}
