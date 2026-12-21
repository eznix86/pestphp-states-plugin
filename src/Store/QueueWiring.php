<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Store;

use Eznix86\PestStates\Queue\CapturedQueue;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;

final class QueueWiring
{
    private ?CapturedQueue $queue = null;

    private ?Connection $connection = null;

    private bool $listening = false;

    public function queue(): ?CapturedQueue
    {
        return $this->queue;
    }

    public function bind(Application $app, Connection $connection): void
    {
        $this->connection = $connection;
        $this->queue = new CapturedQueue(fn (): int => $connection->transactionLevel(), $connection->transactionLevel());
        $app->instance('queue', $this->queue);
        $this->listen($app->make(Dispatcher::class));
        Facade::clearResolvedInstance('queue');
    }

    public function release(): void
    {
        if ($this->queue instanceof CapturedQueue) {
            $this->queue = null;
            Facade::clearResolvedInstance('queue');
        }
    }

    private function listen(Dispatcher $events): void
    {
        if ($this->listening) {
            return;
        }

        $this->listening = true;
        $events->listen(TransactionCommitted::class, function (TransactionCommitted $event): void {
            if ($event->connection === $this->connection) {
                $this->queue?->committed($event->connection->transactionLevel());
            }
        });
        $events->listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
            if ($event->connection === $this->connection) {
                $this->queue?->rolledBack($event->connection->transactionLevel());
            }
        });
    }
}
