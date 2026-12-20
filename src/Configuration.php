<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

final class Configuration
{
    private int $maxSteps = Settings::DEFAULT_MAX_STEPS;

    private int $maxStates = Settings::DEFAULT_MAX_STATES;

    private bool $strict = false;

    public function maxStates(int $states): self
    {
        $this->maxStates = $states;

        return $this;
    }

    public function maxSteps(int $steps): self
    {
        $this->maxSteps = $steps;

        return $this;
    }

    public function strict(): self
    {
        $this->strict = true;

        return $this;
    }

    public function replaysIn(string $folder): self
    {
        Settings::$replayFolder = rtrim(str_starts_with($folder, DIRECTORY_SEPARATOR) ? $folder : dirname(self::caller()).DIRECTORY_SEPARATOR.$folder, DIRECTORY_SEPARATOR);

        return $this;
    }

    public function in(string ...$folders): self
    {
        $base = dirname(self::caller());
        $targets = [];

        foreach ($folders as $folder) {
            $path = str_starts_with($folder, DIRECTORY_SEPARATOR) ? $folder : $base.DIRECTORY_SEPARATOR.$folder;
            $real = realpath($path);

            if ($real !== false) {
                Settings::folder($real, $this->maxSteps, $this->maxStates);

                if ($this->strict) {
                    Settings::strictFolder($real);
                }

                $targets[] = $folder;
            }
        }

        pest()->group('states')->in(...$targets);

        return $this;
    }

    private static function caller(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (isset($frame['file']) && ! Location::isInternal($frame['file'])) {
                return $frame['file'];
            }
        }

        return getcwd().DIRECTORY_SEPARATOR.'Pest.php';
    }
}
