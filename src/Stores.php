<?php

declare(strict_types=1);

namespace Eznix86\PestStates;

use Eznix86\PestStates\Spec\Spec;
use Eznix86\PestStates\Store\DatabaseStore;
use Eznix86\PestStates\Store\ObjectStore;
use Eznix86\PestStates\Store\Store;
use Illuminate\Database\Eloquent\Factories\Factory;
use InvalidArgumentException;
use LogicException;

final class Stores
{
    public static function for(Spec $spec): Store
    {
        if (is_object($spec->subject) && $spec->helpers !== []) {
            throw new InvalidArgumentException('shouldReceive() on the subject needs a class, not an instance.');
        }

        if ($spec->queue && ! Laravel::active()) {
            throw new LogicException('withQueue() needs a booted Laravel app. Run the test with the Testbench or Laravel TestCase.');
        }

        if (Laravel::active() && $spec->alike !== []) {
            throw new LogicException('alike() does not work with a Laravel app yet. Run the test without the Testbench or Laravel TestCase.');
        }

        if (Laravel::active()) {
            return new DatabaseStore;
        }

        $needsLaravel = $spec->watching !== [] || $spec->mayCrash || $spec->connection !== null || $spec->subject instanceof Factory;

        foreach ($spec->calls as $call) {
            $needsLaravel = $needsLaravel || $call->concurrent > 1;
        }

        if ($needsLaravel) {
            throw new LogicException('watching(), mayCrash(), onConnection(), concurrently() and Eloquent factories need a booted Laravel app. Run the test with the Testbench or Laravel TestCase.');
        }

        return new ObjectStore;
    }
}
