<?php

declare(strict_types=1);

use Eznix86\PestStates\Store\Statics;
use Eznix86\PestStates\Tests\Fixtures\Entrance;
use Eznix86\PestStates\Tests\Fixtures\Holder;
use Eznix86\PestStates\Tests\Fixtures\Pocket;
use Illuminate\Support\Str;

it('puts the statics of your code back to what they were when it saved them', function () {
    Entrance::$entered = 3;
    Entrance::$log = [1, 2];
    $saved = Statics::save();

    Entrance::$entered = 9;
    Entrance::$log[] = 3;
    $saved->restore();

    expect([Entrance::$entered, Entrance::$log])->toBe([3, [1, 2]]);

    Entrance::$entered = 0;
    Entrance::$log = [];
});

it('can put the same statics back again after another change', function () {
    $saved = Statics::save();

    Entrance::$log[] = 1;
    $saved->restore();
    Entrance::$log[] = 2;
    $saved->restore();

    expect(Entrance::$log)->toBe([]);
});

it('says which classes are the code of your project', function (string|object $subject, bool $owned) {
    expect(Statics::owned($subject))->toBe($owned);
})->with([
    'a class of your project' => [Entrance::class, true],
    'a class of a vendor package' => [Str::class, false],
    'a class of this plugin' => [Statics::class, false],
    'a class of PHP itself' => [ArrayObject::class, false],
    'a mock' => [fn () => Mockery::mock(Countable::class), false],
]);

it('finds the statics of a class declared after the first look', function () {
    Statics::values();
    $file = sys_get_temp_dir().'/states-late-'.bin2hex(random_bytes(4)).'.php';
    $class = 'LateStatic'.bin2hex(random_bytes(4));
    eval('class Evaled'.$class.' { public static int $n = 0; }');
    file_put_contents($file, '<?php class '.$class.' { public static int $n = 5; }');
    require $file;
    unlink($file);
    $class::$n = 6;

    expect(Statics::values())->toHaveKey($class)->not->toHaveKey('Evaled'.$class);
});

it('puts back the nested objects of a static that cannot be serialized', function () {
    Pocket::$held = new Holder;
    $saved = Statics::save();

    Pocket::$held->bump();
    $saved->restore();
    $count = Pocket::$held->counter->count();
    Pocket::$held = null;

    expect($count)->toBe(0);
});
