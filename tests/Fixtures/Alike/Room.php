<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Alike;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

final class Room
{
    public const string FIRST = 'lamp1';

    /**
     * @var array<string, true>
     */
    private array $on = [];

    public function __construct(private readonly bool $faulty = false, ?string $startOn = null)
    {
        if ($startOn !== null) {
            $this->on[$startOn] = true;
        }
    }

    public function switchOn(string $lamp): void
    {
        if (isset($this->on[$lamp])) {
            throw new NotAllowed;
        }

        if ($this->faulty && $lamp === 'lamp2' && $this->on !== []) {
            return;
        }

        $this->on[$lamp] = true;
    }

    public function switchOff(string $lamp): void
    {
        if (! isset($this->on[$lamp])) {
            throw new NotAllowed;
        }

        unset($this->on[$lamp]);
    }

    public function isOn(string $lamp): bool
    {
        return isset($this->on[$lamp]);
    }

    public function lit(): int
    {
        return count($this->on);
    }

    public function onlyTheOthersAreLit(): bool
    {
        return ! $this->isOn('lamp1') && $this->isOn('lamp2') && $this->isOn('lamp3') && $this->isOn('lamp4');
    }
}
