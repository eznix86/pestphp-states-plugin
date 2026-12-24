<?php

declare(strict_types=1);

namespace Eznix86\PestStates\Tests\Fixtures\Scenario\Notify;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class MailReceipt extends Notification
{
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Receipt')->line('Thank you.');
    }
}
