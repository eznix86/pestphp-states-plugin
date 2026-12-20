<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Laravel;

final class NoteWriter
{
    /**
     * @param  array{id: int}  $data
     */
    public function mark(mixed $job, array $data): void
    {
        Order::query()->whereKey($data['id'])->update(['note' => 'string job ran']);
    }
}
