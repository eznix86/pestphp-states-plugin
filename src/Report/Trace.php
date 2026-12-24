<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Report;

use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Result\FakeCall;
use Eznix86\PestStates\Result\Query;
use Eznix86\PestStates\Result\QueryType;
use Eznix86\PestStates\Result\Result;
use Eznix86\PestStates\Result\Step;
use Eznix86\PestStates\Scenario;
use Eznix86\PestStates\Spec\Rule;
use Eznix86\PestStates\Spec\RuleKind;
use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Stats;
use Eznix86\PestStates\Store\Snapshot;
use Eznix86\PestStates\Support\Name;
use Illuminate\Database\Eloquent\Factories\Factory;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use Throwable;

final class Trace
{
    public static function render(Spec $spec, Result $result, ?string $hint): string
    {
        $failure = $result->failure;
        assert($failure instanceof Failure);

        $lines = [self::headline($spec, $failure, $result), ''];

        if ($failure->steps !== [] || $failure->loop !== null) {
            $lines = [...$lines, ...self::steps($spec, $failure), ''];
        }

        $location = self::location($spec, $failure);

        if ($location !== null) {
            $lines[] = '    '.$location;
            $lines[] = '';
        }

        $lines[] = '  '.self::explanation($spec, $failure, $result);

        if ($hint !== null) {
            $lines[] = '  Hint: '.$hint;
        }

        if ($result->seed !== null) {
            $lines[] = '  Random run: repeat it with --random --seed='.$result->seed;
        }

        return implode("\n", $lines);
    }

    /**
     * @param  list<mixed>  $arguments
     */
    public static function call(string $method, array $arguments): string
    {
        $snapshot = new Snapshot;

        return $method.'('.implode(', ', array_map($snapshot->short(...), $arguments)).')';
    }

    /**
     * @param  array{method: string, arguments: list<mixed>}  $option
     */
    private static function option(array $option): string
    {
        $class = $option['arguments'][0] ?? null;

        $label = $option['arguments'][2] ?? null;

        return $option['method'] === 'job' && is_string($class) ? (is_string($label) ? $label : 'job '.Name::short($class)) : $option['method'].'()';
    }

    private static function label(Step $step): string
    {
        if ($step->racers !== []) {
            return implode(' and ', array_map(fn (array $racer, int $index): string => '#'.($index + 1).' '.self::call($racer['method'], $racer['arguments']), $step->racers, array_keys($step->racers)));
        }

        return $step->job === null ? self::call($step->method, $step->arguments) : ($step->label ?? 'job '.Name::short($step->job));
    }

    private static function headline(Spec $spec, Failure $failure, Result $result): string
    {
        $count = count($failure->steps);
        $after = sprintf('after %d step%s', $count, $count === 1 ? '' : 's');
        $what = match ($failure->kind) {
            FailureKind::RuleBroken => 'toNever broken',
            FailureKind::StepBroken => 'onEveryStep broken',
            FailureKind::EndUpMissed => 'toEndUp not true at the end of a path',
            FailureKind::Stalled => 'toNeverStall: stuck',
            FailureKind::Unexpected => 'unexpected exception',
            FailureKind::BugNotFound => 'not->toNever found no bug',
            FailureKind::Refused => 'call refused',
            FailureKind::Deadlocked => 'deadlock',
            FailureKind::CountsUnreachable => 'call counts cannot be met',
            FailureKind::Uncovered => 'strict(): the test leaves part of its model unused',
            FailureKind::LivenessBroken => ($failure->rule?->kind->value ?? 'liveness rule').' not met',
            FailureKind::Undecided => ($failure->rule?->kind->value ?? 'liveness rule').' cannot be decided',
        };

        $after = $failure->kind === FailureKind::LivenessBroken ? self::loopSummary($failure) : $after;

        $stats = in_array($failure->kind, [FailureKind::CountsUnreachable, FailureKind::Uncovered, FailureKind::Undecided], true) ? Stats::count($result->states, 'state') : ($failure->kind === FailureKind::BugNotFound
            ? sprintf('explored %s', Stats::line($result->states, $result->steps, $result->seconds, $result->complete, $result->seed))
            : sprintf('%s · %s', $after, Stats::count($result->states, 'state')));

        return sprintf('%s: %s, %s', $spec->testName, $what, $stats);
    }

    private static function loopSummary(Failure $failure): string
    {
        $before = $failure->loop ?? 0;
        $repeating = count($failure->steps) - $before;

        return sprintf(
            'after %d step%s, then %s',
            $before,
            $before === 1 ? '' : 's',
            $repeating === 0 ? 'it can stop' : sprintf('%d step%s repeat', $repeating, $repeating === 1 ? '' : 's'),
        );
    }

