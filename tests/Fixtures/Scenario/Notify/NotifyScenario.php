<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario\Notify;

use Eznix86\PestStates\Scenario;

final class NotifyScenario implements Scenario
{
    public function start(): void
    {
        Customer::query()->create(['id' => 1, 'email' => 'ada@example.com']);
    }

    public function sendQueued(): void
    {
        Customer::query()->findOrFail(1)->notify(new QueuedReceipt);
    }

    public function sendNow(): void
    {
        Customer::query()->findOrFail(1)->notify(new DatabaseReceipt);
    }

    public function sendMail(): void
    {
        Customer::query()->findOrFail(1)->notify(new MailReceipt);
    }
}
