<?php

use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spokospace\OpsNotify\ChannelManager;
use Spokospace\OpsNotify\Enums\DeliveryStatus;
use Spokospace\OpsNotify\Exceptions\ChannelException;
use Spokospace\OpsNotify\Exceptions\MessageSkipped;
use Spokospace\OpsNotify\Facades\OpsNotify;
use Spokospace\OpsNotify\Filament\Pages\OpsNotifyPage;
use Spokospace\OpsNotify\Jobs\SendBurstDigest;
use Spokospace\OpsNotify\Jobs\SendOpsMessage;
use Spokospace\OpsNotify\Models\OpsNotifyLog;
use Spokospace\OpsNotify\OpsMessage;
use Spokospace\OpsNotify\OpsNotifier;
use Spokospace\OpsNotify\Settings\SettingsStore;
use Spokospace\OpsNotify\Support\Destination;
use Spokospace\OpsNotify\Support\SeenEvents;
use Spokospace\OpsNotify\Tests\Fixtures\RecordingChannel;

/** Defines `push`, a second channel with a non-Telegram driver, next to the default `telegram`. */
function secondChannel(array $config = [], string $name = 'push'): void
{
    app(ChannelManager::class)->extend('recording', fn ($app, array $config): RecordingChannel => new RecordingChannel($config));
    config(["ops-notify.channels.{$name}" => ['driver' => 'recording'] + $config]);
}

function routeTo(array $rule, string $pattern = 'inquiry.*'): void
{
    config(['ops-notify.events' => [$pattern => $rule]]);
}

/** @return list<string> "channel" or "channel#topic" of each destination. */
function destinations(OpsMessage $message): array
{
    return array_map(
        fn (Destination $destination): string => $destination->channel.($destination->topic === null ? '' : '#'.$destination->topic),
        OpsNotify::destinationsFor($message),
    );
}

function telegramSends(int $messageId = 77): void
{
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => $messageId]])]);
}

function telegramFails(): void
{
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Gateway'], 502)]);
}

beforeEach(function () {
    RecordingChannel::$sent = [];
    secondChannel();
});

describe('routing precedence', function () {
    it('resolves the channels of a rule', function (array $rule, ?string $messageChannel, array $expected) {
        routeTo($rule);

        expect(destinations(OpsMessage::make('inquiry.created')->channel($messageChannel)))->toBe($expected);
    })->with([
        'no rule channel: the default channel' => [[], null, ['telegram']],
        'legacy channel string' => [['channel' => 'push'], null, ['push']],
        'channels list' => [['channels' => ['telegram', 'push']], null, ['telegram', 'push']],
        'channels list in its own order' => [['channels' => ['push', 'telegram']], null, ['push', 'telegram']],
        'channels wins over channel' => [['channel' => 'telegram', 'channels' => ['push']], null, ['push']],
        'empty channels falls back to channel' => [['channel' => 'push', 'channels' => []], null, ['push']],
        'empty channels falls back to the default' => [['channels' => []], null, ['telegram']],
        'repeated names are sent once' => [['channels' => ['push', 'telegram', 'push']], null, ['push', 'telegram']],
        'blank names are ignored' => [['channels' => ['', null, 'push']], null, ['push']],
        'whitespace-only names are ignored' => [['channels' => ['  ', "\t", 'push']], null, ['push']],
        'padded names are trimmed' => [['channels' => [' push ', "telegram\n"]], null, ['push', 'telegram']],
        'a padded repeat is still sent once' => [['channels' => ['push', ' push ']], null, ['push']],
        'non-string entries are ignored' => [['channels' => [1, true, ['push'], 1.5, 'push']], null, ['push']],
        'only unusable entries fall back to channel' => [['channel' => 'push', 'channels' => [' ', null, 7]], null, ['push']],
        'only unusable entries fall back to the default' => [['channels' => [' ', null, 7]], null, ['telegram']],
        'a single name instead of a list' => [['channels' => ' push '], null, ['push']],
        'the message channel overrides the list' => [['channels' => ['telegram', 'push']], 'push', ['push']],
        'the message channel overrides the legacy channel' => [['channel' => 'push'], 'telegram', ['telegram']],
        'a disabled rule sends nowhere' => [['enabled' => false, 'channels' => ['telegram', 'push']], null, []],
    ]);

    it('keeps the default channel when it is not telegram', function () {
        config(['ops-notify.default_channel' => 'push']);

        expect(destinations(OpsMessage::make('build.done')))->toBe(['push']);
    });

    it('returns the first destination from destinationFor', function () {
        routeTo(['channels' => ['push', 'telegram']]);

        expect(OpsNotify::destinationFor(OpsMessage::make('inquiry.created')))->toEqual(new Destination('push'));
    });

    it('sends nowhere when notifications are off', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        config(['ops-notify.enabled' => false]);

        expect(OpsNotify::destinationsFor(OpsMessage::make('inquiry.created')))->toBe([])
            ->and(OpsNotify::destinationFor(OpsMessage::make('inquiry.created')))->toBeNull();
    });
});

describe('backward compatibility', function () {
    it('delivers once, as before, without a channels list', function (array $events) {
        config(['ops-notify.events' => $events, 'queue.default' => 'database']);
        Queue::fake();

        $log = OpsMessage::make('inquiry.created')->title('Hi')->send();

        Queue::assertPushed(SendOpsMessage::class, 1);
        Queue::assertPushed(SendOpsMessage::class, fn (SendOpsMessage $job): bool => $job->destination == new Destination('telegram', '3') && $job->log->is($log));
        expect(OpsNotifyLog::query()->sole())
            ->id->toBe($log->id)
            ->channel->toBe('telegram')
            ->topic->toBe('3')
            ->status->toBe(DeliveryStatus::Queued);
    })->with([
        'topic only' => [['inquiry.*' => ['topic' => '3']]],
        'legacy channel' => [['inquiry.*' => ['channel' => 'telegram', 'topic' => '3']]],
        'empty channels' => [['inquiry.*' => ['channels' => [], 'topic' => '3']]],
    ]);

    it('still hands the topic to a non-telegram channel named the old way', function () {
        routeTo(['channel' => 'push', 'topic' => '3']);

        expect(destinations(OpsMessage::make('inquiry.created')))->toBe(['push#3'])
            ->and(destinations(OpsMessage::make('other')->channel('push')->topic(4)))->toBe(['push#4']);
    });

    it('still logs a failed row for an undefined channel named the old way', function () {
        routeTo(['channel' => 'slack']);

        expect(OpsMessage::make('inquiry.created')->send()->fresh())->channel->toBe('slack')->status->toBe(DeliveryStatus::Failed);
    });
});

