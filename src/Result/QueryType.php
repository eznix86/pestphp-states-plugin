<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Result;

enum QueryType: string
{
    case Select = 'select';
    case Insert = 'insert';
    case Update = 'update';
    case Delete = 'delete';
    case Begin = 'begin';
    case Commit = 'commit';
    case Rollback = 'rollback';
    case Crash = 'crash';
    case Blocked = 'blocked';
    case Other = 'other';

    public static function of(string $sql): self
    {
        $word = strtok(ltrim($sql), " \t\n(");

        return match (strtolower($word === false ? '' : $word)) {
            'select' => self::Select,
            'insert', 'replace' => self::Insert,
            'update' => self::Update,
            'delete' => self::Delete,
            default => self::Other,
        };
    }

    public function mutates(): bool
    {
        return ! in_array($this, [self::Select, self::Begin, self::Commit, self::Rollback, self::Crash, self::Blocked], true);
    }

    public function writes(): bool
    {
        return in_array($this, [self::Insert, self::Update, self::Delete], true);
    }
}
