<?php

declare(strict_types=1);

use Eznix86\PestStates\State;
use Eznix86\PestStates\Tests\Fixtures\Scenario\Notify\NotifyScenario;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Notifications\DatabaseNotification;

function mailingScenario(): mixed
{
    return expect(NotifyScenario::class)
        ->fake(MailChannel::class, fn ($fake) => $fake->shouldReceive('send')->mayReturn(null));
}

it('runs a queued notification as a job step that writes its row later', function () {
    $message = explorationFailure(fn () => expect(NotifyScenario::class)
        ->withQueue()
        ->canReceive('sendQueued')->once()
        ->watching(DatabaseNotification::class)
        ->toNever(fn (State $state) => $state->rows(DatabaseNotification::class)->count() > 0));

    expect($message)
        ->toContain('toNever broken, after 2 steps')
        ->toContain('1  sendQueued()                   queue: [SendQueuedNotifications]')
        ->toContain('2  job SendQueuedNotifications    queue: [], notifications: 1');
});

it('writes no row for a queued notification while its job waits, and one row when the job has run', function () {
    expect(NotifyScenario::class)
        ->withQueue()
        ->canReceive('sendQueued')->once()
        ->watching(DatabaseNotification::class)
        ->toNever(fn (State $state) => $state->queue() !== [] && $state->rows(DatabaseNotification::class)->isNotEmpty())
        ->toEndUp(fn (State $state) => $state->queue() === [] && $state->rows(DatabaseNotification::class)->count() === 1);
});

it('writes a row to the notifications table for a database notification sent at once', function () {
    $message = explorationFailure(fn () => expect(NotifyScenario::class)
        ->canReceive('sendNow')->twice()
        ->watching(DatabaseNotification::class)
        ->toNever(fn (State $state) => $state->rows(DatabaseNotification::class)->count() > 1));

    expect($message)
        ->toContain('toNever broken, after 2 steps')
        ->toContain('1  sendNow()    notifications: 1')
        ->toContain('2  sendNow()    notifications: 2  ✗');
});

it('reads the data of a database notification in a rule', function () {
    expect(NotifyScenario::class)
        ->canReceive('sendNow')->once()
        ->watching(DatabaseNotification::class)
        ->toEndUp(fn (State $state) => $state->rows(DatabaseNotification::class)->pluck('data')->all() === [['message' => 'receipt']]);
});

it('counts the mails a notification sent at once with the faked mail channel', function () {
    $message = explorationFailure(fn () => mailingScenario()
        ->canReceive('sendMail')->twice()
        ->toNever(fn (State $state) => $state->calls(MailChannel::class, 'send') > 1));

    expect($message)
        ->toContain('toNever broken, after 2 steps')
        ->toContain('1  sendMail()  MailChannel::send → null')
        ->toContain('2  sendMail()  MailChannel::send → null    ✗')
        ->toContain('tests/Fixtures/Scenario/Notify/NotifyScenario.php:28');
});

it('passes a rule that allows one mail per notification', function () {
    mailingScenario()
        ->canReceive('sendMail')->once()
        ->toNever(fn (State $state) => $state->calls(MailChannel::class, 'send') > 1);
});

it('cannot count the mails of a notification when the mail channel is not faked', function () {
    expect(fn () => expect(NotifyScenario::class)
        ->canReceive('sendMail')->once()
        ->toNever(fn (State $state) => $state->calls(MailChannel::class, 'send') > 1))
        ->toThrow(LogicException::class, 'is not faked');
});