describe('fan-out', function () {
    it('queues one job and one log row per channel', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        config(['queue.default' => 'database']);
        Queue::fake();

        $logs = OpsNotify::sendAll(OpsMessage::make('inquiry.created')->title('Hi'));

        expect($logs)->toHaveCount(2)
            ->and(OpsNotifyLog::query()->orderBy('id')->pluck('channel')->all())->toBe(['telegram', 'push'])
            ->and(OpsNotifyLog::query()->where('status', DeliveryStatus::Queued)->count())->toBe(2)
            ->and(OpsNotifyLog::query()->pluck('payload')->unique()->count())->toBe(1);

        Queue::assertPushed(SendOpsMessage::class, 2);

        foreach ($logs as $log) {
            Queue::assertPushed(SendOpsMessage::class, fn (SendOpsMessage $job): bool => $job->log->is($log) && $job->destination->channel === $log->channel);
        }
    });

    it('returns the first delivery from send', function () {
        routeTo(['channels' => ['push', 'telegram']]);
        telegramSends();

        $log = OpsMessage::make('inquiry.created')->send();

        expect($log->channel)->toBe('push')
            ->and($log->fresh()->status)->toBe(DeliveryStatus::Sent)
            ->and(OpsNotifyLog::query()->where('status', DeliveryStatus::Sent)->count())->toBe(2);
    });

    it('delivers to every channel with sendNow and returns the first row', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        telegramSends(41);

        $log = OpsMessage::make('inquiry.created')->sendNow();

        expect($log)->channel->toBe('telegram')->external_id->toBe('41')
            ->and(RecordingChannel::$sent)->toHaveCount(1)
            ->and(OpsNotifyLog::query()->where('status', DeliveryStatus::Sent)->count())->toBe(2);
    });

    it('decides dedupe once per message, not per channel', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        telegramSends();

        $first = OpsMessage::make('inquiry.created')->title('Same')->send();
        $second = OpsMessage::make('inquiry.created')->title('Same')->send();

        expect($first)->not->toBeNull()
            ->and($second)->toBeNull()
            ->and(OpsNotifyLog::query()->pluck('channel')->all())->toBe(['telegram', 'push']);
    });

    it('rate limits each channel on its own', function () {
        $keys = fn (string $channel): array => array_map(
            fn (Limit $limit): string => $limit->key,
            (array) SendOpsMessage::limits(new SendOpsMessage(OpsMessage::make('x'), new Destination($channel))),
        );

        expect($keys('telegram'))->not->toBeEmpty()
            ->and(array_intersect($keys('telegram'), $keys('push')))->toBe([]);
    });
});

describe('failure isolation', function () {
    it('never throws from send() or sendAll() when routing itself fails', function () {
        // Routing reads the stored settings first: a database that is down fails right there.
        $settings = Mockery::mock(SettingsStore::class);
        $settings->shouldReceive('apply')->andThrow(new RuntimeException('Database is down.'));
        $notifier = new OpsNotifier(app(ChannelManager::class), $settings);
        routeTo(['channels' => ['telegram', 'push']]);
        Log::spy();

        expect($notifier->send(OpsMessage::make('inquiry.created')))->toBeNull()
            ->and($notifier->sendAll(OpsMessage::make('inquiry.created')))->toBe([])
            ->and($notifier->sendTo(OpsMessage::make('inquiry.created'), new Destination('push')))->toBeNull()
            ->and(RecordingChannel::$sent)->toBe([])
            ->and(OpsNotifyLog::query()->count())->toBe(0);

        Log::shouldHaveReceived('warning')
            ->times(3)
            ->withArgs(fn (string $line): bool => str_contains($line, 'Could not send "inquiry.created": Database is down.'));
    });

    it('still delivers to the other channels on the sync queue', function (array $channels) {
        routeTo(['channels' => $channels]);
        telegramFails();

        $logs = OpsNotify::sendAll(OpsMessage::make('inquiry.created'));

        expect($logs)->toHaveCount(2)
            ->and(OpsNotifyLog::query()->where('channel', 'telegram')->sole()->status)->toBe(DeliveryStatus::Failed)
            ->and(OpsNotifyLog::query()->where('channel', 'push')->sole()->status)->toBe(DeliveryStatus::Sent)
            ->and(RecordingChannel::$sent)->toHaveCount(1);
    })->with([
        'failing channel first' => [['telegram', 'push']],
        'failing channel last' => [['push', 'telegram']],
    ]);

    it('still delivers to telegram when a custom driver throws on the sync queue', function () {
        secondChannel(['fail' => true]);
        routeTo(['channels' => ['push', 'telegram']]);
        telegramSends();

        OpsMessage::make('inquiry.created')->send();

        expect(OpsNotifyLog::query()->where('channel', 'push')->sole()->status)->toBe(DeliveryStatus::Failed)
            ->and(OpsNotifyLog::query()->where('channel', 'telegram')->sole()->status)->toBe(DeliveryStatus::Sent);
    });

    it('keeps the other channel queued and deliverable when one job fails on a worker', function () {
        secondChannel(['fail' => true]);
        routeTo(['channels' => ['push', 'telegram']]);
        config(['queue.default' => 'database']);
        Queue::fake();
        telegramSends();

        OpsMessage::make('inquiry.created')->send();

        $jobs = Queue::pushed(SendOpsMessage::class)->keyBy(fn (SendOpsMessage $job): string => $job->destination->channel);
        expect($jobs->keys()->all())->toBe(['push', 'telegram']);

        expect(fn () => $jobs['push']->handle(app(OpsNotifier::class)))->toThrow(ChannelException::class);
        $jobs['push']->failed(new ChannelException('Recording channel is down.'));

        expect(OpsNotifyLog::query()->where('channel', 'push')->sole()->status)->toBe(DeliveryStatus::Failed)
            ->and(OpsNotifyLog::query()->where('channel', 'telegram')->sole()->status)->toBe(DeliveryStatus::Queued);

        $jobs['telegram']->handle(app(OpsNotifier::class));

        expect(OpsNotifyLog::query()->where('channel', 'telegram')->sole()->status)->toBe(DeliveryStatus::Sent);
    });

    it('still queues the other channels when one cannot be queued', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        config(['queue.default' => 'database']);
        Queue::fake();
        // The first channel's log row cannot be written; the second one's can.
        $calls = 0;
        OpsNotifyLog::creating(function () use (&$calls): void {
            if (++$calls === 1) {
                throw new RuntimeException('Deadlock');
            }
        });

        $log = OpsMessage::make('inquiry.created')->send();

        OpsNotifyLog::flushEventListeners();

        expect($log->channel)->toBe('push')
            ->and(OpsNotifyLog::query()->sole()->channel)->toBe('push');
        Queue::assertPushed(SendOpsMessage::class, 1);
    });

    it('tries every channel with sendNow before throwing the first failure', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        telegramFails();

        expect(fn () => OpsMessage::make('inquiry.created')->sendNow())->toThrow(ChannelException::class, 'Bad Gateway');

        expect(OpsNotifyLog::query()->where('channel', 'telegram')->sole()->status)->toBe(DeliveryStatus::Failed)
            ->and(OpsNotifyLog::query()->where('channel', 'push')->sole()->status)->toBe(DeliveryStatus::Sent);
    });
});

