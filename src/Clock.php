<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Eznix86\PestStates\Result\Step;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class Clock
{
    private const string TIME_OF_DAY = '/^\d{1,2}:\d{2}(:\d{2})?$/';

    public static string $probe = Carbon::class;

    private readonly Carbon|CarbonImmutable|null $saved;

    private Carbon $day;

    private ?Carbon $now = null;

    public function __construct()
    {
        self::assertInstalled();

        $this->saved = Carbon::hasTestNow() ? Carbon::getTestNow() : null;
        $this->day = Carbon::now()->startOfDay();
    }

    public static function assertInstalled(): void
    {
        if (! class_exists(self::$probe)) {
            throw new LogicException('atTimes() needs nesbot/carbon. Run: composer require nesbot/carbon --dev');
        }
    }

    public static function assertValid(string $value): void
    {
        self::assertInstalled();

        if (preg_match(self::TIME_OF_DAY, $value) === 1) {
            Carbon::createFromTimeString($value);

            return;
        }

        try {
            Carbon::parse($value);
        } catch (Throwable) {
            throw new InvalidArgumentException(sprintf('atTimes() takes a time of day such as \'23:59\' or a date and time such as \'2026-01-31 23:59\'. [%s] is neither.', $value));
        }
    }

    public function apply(Step $step): void
    {
        if ($step->time === null) {
            return;
        }

        $now = $this->resolve($step->time);
        $this->now = $now;
        Carbon::setTestNow($now->copy());
        $step->now = $now->format('Y-m-d H:i');
    }

    public function advance(?Carbon $due, Step $step): void
    {
        $now = $this->now ?? Carbon::now();

        if (! $due instanceof Carbon || ! $due->greaterThan($now)) {
            return;
        }

        $this->now = $due->copy();
        $this->day = $due->copy()->startOfDay();
        Carbon::setTestNow($this->now->copy());
        $step->now = $this->now->format('Y-m-d H:i');
    }

    public function now(): Carbon
    {
        return Carbon::now();
    }

    public function fingerprint(): string
    {
        return $this->now?->format('Y-m-d H:i:s') ?? '';
    }

    public function restore(): void
    {
        Carbon::setTestNow($this->saved);
    }

    private function resolve(string $value): Carbon
    {
        if (preg_match(self::TIME_OF_DAY, $value) !== 1) {
            $moment = Carbon::parse($value);
            $this->day = $moment->copy()->startOfDay();

            return $moment;
        }

        $moment = $this->day->copy()->setTimeFromTimeString($value);

        if ($this->now instanceof Carbon && $moment->lessThan($this->now)) {
            $this->day = $this->day->copy()->addDay();
            $moment = $this->day->copy()->setTimeFromTimeString($value);
        }

        return $moment;
    }
}
