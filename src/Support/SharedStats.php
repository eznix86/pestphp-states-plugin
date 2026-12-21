<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Support;

final class SharedStats
{
    public static function shared(): bool
    {
        return in_array($_SERVER['PARATEST'] ?? null, [1, '1'], true);
    }

    public static function write(Entry $entry): void
    {
        $directory = self::directory();

        if (! is_dir($directory) && ! mkdir($directory, 0777, true) && ! is_dir($directory)) {
            return;
        }

        file_put_contents($directory.DIRECTORY_SEPARATOR.getmypid().'.jsonl', json_encode($entry->toArray(), JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * @return list<Entry>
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
                $entry = Entry::fromArray(json_decode($line, true));

                if ($entry instanceof Entry) {
                    $entries[] = $entry;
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
