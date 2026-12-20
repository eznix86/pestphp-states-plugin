<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Computer;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class Computer
{
    private string $state = 'off';

    private bool $unsavedWork = false;

    private bool $recovering = false;

    public function __construct(
        private readonly PowerSupply $power,
        private readonly Battery $battery,
        private readonly bool $wakeSkipsLock = false,
        private readonly bool $lowBatteryPowersOff = false,
        private readonly bool $wakeWorksFromOff = false,
        private readonly bool $sleepWorksWhileBooting = false,
        private readonly bool $crashedBootHangs = false,
        private readonly bool $shutdownWaitsForUnsavedWork = false,
    ) {}

    public function powerOn(): void
    {
        $this->from('off', 'crashed');
        $this->recovering = $this->state === 'crashed';
        $this->state = $this->power->isStable() ? 'booting' : 'crashed';
    }

    public function finishBoot(): void
    {
        $this->from('booting', 'restarting');

        if ($this->crashedBootHangs && $this->recovering) {
            throw new NotAllowed;
        }

        $this->state = 'locked';
        $this->recovering = false;
    }

    public function lock(): void
    {
        $this->from('on');
        $this->state = 'locked';
    }

    public function unlock(string $pin): void
    {
        $this->from('locked');

        if ($pin !== '1234') {
            throw new NotAllowed;
        }

        $this->state = 'on';
    }

    public function edit(): void
    {
        $this->from('on');
        $this->unsavedWork = true;
    }

    public function sleep(): void
    {
        $this->sleepWorksWhileBooting ? $this->from('on', 'locked', 'booting') : $this->from('on', 'locked');
        $this->state = 'sleeping';
    }

    public function wake(): void
    {
        $this->wakeWorksFromOff ? $this->from('sleeping', 'off') : $this->from('sleeping');

        if ($this->state === 'sleeping' && $this->battery->level() < 10) {
            $this->state = $this->lowBatteryPowersOff ? 'off' : 'hibernating';
            $this->unsavedWork = $this->unsavedWork && ! $this->lowBatteryPowersOff;

            return;
        }

        $this->state = $this->wakeSkipsLock ? 'on' : 'locked';
    }

    public function hibernate(): void
    {
        $this->from('on', 'locked', 'sleeping');
        $this->state = 'hibernating';
    }

    public function resume(): void
    {
        $this->from('hibernating');
        $this->state = 'locked';
    }

    public function restart(): void
    {
        $this->from('on', 'locked');
        $this->state = 'restarting';
        $this->unsavedWork = false;
    }

    public function shutdown(): void
    {
        $this->from('on', 'locked');
        $this->state = 'shutting_down';
    }

    public function finishShutdown(): void
    {
        $this->from('shutting_down');

        if ($this->shutdownWaitsForUnsavedWork && $this->unsavedWork) {
            throw new NotAllowed;
        }

        $this->state = 'off';
        $this->unsavedWork = false;
    }

    public function pressPowerButton(): void
    {
        match ($this->state) {
            'off', 'crashed' => $this->powerOn(),
            'on', 'locked' => $this->shutdown(),
            'sleeping' => $this->wake(),
            'hibernating' => $this->resume(),
            default => throw new NotAllowed,
        };
    }

    public function unplug(): void
    {
        $this->from('booting', 'on', 'locked', 'sleeping', 'restarting', 'shutting_down', 'hibernating');

        if ($this->state === 'hibernating') {
            $this->state = 'off';

            return;
        }

        $this->state = 'crashed';
        $this->unsavedWork = false;
    }

    public function state(): string
    {
        return $this->state;
    }

    public function hasUnsavedWork(): bool
    {
        return $this->unsavedWork;
    }

    private function from(string ...$states): void
    {
        if (! in_array($this->state, $states, true)) {
            throw new NotAllowed;
        }
    }
}
