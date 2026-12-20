<?php

declare(strict_types=1);

use Eznix86\PestStates\Tests\Fixtures\CappedWallet;
use Eznix86\PestStates\Tests\Fixtures\NotAllowed;

it('never fills a wallet', function () {
    expect(CappedWallet::class)
        ->canReceive('deposit')->with([5, 20])
        ->mayThrow(NotAllowed::class)
        ->toNever(fn (CappedWallet $w) => $w->balance() > 10);
});
