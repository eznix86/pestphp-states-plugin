<?php

declare(strict_types=1);

use Eznix86\PestStates\Support\Entry;
use Eznix86\PestStates\Support\SharedStats;

function alone(Closure $test): void
{
    $worker = $_SERVER['PARATEST'] ?? null;
    unset($_SERVER['PARATEST']);

    try {
        $test();
    } finally {
        if ($worker !== null) {
            $_SERVER['PARATEST'] = $worker;
        }
    }
}

it('hands over the entries that were written, in order, and leaves nothing behind', function () {
    alone(function () {
        $first = new Entry('it one', 1, 2, 0.5, true);
        $second = new Entry('it two', 3, 4, 1.5, false, 9, ['a note']);

        SharedStats::write($first);
        SharedStats::write($second);

        expect(SharedStats::collect())->toEqual([$first, $second])
            ->and(SharedStats::collect())->toBe([]);
    });
});

it('skips a line that is not an entry', function () {
    alone(function () {
        $entry = new Entry('it one', 1, 2, 0.5, true);

        SharedStats::write($entry);
        file_put_contents(sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-states-'.getmypid().DIRECTORY_SEPARATOR.getmypid().'.jsonl', "not json\n{\"name\":1}\n", FILE_APPEND);

        expect(SharedStats::collect())->toEqual([$entry]);
    });
});

it('is shared only inside a parallel worker', function () {
    alone(function () {
        $alone = SharedStats::shared();
        $_SERVER['PARATEST'] = '1';
        $worker = SharedStats::shared();
        unset($_SERVER['PARATEST']);

        expect([$alone, $worker])->toBe([false, true]);
    });
});
