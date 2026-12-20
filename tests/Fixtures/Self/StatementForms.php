<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Self;

use Eznix86\PestStates\Database\Lock;
use Eznix86\PestStates\Database\Statement;

final class StatementForms
{
    private const array EXCLUSIVE = [
        '' => null,
        ' for update' => true,
        ' for no key update' => true,
        ' for update skip locked' => true,
        ' /*for update*/' => true,
        ' for share' => false,
        ' for key share' => false,
        ' lock in share mode' => false,
        ' /*for share*/' => false,
    ];

    private bool $misread = false;

    public function parse(string $form, string $quote, string $table, string $suffix): void
    {
        $name = implode('.', array_map(fn (string $part): string => $quote.$part.$quote, explode('.', $table)));
        $id = $quote.'id'.$quote;
        $statement = Statement::parse(match ($form) {
            'select' => 'select * from '.$name.' where '.$id.' = ?'.$suffix,
            'update' => 'update '.$name.' set '.$quote.'stock'.$quote.' = ? where '.$id.' = ?',
            'delete' => 'delete from '.$name.' where '.$id.' = ?',
        }, $form === 'update' ? [0, 7] : [7]);

        $expected = $form === 'select' ? self::EXCLUSIVE[$suffix] : true;
        $lock = $statement->lock();

        $this->misread = $this->misread
            || $statement->table !== $table
            || $lock?->exclusive !== $expected
            || ($lock instanceof Lock && ($lock->table !== $table || $lock->rows !== '["7"]'));
    }

    public function misread(): bool
    {
        return $this->misread;
    }
}