describe('topics', function () {
    it('gives the rule topic to telegram channels only', function () {
        config(['ops-notify.channels.telegram_errors' => ['driver' => 'telegram', 'bot_token' => '9:X', 'chat_id' => '-2']]);
        routeTo(['channels' => ['telegram', 'push', 'telegram_errors'], 'topic' => '3']);

        expect(destinations(OpsMessage::make('inquiry.created')))->toBe(['telegram#3', 'push', 'telegram_errors#3']);
    });

    it('gives the message topic to telegram channels only', function () {
        routeTo(['channels' => ['push', 'telegram'], 'topic' => '3']);
        telegramSends();

        OpsMessage::make('inquiry.created')->topic(8)->send();

        Http::assertSent(fn (Request $request): bool => $request['message_thread_id'] === 8);
        expect(RecordingChannel::$sent)->toBe([['channel' => 'push', 'topic' => null, 'event' => 'inquiry.created']])
            ->and(OpsNotifyLog::query()->orderBy('id')->pluck('topic', 'channel')->all())->toBe(['push' => null, 'telegram' => '8']);
    });
});

describe('channels that cannot be used', function () {
    it('skips them with a warning and no log row', function (string $name, array $config, string $reason) {
        if ($config !== []) {
            config(["ops-notify.channels.{$name}" => $config]);
        }
        routeTo(['channels' => [$name, 'push']]);
        Log::spy();

        $logs = OpsNotify::sendAll(OpsMessage::make('inquiry.created'));

        expect($logs)->toHaveCount(1)
            ->and(OpsNotifyLog::query()->sole())->channel->toBe('push')->status->toBe(DeliveryStatus::Sent);

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $line): bool => str_contains($line, "Skipped channel \"{$name}\" for \"inquiry.created\"") && str_contains($line, $reason));
    })->with([
        'not defined' => ['slack', [], 'not defined'],
        'unknown driver' => ['pager', ['driver' => 'pager'], 'not supported'],
        'not configured' => ['quiet', ['driver' => 'recording', 'configured' => false], 'not configured'],
        'telegram without a token' => ['telegram_errors', ['driver' => 'telegram', 'chat_id' => '-2'], 'not configured'],
    ]);

    it('does not warn when only asked where a message would go', function () {
        routeTo(['channels' => ['slack', 'push']]);
        Log::spy();

        expect(destinations(OpsMessage::make('inquiry.created')))->toBe(['push']);

        Log::shouldNotHaveReceived('warning');
    });

    it('sends nothing when every listed channel is skipped, and says which', function (array $channels, string $expected) {
        secondChannel(['configured' => false], 'quiet');
        routeTo(['channels' => $channels]);

        expect(OpsMessage::make('inquiry.created')->send())->toBeNull()
            ->and(fn () => OpsMessage::make('inquiry.created')->title('Now')->sendNow())->toThrow(MessageSkipped::class, $expected)
            ->and(OpsNotify::skipReason(OpsMessage::make('inquiry.created'))?->getMessage())->toBe($expected)
            ->and(OpsNotifyLog::query()->count())->toBe(0);
    })->with([
        'one channel' => [['slack'], 'The only channel listed for the [inquiry.created] event cannot be used: slack. It is not defined or not configured.'],
        'several channels' => [['slack', 'quiet'], 'None of the channels listed for the [inquiry.created] event can be used: slack, quiet. They are not defined or not configured.'],
    ]);

    it('keeps the disabled wording for a disabled event, and none for one that is sent', function () {
        routeTo(['enabled' => false, 'channels' => ['slack']]);

        expect(fn () => OpsMessage::make('inquiry.created')->sendNow())->toThrow(MessageSkipped::class, 'Notifications are disabled globally or for the [inquiry.created] event.')
            ->and(OpsNotify::skipReason(OpsMessage::make('inquiry.created'))?->getMessage())->toBe('Notifications are disabled globally or for the [inquiry.created] event.');

        routeTo(['channels' => ['slack', 'push']]);

        expect(OpsNotify::skipReason(OpsMessage::make('inquiry.created')))->toBeNull();
    });

    it('names the skipped channels in the panel\'s test message', function (bool $viaQueue) {
        fakeBotRights();
        Http::fake(['*/getMe' => Http::response(['ok' => true, 'result' => ['username' => 'bot']])]);
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->admin());
        config(['queue.default' => 'database']);
        Queue::fake();
        routeTo(['channels' => ['slack']], 'ops.test');

        Livewire::test(OpsNotifyPage::class)
            ->callAction('sendTest', data: ['text' => 'hello', 'via_queue' => $viaQueue])
            ->assertNotified(Notification::make()->warning()->title('Not sent')
                ->body('The only channel listed for the [ops.test] event cannot be used: slack. It is not defined or not configured.'));

        Queue::assertNothingPushed();
        expect(OpsNotifyLog::query()->count())->toBe(0);
    })->with(['through the queue' => [true], 'right away' => [false]]);
});

