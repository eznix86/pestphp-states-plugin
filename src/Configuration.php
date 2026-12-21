<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use LogicException;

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
        Settings::folders()->replay = rtrim($this->absolute($folder), DIRECTORY_SEPARATOR);

        return $this;
    }

    public function in(string ...$folders): self
    {
        $real = array_map($this->existing(...), $folders);

        foreach ($real as $path) {
            Settings::folders()->add($path, $this->maxSteps, $this->maxStates);

            if ($this->strict) {
                Settings::folders()->markStrict($path);
            }
        }

        pest()->group('states')->in(...$folders);

        return $this;
    }

    private function existing(string $folder): string
    {
        $real = realpath($this->absolute($folder));

        return $real === false ? throw new LogicException(sprintf('The folder [%s] does not exist. states()->in() takes folders relative to the file that calls it.', $folder)) : $real;
    }

    private function absolute(string $folder): string
    {
        if (str_starts_with($folder, DIRECTORY_SEPARATOR)) {
            return $folder;
        }

        $file = Location::callerFrame()['file'];

        return ($file === '' ? (string) getcwd() : dirname($file)).DIRECTORY_SEPARATOR.$folder;
    }
}
