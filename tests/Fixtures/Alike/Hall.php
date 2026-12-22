<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Alike;

use Eznix86\PestStates\Tests\Fixtures\NotAllowed;
use RuntimeException;

final class Hall
{
    /**
     * @var array<string, true>
     */
    private array $on = [];

    private ?string $first = null;

    public function __construct(private readonly bool $refuses = false, private readonly bool $explodes = false) {}

    public function switchOn(string $lamp): void
    {
        if (isset($this->on[$lamp])) {
            throw new NotAllowed;
        }

        $this->first ??= $lamp;

        if ($lamp === 'lamp3' && $this->first === 'lamp2') {
            if ($this->refuses) {
                throw new NotAllowed;
            }

            if ($this->explodes) {
                throw new RuntimeException('boom');
            }

            return;
        }

        $this->on[$lamp] = true;
    }

    public function lit(): int
    {
        return count($this->on);
    }
}