describe('resend', function () {
    beforeEach(function () {
        fakeBotRights();
        Http::fake(['*/getMe' => Http::response(['ok' => true, 'result' => ['username' => 'bot']])]);
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->admin());
    });

    it('goes to the row\'s channel only on the sync queue', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        Http::fakeSequence('*/sendMessage')
            ->push(['ok' => false, 'description' => 'Bad Gateway'], 502)
            ->push(['ok' => true, 'result' => ['message_id' => 9]]);

        OpsMessage::make('inquiry.created')->send();
        $failed = OpsNotifyLog::query()->where('channel', 'telegram')->sole();

        Livewire::test(OpsNotifyPage::class)->callTableAction('resend', $failed)->assertNotified('Sent');

        // Once for the original message, and not again for the resend.
        expect(RecordingChannel::$sent)->toHaveCount(1)
            ->and(OpsNotifyLog::query()->orderBy('id')->pluck('status', 'channel')->all())->toBe(['telegram' => DeliveryStatus::Sent, 'push' => DeliveryStatus::Sent])
            ->and(OpsNotifyLog::query()->count())->toBe(3)
            ->and($failed->fresh()->status)->toBe(DeliveryStatus::Resent);
    });

    it('goes to the row\'s channel only through the queue', function () {
        routeTo(['channels' => ['telegram', 'push'], 'topic' => '5']);
        config(['queue.default' => 'database']);
        Queue::fake();
        $failed = OpsNotifyLog::query()->create([
            'channel' => 'push', 'topic' => null, 'event' => 'inquiry.created', 'level' => 'info',
            'title' => 'Hi', 'payload' => OpsMessage::make('inquiry.created')->title('Hi')->toArray(), 'status' => DeliveryStatus::Failed,
        ]);

        Livewire::test(OpsNotifyPage::class)->callTableAction('resend', $failed)->assertNotified('Queued');

        Queue::assertPushed(SendOpsMessage::class, 1);
        Queue::assertPushed(SendOpsMessage::class, fn (SendOpsMessage $job): bool => $job->destination == new Destination('push'));
        expect(OpsNotifyLog::query()->latest('id')->first())->channel->toBe('push')->topic->toBeNull();
    });

    /** A failed row as the panel finds it, written when the rules were still wrong. */
    function failedRow(string $channel, ?string $topic = null, ?OpsMessage $message = null): OpsNotifyLog
    {
        return OpsNotifyLog::query()->create([
            'channel' => $channel, 'topic' => $topic, 'event' => 'inquiry.created', 'level' => 'info', 'title' => 'Hi',
            'payload' => ($message ?? OpsMessage::make('inquiry.created')->title('Hi'))->toArray(), 'status' => DeliveryStatus::Failed,
        ]);
    }

    it('follows a channel name fixed in a single-channel rule', function (array $rule) {
        routeTo($rule);
        $failed = failedRow('pussh');

        Livewire::test(OpsNotifyPage::class)->callTableAction('resend', $failed)->assertNotified('Sent');

        expect(RecordingChannel::$sent)->toBe([['channel' => 'push', 'topic' => null, 'event' => 'inquiry.created']])
            ->and(OpsNotifyLog::query()->latest('id')->first())->channel->toBe('push')->status->toBe(DeliveryStatus::Sent)
            ->and($failed->fresh()->status)->toBe(DeliveryStatus::Resent);
    })->with([
        'channel' => [['channel' => 'push']],
        'channels with one name' => [['channels' => ['push']]],
    ]);

    it('follows a fixed topic', function (array $rule) {
        routeTo($rule);
        config(['queue.default' => 'database']);
        Queue::fake();
        $failed = failedRow('telegram', '99');

        Livewire::test(OpsNotifyPage::class)->callTableAction('resend', $failed)->assertNotified('Queued');

        Queue::assertPushed(SendOpsMessage::class, 1);
        Queue::assertPushed(SendOpsMessage::class, fn (SendOpsMessage $job): bool => $job->destination == new Destination('telegram', '5'));
        expect(OpsNotifyLog::query()->latest('id')->first())->channel->toBe('telegram')->topic->toBe('5');
    })->with([
        'single-channel rule' => [['topic' => '5']],
        'multi-channel rule' => [['channels' => ['push', 'telegram'], 'topic' => '5']],
    ]);

    it('falls back to the row\'s own destination when its channel has left a multi-channel rule', function () {
        secondChannel(name: 'sms');
        secondChannel(name: 'pager');
        routeTo(['channels' => ['sms', 'pager'], 'topic' => '5']);
        $failed = failedRow('push', '7');

        Livewire::test(OpsNotifyPage::class)->callTableAction('resend', $failed)->assertNotified('Sent');

        expect(RecordingChannel::$sent)->toBe([['channel' => 'push', 'topic' => '7', 'event' => 'inquiry.created']])
            ->and(OpsNotifyLog::query()->latest('id')->first())->channel->toBe('push')->topic->toBe('7')
            ->and($failed->fresh()->status)->toBe(DeliveryStatus::Resent);
    });

    it('falls back to the row\'s own destination when no listed channel can be used', function () {
        routeTo(['channels' => ['slack']]);
        $failed = failedRow('push');

        Livewire::test(OpsNotifyPage::class)->callTableAction('resend', $failed)->assertNotified('Sent');

        expect(RecordingChannel::$sent)->toBe([['channel' => 'push', 'topic' => null, 'event' => 'inquiry.created']]);
    });

    it('keeps following a channel and topic the message itself named', function () {
        secondChannel(name: 'sms');
        routeTo(['channels' => ['telegram', 'sms'], 'topic' => '5']);
        $failed = failedRow('push', '4', OpsMessage::make('inquiry.created')->channel('push')->topic(4));

        Livewire::test(OpsNotifyPage::class)->callTableAction('resend', $failed)->assertNotified('Sent');

        expect(RecordingChannel::$sent)->toBe([['channel' => 'push', 'topic' => '4', 'event' => 'inquiry.created']]);
    });

    it('is refused for an event that has been disabled since', function () {
        routeTo(['enabled' => false]);
        $failed = OpsNotifyLog::query()->create([
            'channel' => 'push', 'event' => 'inquiry.created', 'level' => 'info', 'payload' => [], 'status' => DeliveryStatus::Failed,
        ]);

        Livewire::test(OpsNotifyPage::class)->callTableAction('resend', $failed)->assertNotified('Not sent');

        expect(RecordingChannel::$sent)->toBe([])
            ->and($failed->fresh()->status)->toBe(DeliveryStatus::Failed);
    });

    it('says "Not sent" when the rules cannot be resolved', function (bool $queued) {
        // A hand-edited rule with a list where one channel name belongs.
        routeTo(['channel' => ['telegram', 'push']]);
        if ($queued) {
            config(['queue.default' => 'database']);
            Queue::fake();
        }
        $failed = failedRow('push');

        Livewire::test(OpsNotifyPage::class)->callTableAction('resend', $failed)->assertNotified('Not sent');

        expect(RecordingChannel::$sent)->toBe([])
            ->and(OpsNotifyLog::query()->count())->toBe(1)
            ->and($failed->fresh()->status)->toBe(DeliveryStatus::Failed);
    })->with(['through the queue' => [true], 'right away' => [false]]);
});

it('still tries the other channels with sendNow when a failed row cannot be marked failed', function () {
    routeTo(['channels' => ['telegram', 'push']]);
    telegramFails();
    // The database refuses the update that marks the row failed.
    OpsNotifyLog::updating(function (OpsNotifyLog $log): void {
        if ($log->status === DeliveryStatus::Failed) {
            throw new RuntimeException('Deadlock found');
        }
    });
    Log::spy();

    try {
        expect(fn () => OpsMessage::make('inquiry.created')->sendNow())->toThrow(ChannelException::class, 'Bad Gateway');
    } finally {
        OpsNotifyLog::flushEventListeners();
    }

    expect(RecordingChannel::$sent)->toHaveCount(1)
        ->and(OpsNotifyLog::query()->where('channel', 'push')->sole()->status)->toBe(DeliveryStatus::Sent);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $line): bool => str_contains($line, 'Deadlock found'))->once();
});

