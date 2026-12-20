<?php

declare(strict_types=1);

use Eznix86\PestStates\Plugin;
use Eznix86\PestStates\Settings;
use Eznix86\PestStates\StateSpaceTooLarge;
use Eznix86\PestStates\Stats;
use Eznix86\PestStates\Tests\Fixtures\Counter;
use Eznix86\PestStates\Tests\Fixtures\Wallet;
use Eznix86\PestStates\Tests\Support;
use Symfony\Component\Console\Output\BufferedOutput;

const BROKEN_SUITE = 'tests/Fixtures/Suites/BrokenRule.php';

function randomWalletBug(int $seed, int $walks = 200): string
{
    Settings::$random = true;
    Settings::$seed = $seed;
    Settings::$walks = $walks;
    Settings::$stepsOverride = 8;

    return explorationFailure(fn () => expect(Wallet::class)
        ->canReceive('deposit')->with([1, 2, 3])
        ->canReceive('withdraw')->with([1, 2, 3, 5])
        ->toNever(fn (Wallet $w) => $w->balance() < 0));
}

it('takes the same path with the same seed', function () {
    expect(randomWalletBug(11))->not->toBe('')->toBe(randomWalletBug(11));
});

it('can take another path with another seed', function () {
    $paths = array_unique(array_map(randomWalletBug(...), range(1, 12)));

    expect(count($paths))->toBeGreaterThan(1);
});

it('finds the known bug and prints the seed to repeat the run', function () {
    $message = randomWalletBug(11);

    expect($message)
        ->toContain('toNever broken')
        ->toContain('balance: -')
        ->toContain('Random run: repeat it with --random --seed=11');
});

it('draws a seed when none is given and prints it', function () {
    Settings::$random = true;
    Settings::$stepsOverride = 8;
    $message = explorationFailure(fn () => expect(Wallet::class)
        ->canReceive('withdraw')->with([1, 2])
        ->toNever(fn (Wallet $w) => $w->balance() < 0));

    expect($message)->toMatch('/--random --seed=\d+/')->and(Settings::$seed)->toBeInt();
});

it('stops at the first walk that breaks the rule', function () {
    Settings::$random = true;
    Settings::$seed = 3;
    Settings::$walks = 300;
    Settings::$stepsOverride = 2;
    $message = explorationFailure(fn () => expect(Counter::class)->canReceive('increment')->toNever(fn (Counter $c) => $c->count() >= 2));

    expect($message)->toContain('after 2 steps')->toContain('--seed=3');
});

it('counts the walks it made and shows the seed on the line of a passing test', function () {
    Settings::$random = true;
    Settings::$seed = 5;
    Settings::$walks = 40;
    Settings::$stepsOverride = 6;

    expect(Wallet::class)->canReceive('deposit')->with([1])->toNever(fn (Wallet $w) => $w->balance() < 0);

    $entry = Stats::all()[array_key_last(Stats::all())];

    expect($entry['states'])->toBe(40)->and($entry['seed'])->toBe(5)->and($entry['complete'])->toBeFalse();
});

it('walks a model the full search refuses', function () {
    $wide = fn () => expect(Wallet::class)
        ->canReceive('deposit')->with([1, 2, 3, 4, 5, 6, 7, 8, 9])
        ->canReceive('withdraw')->with([1, 2, 3, 4, 5, 6, 7, 8, 9])
        ->maxSteps(12)->maxStates(5)
        ->toNever(fn (Wallet $w) => $w->balance() > 1000);

    expect($wide)->toThrow(StateSpaceTooLarge::class);

    Settings::$random = true;
    Settings::$seed = 1;
    Settings::$walks = 100;
    $wide();

    expect(Stats::all()[array_key_last(Stats::all())]['states'])->toBe(100);
});

it('reads --random, --seed and --walks before PHPUnit sees them', function () {
    $plugin = new Plugin(new BufferedOutput);

    expect($plugin->handleArguments(['pest', '--random', '--seed=42', '--walks', '7', 'tests']))->toBe(['pest', 'tests'])
        ->and(Settings::$random)->toBeTrue()
        ->and(Settings::$seed)->toBe(42)
        ->and(Settings::$walks)->toBe(7);
});

it('repeats a failing run from the command line with the seed it printed', function () {
    [$first, $output] = Support::pest([BROKEN_SUITE, '--random', '--seed=9', '--walks=30']);
    [$second, $again] = Support::pest([BROKEN_SUITE, '--random', '--seed=9', '--walks=30']);

    expect($first)->toBeGreaterThan(0)
        ->and($second)->toBe($first)
        ->and($output)->toContain('--random --seed=9')
        ->and(preg_replace('/\d+\.\d+s|\d+ms/', '', $again))->toBe(preg_replace('/\d+\.\d+s|\d+ms/', '', $output));
});
