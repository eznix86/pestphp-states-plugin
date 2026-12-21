<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

final readonly class SizeGuard
{
    private const float MEMORY_SHARE = 0.8;

    public function __construct(private int $maxStates = Settings::DEFAULT_MAX_STATES, private ?int $memoryLimit = null) {}

    public static function forIni(int $maxStates): self
    {
        return new self($maxStates, self::bytes(ini_get('memory_limit')));
    }

    public function check(int $states, int $depth): void
    {
        if ($states > $this->maxStates) {
            throw StateSpaceTooLarge::byStates($states, $depth, $this->maxStates);
        }

        $used = memory_get_usage();

        if ($this->memoryLimit !== null && $used > (int) ($this->memoryLimit * self::MEMORY_SHARE)) {
            throw StateSpaceTooLarge::byMemory($states, $depth, $used, $this->memoryLimit);
        }
    }

    public static function bytes(string $value): ?int
    {
        $value = trim($value);

        if ($value === '' || (int) $value <= 0) {
            return null;
        }

        $units = ['k' => 1024, 'm' => 1048576, 'g' => 1073741824];

        return (int) $value * ($units[strtolower(substr($value, -1))] ?? 1);
    }
}