it('counts and digests a burst per channel', function () {
    routeTo(['channels' => ['telegram', 'push'], 'topic' => '3'], 'error.*');
    config(['queue.default' => 'database', 'ops-notify.burst' => ['max_per_event' => 2, 'window_minutes' => 5]]);
    Queue::fake();

    foreach (range(1, 5) as $i) {
        OpsMessage::make('error.thrown')->error()->title('Boom')->field('Request', $i)->send();
    }

    Queue::assertPushed(SendOpsMessage::class, 4);
    Queue::assertPushed(SendBurstDigest::class, 2);
    Queue::assertPushed(SendBurstDigest::class, fn (SendBurstDigest $job): bool => $job->destination == new Destination('telegram', '3'));
    Queue::assertPushed(SendBurstDigest::class, fn (SendBurstDigest $job): bool => $job->destination == new Destination('push'));

    expect(OpsNotifyLog::query()->where('channel', 'telegram')->where('status', DeliveryStatus::Suppressed)->count())->toBe(3)
        ->and(OpsNotifyLog::query()->where('channel', 'push')->where('status', DeliveryStatus::Suppressed)->count())->toBe(3);
});

describe('send id', function () {
    /** The migration that adds the column, to roll it back and run it again. */
    function sendIdMigration(): object
    {
        return require __DIR__.'/../database/migrations/2026_12_31_000000_add_send_id_to_ops_notify_logs_table.php';
    }

    /**
     * Makes the queries that read the table's columns throw while `fail` is set, as a database
     * that cannot be reached for a moment would.
     *
     * @return object{fail: bool}
     */
    function schemaChecksFail(bool $fail = true): object
    {
        $state = (object) ['fail' => $fail];

        DB::listen(function (QueryExecuted $query) use ($state): void {
            if ($state->fail && preg_match('/pragma_table|information_schema|pg_attribute|pg_class/i', $query->sql) === 1) {
                throw new RuntimeException('Schema is not readable');
            }
        });

        return $state;
    }

    /**
     * Runs $run with the test's own transaction closed, as a queue worker or a request without
     * one would, then clears the log rows it left behind.
     */
    function outsideTransaction(Closure $run): void
    {
        DB::rollBack();

        try {
            expect(DB::transactionLevel())->toBe(0);
            $run();
        } finally {
            OpsNotifyLog::query()->delete();
            DB::beginTransaction();
        }
    }

    /** @return list<?string> The send id of every row, oldest first. */
    function sendIds(): array
    {
        return OpsNotifyLog::query()->orderBy('id')->pluck('send_id')->all();
    }

    it('counts a message sent to several channels once among the seen events', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        telegramSends();

        foreach (range(1, 3) as $i) {
            OpsMessage::make('inquiry.created')->title("Inquiry {$i}")->send();
        }
        OpsMessage::make('build.done')->title('Build')->send();
        OpsMessage::make('filament.notification')->title('Bell')->channel('push')->send();
        OpsMessage::make('filament.notification')->title('Bell')->field('n', 2)->channel('push')->send();
        OpsMessage::make('filament.notification')->title('Bell')->field('n', 3)->send();

        expect(OpsNotifyLog::query()->count())->toBe(10)
            ->and(SeenEvents::counts())->toBe(['filament.notification' => 3, 'inquiry.created' => 3, 'build.done' => 1])
            ->and(SeenEvents::titles())->toBe(['Bell']);
    });

    it('counts separate messages to different channels each', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        telegramSends();

        OpsMessage::make('inquiry.created')->title('One')->channel('telegram')->send();
        OpsMessage::make('inquiry.created')->title('Two')->channel('push')->send();
        OpsMessage::make('build.done')->title('Both')->send();

        expect(SeenEvents::counts())->toBe(['inquiry.created' => 2, 'build.done' => 1]);
    });

    it('counts the history the same after a channel is removed from the config', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        telegramSends();

        OpsMessage::make('inquiry.created')->title('Both')->send();
        OpsMessage::make('inquiry.created')->title('One')->channel('telegram')->send();
        OpsMessage::make('inquiry.created')->title('Two')->channel('push')->send();

        expect(SeenEvents::counts())->toBe(['inquiry.created' => 3]);

        Cache::flush();
        config(['ops-notify.channels' => ['telegram' => config('ops-notify.channels.telegram')]]);

        expect(SeenEvents::counts())->toBe(['inquiry.created' => 3]);
    });

    it('counts rows without a send id one each', function () {
        foreach (['telegram', 'telegram', 'push'] as $channel) {
            OpsNotifyLog::query()->create(['channel' => $channel, 'event' => 'old.event', 'level' => 'info', 'title' => 'Old', 'payload' => [], 'status' => DeliveryStatus::Sent]);
        }
        foreach (['telegram', 'push'] as $channel) {
            OpsNotifyLog::query()->create(['channel' => $channel, 'send_id' => '01JGAAAAAAAAAAAAAAAAAAAAAA', 'event' => 'old.event', 'level' => 'info', 'title' => 'Old', 'payload' => [], 'status' => DeliveryStatus::Sent]);
        }
        config(['ops-notify.forward_database_notifications.default_event' => 'old.event']);

        expect(SeenEvents::counts())->toBe(['old.event' => 4])
            ->and(SeenEvents::titles())->toBe(['Old']);
    });

    it('orders the suggested titles by messages, not by log rows', function () {
        $row = fn (string $title, string $channel, ?string $sendId = null, DeliveryStatus $status = DeliveryStatus::Sent) => OpsNotifyLog::query()
            ->create(['channel' => $channel, 'send_id' => $sendId, 'event' => 'bell', 'level' => 'info', 'title' => $title, 'payload' => [], 'status' => $status]);

        // Two messages in four rows, then three messages in three rows.
        foreach (['01JGAAAAAAAAAAAAAAAAAAAAAA', '01JGBBBBBBBBBBBBBBBBBBBBBB'] as $sendId) {
            $row('Everywhere', 'telegram', $sendId);
            $row('Everywhere', 'push', $sendId);
        }
        foreach (range(1, 3) as $i) {
            $row('Telegram only', 'telegram');
        }
        // Held back on the first channel, sent on the second: still one message.
        $row('Half held back', 'telegram', '01JGCCCCCCCCCCCCCCCCCCCCCC', DeliveryStatus::Suppressed);
        $row('Half held back', 'push', '01JGCCCCCCCCCCCCCCCCCCCCCC');
        // Held back everywhere: not counted.
        $row('Held back', 'telegram', '01JGDDDDDDDDDDDDDDDDDDDDDD', DeliveryStatus::Suppressed);
        $row('Held back', 'push', '01JGDDDDDDDDDDDDDDDDDDDDDD', DeliveryStatus::Suppressed);
        config(['ops-notify.forward_database_notifications.default_event' => 'bell']);

        expect(SeenEvents::titles())->toBe(['Telegram only', 'Everywhere', 'Half held back'])
            ->and(SeenEvents::counts())->toBe(['bell' => 6]);
    });

    it('counts a send once when only some of its rows are inside the window', function () {
        config(['ops-notify.log.prune_after_days' => 7, 'ops-notify.forward_database_notifications.default_event' => 'bell']);
        $this->freezeSecond();
        $row = function (string $title, string $channel, ?string $sendId, int $secondsFromEdge): void {
            OpsNotifyLog::query()
                ->create(['channel' => $channel, 'send_id' => $sendId, 'event' => 'bell', 'level' => 'info', 'title' => $title, 'payload' => [], 'status' => DeliveryStatus::Sent])
                ->forceFill(['created_at' => SeenEvents::since()->addSeconds($secondsFromEdge)])->save();
        };

        // The first row of the send is just too old, its sibling is just inside.
        $row('Straddling', 'telegram', '01JGAAAAAAAAAAAAAAAAAAAAAA', -1);
        $row('Straddling', 'push', '01JGAAAAAAAAAAAAAAAAAAAAAA', 1);
        // Both rows too old.
        $row('Too old', 'telegram', '01JGBBBBBBBBBBBBBBBBBBBBBB', -2);
        $row('Too old', 'push', '01JGBBBBBBBBBBBBBBBBBBBBBB', -1);
        // Two messages, so the order tells that the straddling one counts once, not twice.
        $row('Twice', 'telegram', null, 1);
        $row('Twice', 'telegram', null, 1);

        expect(SeenEvents::counts())->toBe(['bell' => 3])
            ->and(SeenEvents::titles())->toBe(['Twice', 'Straddling']);
    });

    it('gives the rows of one send the same id, and each send its own', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        config(['queue.default' => 'database']);
        Queue::fake();

        $first = OpsNotify::sendAll(OpsMessage::make('inquiry.created')->title('One'));
        $second = OpsNotify::sendAll(OpsMessage::make('inquiry.created')->title('Two'));

        expect($first)->toHaveCount(2)
            ->and($first[0]->send_id)->toBeString()->toHaveLength(26)->toBe($first[1]->send_id)
            ->and($second[0]->send_id)->toBeString()->toBe($second[1]->send_id)->not->toBe($first[0]->send_id)
            ->and(sendIds())->toBe([$first[0]->send_id, $first[0]->send_id, $second[0]->send_id, $second[0]->send_id]);
    });

    it('leaves it empty for a message with one destination', function (array $rule, ?string $channel) {
        routeTo($rule);
        telegramSends();

        $message = OpsMessage::make('inquiry.created');
        $channel === null ? $message->send() : $message->channel($channel)->send();
        OpsMessage::make('inquiry.created')->title('Now')->sendNow();

        expect(sendIds())->toBe([null, null]);
    })->with([
        'no channels list' => [['topic' => '3'], null],
        'one listed channel' => [['channels' => ['push']], null],
        'one usable channel of two listed' => [['channels' => ['telegram', 'gone']], null],
    ]);

    it('leaves it empty when the message names its own channel', function () {
        routeTo(['channels' => ['telegram', 'push']]);

        OpsMessage::make('inquiry.created')->channel('push')->send();

        expect(sendIds())->toBe([null]);
    });

    it('sets it with sendNow too', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        telegramSends();

        OpsMessage::make('inquiry.created')->sendNow();

        [$telegram, $push] = sendIds();

        expect($telegram)->toBeString()->toBe($push);
    });

    it('leaves it empty on a resend', function () {
        fakeBotRights();
        Http::fake(['*/getMe' => Http::response(['ok' => true, 'result' => ['username' => 'bot']])]);
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->admin());
        routeTo(['channels' => ['telegram', 'push']]);
        Http::fakeSequence('*/sendMessage')
            ->push(['ok' => false, 'description' => 'Bad Gateway'], 502)
            ->push(['ok' => true, 'result' => ['message_id' => 9]]);

        OpsMessage::make('inquiry.created')->send();
        $failed = OpsNotifyLog::query()->where('channel', 'telegram')->sole();

        Livewire::test(OpsNotifyPage::class)->callTableAction('resend', $failed)->assertNotified('Sent');

        [$telegram, $push, $resent] = sendIds();

        expect($telegram)->toBeString()->toBe($push)
            ->and($resent)->toBeNull();

        // The resend is a message of its own: it reached the chat a second time.
        expect(SeenEvents::counts())->toBe(['inquiry.created' => 2]);
    });

    it('gives it to the rows held back by a burst, and none to the digests', function () {
        routeTo(['channels' => ['telegram', 'push']], 'error.*');
        config(['queue.default' => 'database', 'ops-notify.burst' => ['max_per_event' => 1, 'window_minutes' => 5]]);
        Queue::fake();

        OpsMessage::make('error.thrown')->title('One')->send();
        $held = OpsNotify::sendAll(OpsMessage::make('error.thrown')->title('Two'));

        expect($held)->toHaveCount(2)
            ->and($held[0]->status)->toBe(DeliveryStatus::Suppressed)
            ->and($held[0]->send_id)->toBeString()->toBe($held[1]->send_id);

        $digest = OpsNotify::queue(OpsMessage::make('error.thrown')->title('Digest'), new Destination('push'), digest: true);

        expect($digest->send_id)->toBeNull();
    });

    describe('before the migration has run', function () {
        beforeEach(function () {
            sendIdMigration()->down();
            routeTo(['channels' => ['telegram', 'push']]);
        });

        it('still logs and queues a message sent to several channels, and warns once', function () {
            config(['queue.default' => 'database']);
            Queue::fake();
            Log::spy();

            $logs = [
                ...OpsNotify::sendAll(OpsMessage::make('inquiry.created')->title('One')),
                ...OpsNotify::sendAll(OpsMessage::make('inquiry.created')->title('Two')),
            ];

            Queue::assertPushed(SendOpsMessage::class, 4);
            expect($logs)->toHaveCount(4)
                ->and(OpsNotifyLog::query()->pluck('channel')->all())->toBe(['telegram', 'push', 'telegram', 'push']);
            Log::shouldHaveReceived('warning')->withArgs(fn (string $line): bool => str_contains($line, 'send_id'))->once();
        });

        it('still delivers with sendNow', function () {
            telegramSends();

            OpsMessage::make('inquiry.created')->sendNow();

            expect(RecordingChannel::$sent)->toHaveCount(1)
                ->and(OpsNotifyLog::query()->pluck('status')->all())->toBe([DeliveryStatus::Sent, DeliveryStatus::Sent]);
        });

        it('uses the column as soon as it is there', function () {
            config(['queue.default' => 'database']);
            Queue::fake();

            OpsNotify::sendAll(OpsMessage::make('inquiry.created')->title('One'));
            sendIdMigration()->up();
            $this->travel(6)->minutes();
            $logs = OpsNotify::sendAll(OpsMessage::make('inquiry.created')->title('Two'));

            expect($logs[0]->send_id)->toBeString()->toBe($logs[1]->send_id);
        });

        it('counts rows instead of messages among the seen events', function () {
            telegramSends();
            Log::spy();

            OpsMessage::make('inquiry.created')->send();

            expect(SeenEvents::counts())->toBe(['inquiry.created' => 2]);
            Log::shouldHaveReceived('warning')->withArgs(fn (string $line): bool => str_contains($line, 'Settings counts a message sent to several channels once per channel'))->once();
        });
    });

    // Inside the test's transaction, as a send from a transaction of the app's own: on
    // PostgreSQL the failed insert must not abort it, or no row could follow.
    it('still writes the rows when the column goes away under a running process', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        config(['queue.default' => 'database']);
        Queue::fake();
        $level = DB::transactionLevel();

        OpsNotify::sendAll(OpsMessage::make('inquiry.created')->title('One'));
        sendIdMigration()->down();
        $logs = OpsNotify::sendAll(OpsMessage::make('inquiry.created')->title('Two'));

        Queue::assertPushed(SendOpsMessage::class, 4);
        expect($level)->toBeGreaterThan(0)
            ->and(DB::transactionLevel())->toBe($level)
            ->and($logs)->toHaveCount(2)
            ->and(OpsNotifyLog::query()->count())->toBe(4);
    });

    it('reports the failed insert, not the savepoint, when the savepoint is gone by then', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        config(['queue.default' => 'database']);
        Queue::fake();
        Log::spy();
        // A savepoint of the test's own, to return to at the end: PostgreSQL, which never
        // loses a savepoint by itself, aborts the transaction when the rollback to it fails.
        DB::beginTransaction();
        $level = DB::transactionLevel();
        // As a commit in between would on MySQL: the savepoint cannot be rolled back to any more.
        OpsNotifyLog::created(function (OpsNotifyLog $log): void {
            if ($log->channel === 'telegram') {
                DB::unprepared('RELEASE SAVEPOINT ops_notify_log_insert');

                throw new RuntimeException('Server has gone away');
            }
        });

        try {
            OpsNotify::sendAll(OpsMessage::make('inquiry.created'));
        } finally {
            OpsNotifyLog::flushEventListeners();
        }

        // The connection is not left a level too high, and the error is the insert's own.
        expect(DB::transactionLevel())->toBe($level);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $line): bool => str_contains($line, 'Server has gone away'))->once();

        // The other channel still gets its row and its job.
        if (DB::getDriverName() !== 'pgsql') {
            Queue::assertPushed(SendOpsMessage::class, 1);
            expect(OpsNotifyLog::query()->where('channel', 'push')->count())->toBe(1);
        }

        DB::rollBack();
    });

    it('inserts without a savepoint when none can be set', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        config(['queue.default' => 'database']);
        Queue::fake();
        $level = DB::transactionLevel();
        // Laravel still counts a transaction that a raw COMMIT has ended: PostgreSQL then
        // refuses the savepoint.
        DB::unprepared('COMMIT');

        try {
            $logs = OpsNotify::sendAll(OpsMessage::make('inquiry.created'));

            expect(DB::transactionLevel())->toBe($level)
                ->and($logs)->toHaveCount(2)
                ->and($logs[0]->send_id)->toBeString()->toBe($logs[1]->send_id)
                ->and(OpsNotifyLog::query()->count())->toBe(2);
        } finally {
            OpsNotifyLog::query()->delete();
            DB::unprepared('BEGIN');
        }

        Queue::assertPushed(SendOpsMessage::class, 2);
    });

    it('leaves the transaction events of the app alone and releases its savepoint', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        config(['queue.default' => 'database']);
        Queue::fake();
        $events = 0;
        Event::listen([TransactionBeginning::class, TransactionCommitted::class], function () use (&$events): void {
            $events++;
        });

        $logs = OpsNotify::sendAll(OpsMessage::make('inquiry.created'));

        expect($logs)->toHaveCount(2)
            ->and($events)->toBe(0)
            // Released: there is none left to release. In a savepoint, for PostgreSQL's sake.
            ->and(fn () => DB::transaction(fn () => DB::unprepared('RELEASE SAVEPOINT ops_notify_log_insert')))->toThrow(QueryException::class)
            ->and($events)->toBe(1);
    });

    it('still writes the rows when the column goes away outside a transaction', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        config(['queue.default' => 'database']);
        Queue::fake();

        outsideTransaction(function () {
            OpsNotify::sendAll(OpsMessage::make('inquiry.created')->title('One'));
            sendIdMigration()->down();

            try {
                $logs = OpsNotify::sendAll(OpsMessage::make('inquiry.created')->title('Two'));

                expect($logs)->toHaveCount(2)
                    ->and(OpsNotifyLog::query()->count())->toBe(4);
            } finally {
                sendIdMigration()->up();
            }
        });

        Queue::assertPushed(SendOpsMessage::class, 4);
    });

    it('keeps the transaction of the app usable when the insert fails for another reason', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        config(['queue.default' => 'database']);
        Queue::fake();
        $level = DB::transactionLevel();
        OpsNotifyLog::created(function (OpsNotifyLog $log): void {
            if ($log->channel === 'telegram') {
                throw new RuntimeException('Server has gone away');
            }
        });

        try {
            OpsNotify::sendAll(OpsMessage::make('inquiry.created'));
        } finally {
            OpsNotifyLog::flushEventListeners();
        }

        // The failed row went with its savepoint, and is not written a second time.
        Queue::assertPushed(SendOpsMessage::class, 1);
        expect($level)->toBeGreaterThan(0)
            ->and(DB::transactionLevel())->toBe($level)
            ->and(OpsNotifyLog::query()->pluck('channel')->all())->toBe(['push']);
    });

    it('sends without the id while the column cannot be checked, and asks again for the next message', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        config(['queue.default' => 'database']);
        Queue::fake();
        Log::spy();
        $down = schemaChecksFail();

        $first = OpsNotify::sendAll(OpsMessage::make('inquiry.created')->title('One'));
        $down->fail = false;
        $second = OpsNotify::sendAll(OpsMessage::make('inquiry.created')->title('Two'));

        Queue::assertPushed(SendOpsMessage::class, 4);
        expect($first)->toHaveCount(2)
            ->and($first[0]->send_id)->toBeNull()
            ->and($first[1]->send_id)->toBeNull()
            // No five-minute wait: a check that failed is not an answer.
            ->and($second[0]->send_id)->toBeString()->toBe($second[1]->send_id);
        Log::shouldNotHaveReceived('warning', [Mockery::on(fn (string $line): bool => str_contains($line, 'send_id'))]);
    });

    it('does not write a row twice when the insert fails and the column cannot be checked again', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        config(['queue.default' => 'database']);
        Queue::fake();
        $down = schemaChecksFail(false);
        // Fails after the row is written, and takes the schema queries down with it.
        OpsNotifyLog::created(function (OpsNotifyLog $log) use ($down): void {
            if ($log->channel === 'telegram' && ! $down->fail) {
                $down->fail = true;

                throw new RuntimeException('Server has gone away');
            }
        });

        // Outside a transaction, where the failed insert is not undone.
        outsideTransaction(function () use ($down) {
            try {
                OpsNotify::sendAll(OpsMessage::make('inquiry.created'));
            } finally {
                OpsNotifyLog::flushEventListeners();
                $down->fail = false;
            }

            expect(OpsNotifyLog::query()->pluck('channel')->all())->toBe(['telegram', 'push']);
        });
    });

    it('does not write a row twice when the insert fails for another reason', function () {
        routeTo(['channels' => ['telegram', 'push']]);
        config(['queue.default' => 'database']);
        Queue::fake();
        // Fails after the row is written, as a lost connection would.
        OpsNotifyLog::created(function (OpsNotifyLog $log): void {
            if ($log->channel === 'telegram') {
                throw new RuntimeException('Server has gone away');
            }
        });

        // Outside a transaction, where the failed insert is not undone.
        outsideTransaction(function () {
            try {
                OpsNotify::sendAll(OpsMessage::make('inquiry.created'));
            } finally {
                OpsNotifyLog::flushEventListeners();
            }

            expect(OpsNotifyLog::query()->pluck('channel')->all())->toBe(['telegram', 'push']);
        });
    });

    it('rolls the migration back and runs it again', function () {
        $new = 'ops_notify_logs_event_created_at_status_send_id_index';
        $old = 'ops_notify_logs_created_at_event_status_index';

        expect(Schema::hasColumn('ops_notify_logs', 'send_id'))->toBeTrue()
            ->and(Schema::hasIndex('ops_notify_logs', $new))->toBeTrue()
            ->and(Schema::hasIndex('ops_notify_logs', $old))->toBeFalse();

        sendIdMigration()->down();
        sendIdMigration()->down();

        expect(Schema::hasColumn('ops_notify_logs', 'send_id'))->toBeFalse()
            ->and(Schema::hasIndex('ops_notify_logs', $new))->toBeFalse()
            ->and(Schema::hasIndex('ops_notify_logs', $old))->toBeTrue();

        sendIdMigration()->up();
        sendIdMigration()->up();

        expect(Schema::hasColumn('ops_notify_logs', 'send_id'))->toBeTrue()
            ->and(Schema::hasIndex('ops_notify_logs', $new))->toBeTrue()
            ->and(Schema::hasIndex('ops_notify_logs', $old))->toBeFalse();
    });
});