    /**
     * @return list<string>
     */
    private static function steps(Spec $spec, Failure $failure): array
    {
        $rows = [];
        $last = array_key_last($failure->steps);

        foreach ($failure->steps as $index => $step) {
            $rows[] = [
                (string) ($index + 1),
                self::label($step).($step->times > 1 ? ($step->racers === [] ? sprintf(' ×%d, running at the same time', $step->times) : ', running at the same time') : '').($step->now === null ? '' : ' at '.$step->now),
                self::fakes($step),
                $index === $last && $failure->kind === FailureKind::Unexpected && $failure->exception instanceof Throwable
                    ? self::thrown($failure)
                    : self::changes($step, $index === $last && $failure->kind === FailureKind::StepBroken),
                self::marker($failure, $index === $last),
            ];
        }

        $widths = [0, 0, 0, 0];

        foreach ($rows as $row) {
            foreach ([0, 1, 2, 3] as $column) {
                $widths[$column] = max($widths[$column], mb_strlen($row[$column]));
            }
        }

        $lines = ['    '.self::subject($spec)];

        foreach ($rows as $index => $row) {
            if ($index === $failure->loop) {
                $lines[] = '    then repeats forever:';
            }

            $cells = [];

            foreach ([0, 1, 2, 3] as $column) {
                $cells[] = $row[$column].str_repeat(' ', $widths[$column] - mb_strlen($row[$column]));
            }

            $lines[] = rtrim('    '.implode('  ', $cells).'  '.$row[4]);

            foreach ($failure->steps[$index]->queries as $query) {
                $lines[] = '       #'.$query->fiber.'  '.self::query($query);
            }
        }

        if ($failure->loop !== null && $failure->loop === count($rows)) {
            array_push($lines, '    then repeats forever:', '      (no step: nothing makes the system move)');
        }

        return $lines;
    }

    private static function query(Query $query): string
    {
        return match ($query->type) {
            QueryType::Begin, QueryType::Commit, QueryType::Rollback => $query->type->value,
            QueryType::Crash => 'crashed before: '.$query->sql,
            QueryType::Blocked => 'waiting for a lock: '.$query->sql,
            default => $query->sql,
        };
    }

    private static function subject(Spec $spec): string
    {
        if ($spec->subject instanceof Factory) {
            return 'new '.$spec->subjectName();
        }

        if (is_object($spec->subject)) {
            return 'instance of '.$spec->subjectName();
        }

        if (is_a($spec->subject, Scenario::class, true)) {
            return $spec->subjectName().'::start()';
        }

        return 'new '.$spec->subjectName().($spec->constructorArgs === [] ? '' : '('.implode(', ', array_map(
            fn (mixed $value, int|string $key): string => (is_string($key) ? $key.': ' : '').(new Snapshot)->short($value),
            $spec->constructorArgs,
            array_keys($spec->constructorArgs),
        )).')');
    }

    private static function fakes(Step $step): string
    {
        $snapshot = new Snapshot;

        return implode('; ', [...array_map(
            fn (FakeCall $call): string => $call->label().' → '.($call->outcome instanceof Throwable ? (new ReflectionClass($call->outcome))->getShortName() : $snapshot->short($call->outcome)),
            $step->fakeCalls,
        ), ...($step->outcome === null ? [] : [$step->outcome])]);
    }

    private static function marker(Failure $failure, bool $last): string
    {
        return match (true) {
            ! $last => '',
            $failure->kind === FailureKind::StepBroken => '<- this step',
            default => in_array($failure->kind, [FailureKind::RuleBroken, FailureKind::Unexpected], true) ? '✗' : '',
        };
    }

    private static function changes(Step $step, bool $showWas = false): string
    {
        return implode(', ', array_map(
            fn (string $value, string $field): string => $field.': '.($showWas && isset($step->was[$field]) ? $step->was[$field].' -> ' : '').$value,
            $step->changes,
            array_keys($step->changes),
        ));
    }

    private static function thrown(Failure $failure): string
    {
        assert($failure->exception instanceof Throwable);

        return (new ReflectionClass($failure->exception))->getShortName().' at '.self::relative($failure->file ?? $failure->exception->getFile()).':'.($failure->line ?? $failure->exception->getLine());
    }

