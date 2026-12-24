<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests;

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

    public const string DOCS_OUTPUT = 'tests/Fixtures/Suites/DocsOutput.php';

    private const array WORKER_VARIABLES = ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'];

    public static function isolate(): void
    {
        Settings::reset();
    }

    /**
     * @param  list<string>  $arguments
     * @return array{int, string}
     */
    public static function pest(array $arguments, ?string $temp = null): array
    {
        $root = dirname(__DIR__);
        $process = proc_open(
            [PHP_BINARY, $root.'/vendor/bin/pest', '--colors=never', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            [...array_diff_key(getenv(), array_flip(self::WORKER_VARIABLES)), 'PEST_STATES_NESTED' => '1', ...($temp === null ? [] : ['TMPDIR' => $temp])],
        );

        $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
