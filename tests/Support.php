<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests;

use Eznix86\PestStates\Laravel;
use Eznix86\PestStates\Settings;

final class Support
{
    public const string BROKEN_RULE = 'tests/Fixtures/Suites/BrokenRule.php';

    public const string PASSING_RULES = 'tests/Fixtures/Suites/PassingRules.php';

    public const string NO_RULES = 'tests/Fixtures/Suites/NoRules.php';

    public const string OPEN_CHAIN_THEN_FAILS = 'tests/Fixtures/Suites/OpenChainThenFails.php';

    public const string FINISHED_CHAIN_THEN_FAILS = 'tests/Fixtures/Suites/FinishedChainThenFails.php';

    public const string FINISHED_CHAIN_HELD = 'tests/Fixtures/Suites/FinishedChainHeld.php';

    public const string DEAD_VALUE = 'tests/Fixtures/Suites/DeadValue.php';

    private const array WORKER_VARIABLES = ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'];

    public static function isolate(): void
    {
        Settings::reset();
        Settings::$writeReplays = false;
        Settings::folders()->replay = self::freshReplayFolder();
    }

    private static function freshReplayFolder(): string
    {
        self::removeReplayFolder();

        return self::replayBase().DIRECTORY_SEPARATOR.'r'.getmypid().'x'.bin2hex(random_bytes(6));
    }

    public static function removeReplayFolder(): void
    {
        $folder = Settings::folders()->replay;

        if ($folder === null || ! str_starts_with($folder, self::replayBase().DIRECTORY_SEPARATOR)) {
            return;
        }

        is_dir($folder) && self::delete($folder);
        Settings::folders()->replay = null;
    }

    private static function delete(string $path): void
    {
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            is_dir($path.'/'.$entry) ? self::delete($path.'/'.$entry) : unlink($path.'/'.$entry);
        }

        rmdir($path);
    }

    private static function replayBase(): string
    {
        return dirname(__DIR__).'/.replays';
    }

    public static function replayFolder(): string
    {
        $folder = Settings::folders()->replayFolder() ?? '';

        if ($folder === '') {
            return '';
        }

        return is_dir($folder) || mkdir($folder, 0777, true) ? (string) realpath($folder) : $folder;
    }

    /**
     * @param  list<string>  $arguments
     * @return array{int, string}
     */
    public static function pest(array $arguments, bool $replays = false, ?string $temp = null): array
    {
        $root = dirname(__DIR__);
        $replayFolder = self::replayFolder();
        $process = proc_open(
            [PHP_BINARY, $root.'/vendor/bin/pest', '--colors=never', ...($replays ? [] : ['--no-replays']), ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            [...array_diff_key(getenv(), array_flip(self::WORKER_VARIABLES)), 'PEST_STATES_NESTED' => '1', 'PEST_STATES_LARAVEL_REPLAYS' => Laravel::active() ? '1' : '0', ...($temp === null ? [] : ['TMPDIR' => $temp]), ...($replayFolder === '' ? [] : ['PEST_STATES_REPLAYS' => $replayFolder])],
        );

        $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
