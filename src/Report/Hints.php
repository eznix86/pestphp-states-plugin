<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Report;

use Eznix86\PestStates\Result\Failure;
use Eznix86\PestStates\Result\FailureKind;
use Eznix86\PestStates\Result\Query;
use Eznix86\PestStates\Result\QueryType;
use Eznix86\PestStates\Result\Step;

final class Hints
{
    public static function for(Failure $failure): ?string
    {
        if ($failure->kind === FailureKind::Deadlocked) {
            return self::deadlock($failure);
        }

        return self::race($failure) ?? self::retry($failure);
    }

    private static function retry(Failure $failure): ?string
    {
        foreach ($failure->steps as $index => $step) {
            foreach ($step->fakeCalls as $call) {
                if (! $call->threw()) {
                    continue;
                }

                foreach (array_slice($failure->steps, $index + 1) as $later) {
                    foreach ($later->fakeCalls as $retry) {
                        if ($retry->class === $call->class && $retry->method === $call->method && ! $retry->threw()) {
                            return sprintf(
                                '%s threw %s, then was called again and succeeded. Send an idempotency key with each call, or check for an earlier attempt before retrying.',
                                $call->label(),
                                (new \ReflectionClass($call->outcome instanceof \Throwable ? $call->outcome : \stdClass::class))->getShortName(),
                            );
                        }
                    }
                }
            }
        }

        return null;
    }

    private static function race(Failure $failure): ?string
    {
        $step = array_values(array_filter($failure->steps, fn (Step $step): bool => $step->times > 1))[0] ?? null;

        if (! $step instanceof Step) {
            return null;
        }

        $readers = [];

        foreach ($step->queries as $query) {
            if ($query->table === null) {
                continue;
            }

            if ($query->type->writes()) {
                break;
            }

            if ($query->type === QueryType::Select && ! $query->locked) {
                $readers[$query->table][$query->fiber] = true;
            }
        }

        foreach ($readers as $table => $fibers) {
            if (count($fibers) > 1) {
                return sprintf('Both requests read %s before either wrote it, with no lock. Lock the row with ->lockForUpdate() inside DB::transaction().', $table);
            }
        }

        return null;
    }

    private static function deadlock(Failure $failure): string
    {
        $shared = array_filter(
            array_merge(...array_map(fn (Step $step): array => $step->queries, $failure->steps)),
            fn (Query $query): bool => $query->locked && preg_match('/for share|lock in share mode/i', $query->sql) === 1,
        );

        return $shared === []
            ? 'Take the row locks in the same order in every request.'
            : 'Each request holds a shared lock and then tries to write. Take the lock with ->lockForUpdate() from the start.';
    }
}
