<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Report;

use Closure;
use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Settings;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use Illuminate\Database\Eloquent\Factories\Factory;
use RuntimeException;

final class ReplayWriter
{
    public function write(Spec $spec, Failure $failure): ?string
    {
        if (($failure->steps === [] && $failure->loop === null) || $failure->kind === FailureKind::BugNotFound || $spec->testFile === '') {
            return null;
        }

        try {
            $contents = $this->render($spec, $failure);
        } catch (RuntimeException) {
            return null;
        }

        $path = $this->path($spec);

        if (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0777, true) && ! is_dir(dirname($path))) {
            return null;
        }

        return file_put_contents($path, $contents) === false ? null : $path;
    }

    public function path(Spec $spec): string
    {
        $base = (string) preg_replace('/Test$/', '', pathinfo($spec->testFile, PATHINFO_FILENAME));

        return (Settings::folders()->replayFolder() ?? dirname($spec->testFile).DIRECTORY_SEPARATOR.'Replays').DIRECTORY_SEPARATOR.$base.$this->studly($spec->testName).'Test.php';
    }

    public function render(Spec $spec, Failure $failure): string
    {
        $lines = ['replay('.$this->subject($spec).')'];

        if (! is_object($spec->subject) && $spec->constructorArgs !== []) {
            $lines[] = '->with('.implode(', ', array_map(
                fn (mixed $value, int|string $key): string => (is_string($key) ? $key.': ' : '').Export::value($value),
                $spec->constructorArgs,
                array_keys($spec->constructorArgs),
            )).')';
        }

        foreach ($this->outcomes($failure) as $class => $methods) {
            $lines[] = '->fake(\\'.$class.'::class, '.Export::array($methods).')';
        }

        if ($spec->watching !== []) {
            $lines[] = '->watching('.implode(', ', array_map($this->watched(...), $spec->watching)).')';
        }

        if ($spec->connection !== null) {
            $lines[] = '->onConnection('.var_export($spec->connection, true).')';
        }

        if ($spec->queue) {
            $lines[] = '->withQueue()';
        }

        if ($spec->mayCrash) {
            $lines[] = '->mayCrash()';
        }

        if ($spec->mayThrow !== []) {
            $lines[] = '->mayThrow('.implode(', ', array_map(fn (string $class): string => '\\'.$class.'::class', $spec->mayThrow)).')';
        }

        foreach ($failure->steps as $index => $step) {
            if ($index === $failure->loop) {
                $lines[] = '->thenRepeats()';
            }

            $lines[] = ($step->job === null
                ? '->call('.implode(', ', [var_export($step->method, true), ...array_map(Export::value(...), $step->arguments)]).')'
                : '->runJob('.(class_exists($step->job) ? '\\'.$step->job.'::class' : var_export($step->job, true)).($step->position > 0 ? ', '.$step->position : '').')')
                .($step->times > 1 ? '->concurrently('.$step->times.')' : '')
                .($step->times > 1 || $spec->mayCrash ? '->interleave(['.implode(', ', $step->schedule).'], ['.implode(', ', array_map(fn (string $kind): string => var_export($kind, true), $step->kinds)).'])' : '')
                .($step->time === null ? '' : '->at('.var_export($step->time, true).')');
        }

        if ($failure->loop === count($failure->steps)) {
            $lines[] = '->thenRepeats()';
        }

        if ($failure->rule instanceof Rule) {
            $lines[] = $this->rule($spec, $failure->rule, $failure);
        }

        $name = (string) preg_replace('/^(it|test)\s+/i', '', $spec->testName);

        return "<?php\n\ndeclare(strict_types=1);\n\n".$this->imports($spec)
            .'it('.var_export('replay: '.$name, true).", function () {\n    ".implode("\n        ", $lines).";\n});\n";
    }

    /**
     * @return array<class-string, array<string, list<mixed>>>
     */
    private function outcomes(Failure $failure): array
    {
        $outcomes = [];

        foreach ($failure->steps as $step) {
            foreach ($step->fakeCalls as $call) {
                $outcomes[$call->class][$call->method][] = $call->outcome;
            }
        }

        return $outcomes;
    }

    private function rule(Spec $spec, Rule $rule, Failure $failure): string
    {
        $source = fn (?Closure $closure): string => $closure instanceof Closure ? ClosureSource::of($closure, $spec->closures) : '';

        return match ($rule->kind) {
            RuleKind::Never => '->toNever('.$source($rule->check).')',
            RuleKind::EndUp => ($rule->when instanceof Closure ? '->whenever('.$source($rule->when).')' : '').'->toEndUp('.$source($rule->check).')',
            RuleKind::Eventually => ($rule->when instanceof Closure ? '->whenever('.$source($rule->when).')' : '').'->toEventually('.$source($rule->check).')',
            RuleKind::AlwaysEventually => '->toAlwaysEventually('.$source($rule->check).')',
            RuleKind::EventuallyAlways => '->toEventuallyAlways('.$source($rule->check).')',
            RuleKind::Stall => '->toNeverStall(['.implode(', ', array_map(
                fn (array $call): string => '['.var_export($call['method'], true).', '.Export::array($call['arguments']).']',
                $failure->stalledCalls,
            )).']'.($rule->check instanceof Closure ? ', unless: '.ClosureSource::of($rule->check, $spec->closures) : '').')',
        };
    }

    private function watched(string $entry): string
    {
        return class_exists($entry) ? '\\'.$entry.'::class' : var_export($entry, true);
    }

    private function subject(Spec $spec): string
    {
        if ($spec->subject instanceof Factory) {
            return SubjectSource::of($spec->testFile, $spec->testLine);
        }

        return is_object($spec->subject) ? Export::value($spec->subject) : '\\'.$spec->subject.'::class';
    }

    private function imports(Spec $spec): string
    {
        $lines = file($spec->testFile, FILE_IGNORE_NEW_LINES);
        $source = $lines === false ? [] : $lines;
        $uses = array_filter($source, fn (string $line): bool => preg_match('/^use\s+[^({]+;$/', $line) === 1);

        return $uses === [] ? '' : implode("\n", $uses)."\n\n";
    }

    private function studly(string $name): string
    {
        $name = (string) preg_replace(['/^(it|test)\s+/i', '/\swith\s+(data set|dataset).*$/i'], '', $name);

        $words = preg_split('/[^a-z0-9]+/i', $name, -1, PREG_SPLIT_NO_EMPTY);

        return implode('', array_map(ucfirst(...), $words === false ? [] : $words));
    }
}