describe('settings', function () {
    function openSettings(): mixed
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['status' => 'creator', 'username' => 'bot']])]);
        Filament::setCurrentPanel('admin');
        test()->actingAs(test()->admin());

        return Livewire::test(OpsNotifyPage::class)->mountAction('settings');
    }

    function storedRules(): array
    {
        return app(SettingsStore::class)->formValues()['events'];
    }

    it('keeps the channels of stored rules when the settings are saved', function (bool $secondChannel) {
        if (! $secondChannel) {
            config(['ops-notify.channels' => ['telegram' => config('ops-notify.channels.telegram')]]);
        }

        $rules = [
            'inquiry.*' => ['topic' => '3', 'channels' => ['telegram', 'push'], 'enabled' => true],
            'error.*' => ['channel' => 'push', 'enabled' => true],
            'build.*' => ['topic' => '4', 'enabled' => true],
            'old.*' => ['channel' => 'telegram', 'channels' => ['gone'], 'enabled' => false],
        ];
        app(SettingsStore::class)->save(['events' => $rules]);

        openSettings()->callMountedAction()->assertHasNoActionErrors()->assertNotified('Settings saved');

        // `channels` wins over `channel`, so the latter was already dead in old.*.
        expect(storedRules())->toBe([...$rules, 'old.*' => ['channels' => ['gone'], 'enabled' => false]]);
    })->with(['one channel defined' => [false], 'two channels defined' => [true]]);

    it('keeps a rule\'s channels when its pattern is renamed', function () {
        app(SettingsStore::class)->save(['events' => ['inquiry.*' => ['channels' => ['push'], 'enabled' => true]]]);

        $page = openSettings();
        $key = array_key_first($page->get('mountedActions.0.data.events'));

        $page->set("mountedActions.0.data.events.{$key}.pattern", 'lead.*')->callMountedAction()->assertHasNoActionErrors();

        expect(storedRules())->toBe(['lead.*' => ['channels' => ['push'], 'enabled' => true]]);
    });

    it('offers the channels only when there is more than one', function (bool $secondChannel) {
        if (! $secondChannel) {
            config(['ops-notify.channels' => ['telegram' => config('ops-notify.channels.telegram')]]);
        }
        app(SettingsStore::class)->save(['events' => ['inquiry.*' => ['topic' => '3']]]);

        $page = openSettings();
        $key = array_key_first($page->get('mountedActions.0.data.events'));

        $page->assertSchemaComponentExists('routing.events', 'mountedActionSchema0', function (Field $repeater) use ($key, $secondChannel): bool {
            $field = $repeater->getChildSchema($key)->getFlatFields(withHidden: true)['channels'];

            return $secondChannel
                ? $field instanceof Select
                    && $field->getOptions() === ['telegram' => 'telegram', 'push' => 'push']
                    // An empty selection means the default channel, and says so.
                    && $field->getPlaceholder() === 'Default (telegram)'
                : $field instanceof Hidden;
        });
    })->with(['one channel defined' => [false], 'two channels defined' => [true]]);

    it('saves the channels picked for a rule', function () {
        app(SettingsStore::class)->save(['events' => [
            'inquiry.*' => ['topic' => '3'],
            'error.*' => ['channel' => 'push'],
            'build.*' => ['channels' => ['telegram', 'push']],
        ]]);

        $page = openSettings();
        [$inquiry, $error, $build] = array_keys($page->get('mountedActions.0.data.events'));

        $page
            ->set("mountedActions.0.data.events.{$inquiry}.channels", ['push', 'telegram'])
            ->set("mountedActions.0.data.events.{$error}.channels", ['telegram'])
            ->set("mountedActions.0.data.events.{$build}.channels", [])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        expect(storedRules())->toBe([
            'inquiry.*' => ['topic' => '3', 'channels' => ['push', 'telegram'], 'enabled' => true],
            'error.*' => ['channels' => ['telegram'], 'enabled' => true],
            'build.*' => ['enabled' => true],
        ]);
    });

    it('filters the history by channel only when there is more than one', function (bool $secondChannel) {
        if (! $secondChannel) {
            config(['ops-notify.channels' => ['telegram' => config('ops-notify.channels.telegram')]]);
        }
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['status' => 'creator', 'username' => 'bot']])]);
        Filament::setCurrentPanel('admin');
        $this->actingAs($this->admin());

        $page = Livewire::test(OpsNotifyPage::class);

        $secondChannel ? $page->assertTableFilterVisible('channel') : $page->assertTableFilterHidden('channel');
    })->with(['one channel defined' => [false], 'two channels defined' => [true]]);
});
