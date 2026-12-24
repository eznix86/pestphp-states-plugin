<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario\Notify;

use Illuminate\Notifications\Notification;

final class DatabaseReceipt extends Notification
{
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['message' => 'receipt'];
    }
}
