<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Support;

final class SharedStats
{
    public static function shared(): bool
    {
        return in_array($_SERVER['PARATEST'] ?? null, [1, '1'], true);
    }

    /**
     * @param  array{name: string, states: int, steps: int, seconds: float, complete: bool, paths: int, seed: int|null, notes: list<string>}  $entry
     */
    public static function write(array $entry): void
    {
        $directory = self::directory();

        if (! is_dir($directory) && ! mkdir($directory, 0777, true) && ! is_dir($directory)) {
            return;
        }

        file_put_contents($directory.DIRECTORY_SEPARATOR.getmypid().'.jsonl', json_encode($entry, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * @return list<array{name: string, states: int, steps: int, seconds: float, complete: bool, paths: int, seed: int|null, notes: list<string>}>
     */
    public static function collect(): array
    {
        $entries = [];
        $files = glob(self::directory().DIRECTORY_SEPARATOR.'*.jsonl');
        $files = $files === false ? [] : $files;
        sort($files);

        foreach ($files as $file) {
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

            foreach ($lines === false ? [] : $lines as $line) {
                $entry = json_decode($line, true);

                if (is_array($entry) && is_string($entry['name'] ?? null) && is_int($entry['states'] ?? null) && is_int($entry['steps'] ?? null) && is_float($entry['seconds'] ?? null) && is_bool($entry['complete'] ?? null) && is_int($entry['paths'] ?? null) && (is_int($entry['seed'] ?? null) || ($entry['seed'] ?? null) === null) && is_array($entry['notes'] ?? null)) {
                    $entries[] = ['name' => $entry['name'], 'states' => $entry['states'], 'steps' => $entry['steps'], 'seconds' => $entry['seconds'], 'complete' => $entry['complete'], 'paths' => $entry['paths'], 'seed' => $entry['seed'] ?? null, 'notes' => array_values(array_filter($entry['notes'], is_string(...)))];
                }
            }

            unlink($file);
        }

        if (is_dir(self::directory())) {
            rmdir(self::directory());
        }

        return $entries;
    }

    private static function directory(): string
    {
        return sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-states-'.(self::shared() ? posix_getppid() : getmypid());
    }
}
