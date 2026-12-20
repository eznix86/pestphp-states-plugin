<?php

declare(strict_types=1);
use Eznix86\PestStates\StatesServiceProvider;

const GENERATED = 'tests/States/CheckoutTest.php';

afterEach(function () {
    @unlink(base_path(GENERATED));
});

it('writes tests/States/CheckoutTest.php from the stub', function () {
    $this->artisan('make:state-test', ['name' => 'CheckoutTest'])->assertExitCode(0);

    expect(file_get_contents(base_path(GENERATED)))
        ->toContain('use App\Checkout;')
        ->toContain('expect(Checkout::class)')
        ->not->toContain('factory()');
});

it('uses the class given with --subject', function () {
    $this->artisan('make:state-test', ['name' => 'CheckoutTest', '--subject' => 'App\Services\Checkout'])->assertExitCode(0);

    expect(file_get_contents(base_path(GENERATED)))
        ->toContain('use App\Services\Checkout;')
        ->toContain('expect(Checkout::class)')
        ->toContain('fn (Checkout $subject)');
});

it('writes a rule that fails until it is filled in', function () {
    $this->artisan('make:state-test', ['name' => 'CheckoutTest'])->assertExitCode(0);

    expect(file_get_contents(base_path(GENERATED)))
        ->toContain("throw new LogicException('Write the rule that must never be true.')")
        ->not->toContain('=> false');
});

it('adds Test to the name', function () {
    $this->artisan('make:state-test', ['name' => 'checkout'])->assertExitCode(0);

    expect(base_path(GENERATED))->toBeFile();
});

it('does not overwrite a file unless asked to', function () {
    file_put_contents(base_path(GENERATED), 'mine');
    $this->artisan('make:state-test', ['name' => 'CheckoutTest'])->assertExitCode(1);

    expect(file_get_contents(base_path(GENERATED)))->toBe('mine');

    $this->artisan('make:state-test', ['name' => 'CheckoutTest', '--force' => true])->assertExitCode(0);

    expect(file_get_contents(base_path(GENERATED)))->toContain('expect(Checkout::class)');
});

it('is discovered by Laravel through composer.json', function () {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($composer['extra']['laravel']['providers'])->toBe([StatesServiceProvider::class])
        ->and(class_exists($composer['extra']['laravel']['providers'][0]))->toBeTrue();
});