    private static function location(Spec $spec, Failure $failure): ?string
    {
        if ($failure->kind === FailureKind::Unexpected || $failure->file !== null) {
            return $failure->file !== null ? self::relative($failure->file).':'.($failure->line ?? 0) : null;
        }

        if (! in_array($failure->kind, [FailureKind::RuleBroken, FailureKind::StepBroken], true) || $failure->steps === []) {
            return null;
        }

        $class = $spec->subjectClass();
        $method = $failure->steps[array_key_last($failure->steps)]->method;

        try {
            $reflection = new ReflectionMethod($class, $method);
        } catch (ReflectionException) {
            return null;
        }

        return self::relative((string) $reflection->getFileName()).':'.$reflection->getStartLine().'   '.$method.'()';
    }

    private static function explanation(Spec $spec, Failure $failure, Result $result): string
    {
        $rule = $failure->rule instanceof Rule && $failure->rule->check instanceof \Closure
            ? ClosureSource::of($failure->rule->check, $spec->closures)
            : '';

        return match ($failure->kind) {
            FailureKind::RuleBroken => 'Rule broken: toNever('.$rule.')',
            FailureKind::StepBroken => 'Rule broken: onEveryStep('.$rule.')',
            FailureKind::EndUpMissed => 'At the end of this path, toEndUp('.$rule.') is false.',
            FailureKind::Stalled => sprintf(
                'In this state %s all throw. The subject cannot move forward.',
                self::sentenceList(array_values(array_unique(array_map(self::option(...), $failure->stalledCalls)))),
            ),
            FailureKind::Unexpected => sprintf(
                '%s: %s. Not listed in mayThrow(), so this is treated as a bug.',
                $failure->exception instanceof Throwable ? $failure->exception::class : 'Exception',
                $failure->exception instanceof Throwable ? $failure->exception->getMessage() : '',
            ),
            FailureKind::BugNotFound => 'Expected a path that breaks toNever('.$rule.'), but none exists within the limits. Remove not-> if the bug is fixed.',
            FailureKind::Refused => 'A call was refused.',
            FailureKind::Deadlocked => 'Every running request waits for a row that another one holds, so none can continue.',
            FailureKind::CountsUnreachable => self::unreachable($failure),
            FailureKind::Uncovered => implode("\n  ", [...$failure->notes, 'strict() fails the test on these notes. Remove the unused calls and outcomes, or remove strict().']),
            FailureKind::LivenessBroken => self::unmet($spec, $failure, $rule),
            FailureKind::Undecided => self::undecided($failure, $rule, $result),
        };
    }

    private static function unmet(Spec $spec, Failure $failure, string $rule): string
    {
        $kind = $failure->rule?->kind;
        $source = $kind?->value.'('.$rule.')';
        $trigger = $failure->rule?->when instanceof \Closure ? 'whenever('.ClosureSource::of($failure->rule->when, $spec->closures).')->' : '';

        $meaning = match ($kind) {
            RuleKind::AlwaysEventually => 'stops being true for good',
            RuleKind::EventuallyAlways => 'keeps flipping back to false',
            default => 'never becomes true',
        };

        return implode("\n  ", [sprintf('%s%s %s on this path.', $trigger, $source, $meaning), ...($failure->advice === null ? [] : [$failure->advice])]);
    }

    private static function undecided(Failure $failure, string $rule, Result $result): string
    {
        $source = ($failure->rule?->kind->value ?? 'liveness rule').'('.$rule.')';

        return $result->seed !== null
            ? sprintf('A random run does not visit every state, so %s cannot be decided. Run it without --random.', $source)
            : sprintf('maxSteps %d cut the exploration short, so %s cannot be decided. A liveness rule needs every state. Raise maxSteps().', $failure->maxSteps ?? 0, $source);
    }

    private static function unreachable(Failure $failure): string
    {
        $counts = array_map(
            fn (int $times, string $method): string => sprintf('%s() exactly %d time%s', $method, $times, $times === 1 ? '' : 's'),
            $failure->exactCalls,
            array_keys($failure->exactCalls),
        );

        $refused = $failure->refused === [] ? '' : sprintf(' %s %s always refused.', self::sentenceList(array_map(fn (string $method): string => $method.'()', $failure->refused)), count($failure->refused) === 1 ? 'was' : 'were');

        return sprintf(
            'No path calls %s within maxSteps %d.%s Raise maxSteps, lower the counts, or use atMost()->times() when the call may be skipped.',
            self::sentenceList($counts),
            $failure->maxSteps ?? 0,
            $refused,
        );
    }

    /**
     * @param  list<string>  $items
     */
    private static function sentenceList(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items).' and '.$last;
    }

    private static function relative(string $path): string
    {
        $base = getcwd().DIRECTORY_SEPARATOR;

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }
}
