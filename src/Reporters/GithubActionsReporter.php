<?php

declare(strict_types=1);

namespace Grazulex\StrongMigrations\Reporters;

use Grazulex\StrongMigrations\Contracts\ReporterInterface;
use Grazulex\StrongMigrations\Data\Severity;
use Grazulex\StrongMigrations\Data\Violation;

class GithubActionsReporter implements ReporterInterface
{
    /**
     * @param  array<Violation>  $violations
     */
    public function report(array $violations, string $migrationName): string
    {
        if ($violations === []) {
            return '';
        }

        $lines = [];

        foreach ($violations as $violation) {
            $level = $this->severityToLevel($violation->severity);
            $file = $this->escapeProperty($migrationName);
            $title = $this->escapeProperty($violation->ruleId);
            $message = $this->escapeData($violation->message);

            $lines[] = "::{$level} file={$file},title={$title}::{$message}";
        }

        return implode("\n", $lines);
    }

    /**
     * Escape a workflow command message, like @actions/core does: a raw
     * line break (\n or \r) would end the command and start a new one.
     */
    private function escapeData(string $value): string
    {
        return str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $value);
    }

    /**
     * Escape a workflow command property value (file, title).
     */
    private function escapeProperty(string $value): string
    {
        return str_replace([':', ','], ['%3A', '%2C'], $this->escapeData($value));
    }

    private function severityToLevel(Severity $severity): string
    {
        return match ($severity) {
            Severity::High, Severity::Medium => 'error',
            Severity::Low, Severity::Warning => 'warning',
        };
    }
}
