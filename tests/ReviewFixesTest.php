<?php

use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spokospace\OpsNotify\Enums\DeliveryStatus;
use Spokospace\OpsNotify\Enums\Level;
use Spokospace\OpsNotify\Exceptions\ChannelException;
use Spokospace\OpsNotify\Filament\Pages\OpsNotifyPage;
use Spokospace\OpsNotify\Models\OpsNotifyLog;
use Spokospace\OpsNotify\OpsMessage;
use Spokospace\OpsNotify\Settings\SettingsStore;

class DeployFailed extends Notification
{
    public function via(object $notifiable): array
    {
        return ['ops'];
    }

    public function toOps(object $notifiable): OpsMessage
    {
        return OpsMessage::make('build.failed')->error()->title('Deploy failed');
    }
}

/** A second channel, so a test can prove the ops channel's failure does not stop the others. */
class RecordingChannel
{
    public static int $count = 0;

    public function send(object $notifiable, Notification $notification): void
    {
        self::$count++;
    }
}

class BuildBroke extends Notification
{
    public function via(object $notifiable): array
    {
        // ops first: if it throws, Laravel never reaches the recording channel.
        return ['ops', RecordingChannel::class];
    }

    public function toOps(object $notifiable): OpsMessage
    {
        return OpsMessage::make('build.failed')->error()->title('Build broke');
    }
}

it('sends one message when an ops notification goes to several users', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);

    NotificationFacade::send([$this->admin(), $this->admin(), $this->admin()], new DeployFailed);

    Http::assertSentCount(1);
});

it('delivers without buttons when telegram rejects a button url', function () {
    Http::fakeSequence('api.telegram.org/*')
        ->push(['ok' => false, 'description' => 'Bad Request: BUTTON_URL_INVALID'], 400)
        ->push(['ok' => true, 'result' => ['message_id' => 5]]);

    $log = OpsMessage::make('inquiry.created')->title('New inquiry')->button('Open', 'http://localhost/admin/x')->sendNow();

    expect($log->status)->toBe(DeliveryStatus::Sent);

    $retry = Http::recorded()->last()[0];
    expect($retry->data())->not->toHaveKey('reply_markup')
        ->and($retry['text'])->toContain('<b>Open:</b> http://localhost/admin/x');
});

it('does not retry without buttons for other errors', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request: chat not found'], 400)]);

    expect(fn () => OpsMessage::make('x')->button('Open', 'https://x.test')->sendNow())->toThrow(ChannelException::class);

    Http::assertSentCount(1);
});

it('marks the row failed on a misconfigured channel instead of leaving it queued', function () {
    Http::fake();
    config(['ops-notify.events' => ['x' => ['channel' => 'slack']]]);

    expect(fn () => OpsMessage::make('x')->sendNow())->toThrow(InvalidArgumentException::class);

    expect(OpsNotifyLog::query()->sole())
        ->status->toBe(DeliveryStatus::Failed)
        ->error->toContain('slack');
});

it('shows a misconfiguration on the page instead of a server error', function () {
    fakeBotRights();
    Http::fake(['*/getMe' => Http::response(['ok' => true, 'result' => ['username' => 'bot']])]);
    config(['ops-notify.events' => ['ops.test' => ['channel' => 'slack']]]);
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin());

    Livewire::test(OpsNotifyPage::class)
        ->callAction('sendTest', data: ['text' => 'x'])
        ->assertNotified('Not sent');
});

it('truncates a huge body in the log so the insert cannot fail', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);

    $log = OpsMessage::make('error.x')->line(str_repeat('stack frame ', 20000))->sendNow();

    expect(mb_strlen($log->body))->toBeLessThanOrEqual(10003);
});

it('shows the .env value in a locked settings field', function () {
    config(['ops-notify.enabled' => false, 'ops-notify.channels.telegram.chat_id' => '-100ENV']);
    $store = new SettingsStore;

    expect($store->formValues())
        ->enabled->toBeFalse()
        ->telegram_chat_id->toBe('-100ENV');
});

it('does not change the bot update filter when discovering chats', function () {
    Http::fake([
        '*/getMe' => Http::response(['ok' => true, 'result' => ['username' => 'bot']]),
        '*/getUpdates' => Http::response(['ok' => true, 'result' => []]),
    ]);

    $this->artisan('ops-notify:telegram-chats')->assertSuccessful();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/getUpdates') && ! isset($request['allowed_updates']));
});

it('marks the original row resent so it cannot be resent twice', function () {
    fakeBotRights();
    Http::fakeSequence('*/sendMessage')
        ->push(['ok' => false, 'description' => 'Bad Gateway'], 502)
        ->push(['ok' => true, 'result' => ['message_id' => 9]]);
    Http::fake(['*/getMe' => Http::response(['ok' => true, 'result' => ['username' => 'bot']])]);
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin());

    $failed = OpsMessage::make('build.failed')->send()->fresh();

    Livewire::test(OpsNotifyPage::class)
        ->callTableAction('resend', $failed)
        ->assertNotified('Sent')
        ->assertTableActionHidden('resend', $failed->fresh());

    $new = OpsNotifyLog::query()->latest('id')->first();
    expect($failed->fresh())
        ->status->toBe(DeliveryStatus::Resent)
        ->error->toBe((string) $new->id);
});

it('does not mark a row resent when the burst guard holds the resend back', function () {
    fakeBotRights();
    config(['queue.default' => 'database', 'ops-notify.burst' => ['max_per_event' => 1, 'window_minutes' => 5]]);
    Queue::fake();
    Http::fake(['*/getMe' => Http::response(['ok' => true, 'result' => ['username' => 'bot']])]);
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin());

    $failed = OpsNotifyLog::query()->create([
        'channel' => 'telegram', 'event' => 'build.failed', 'level' => Level::Error,
        'title' => 'Build failed', 'status' => DeliveryStatus::Failed,
    ]);

    // Push the event to its burst limit so the resend itself is the one that gets held.
    OpsMessage::make('build.failed')->error()->title('Build failed')->send();

    Livewire::test(OpsNotifyPage::class)
        ->callTableAction('resend', $failed)
        ->assertNotified('Not sent')
        ->assertTableActionVisible('resend', $failed->fresh());

    // The original keeps its Failed status (and Resend button); the held attempt is logged suppressed.
    expect($failed->fresh()->status)->toBe(DeliveryStatus::Failed)
        ->and(OpsNotifyLog::query()->where('status', DeliveryStatus::Suppressed)->count())->toBe(1);
});

it('marks a rate-limited message failed on the sync queue instead of losing it', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 5]], 429)]);

    $log = OpsMessage::make('x')->send()->fresh();

    expect($log->status)->toBe(DeliveryStatus::Failed)
        ->and($log->error)->toContain('Too Many Requests');
});

it('sends the message instead of a 500 when the dedupe cache is down', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);

    // Only the dedupe lookup is broken; everything else in the cache keeps working.
    $store = Cache::store();
    Cache::partialMock()
        ->shouldReceive('add')
        ->andReturnUsing(function (string $key, ...$args) use ($store) {
            if (str_starts_with($key, 'ops-notify:dedupe:')) {
                throw new RuntimeException('Connection refused [tcp://redis:6379]');
            }

            return $store->add($key, ...$args);
        });

    $log = OpsMessage::make('inquiry.created')->title('New inquiry')->send();

    expect($log)->not->toBeNull()
        ->and($log->fresh()->status)->toBe(DeliveryStatus::Sent);
    Http::assertSentCount(1);
});

it('keeps the other channels when the ops channel cannot reach the cache', function () {
    Http::fake(['*/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    RecordingChannel::$count = 0;
    // Every cache write fails, so the ops channel's dedupe check throws.
    Cache::partialMock()
        ->shouldReceive('add')
        ->andThrow(new RuntimeException('cache down'));

    NotificationFacade::send([$this->admin(), $this->admin()], new BuildBroke);

    // Both notifiables still reached the recording channel; the ops failure did not abort the loop.
    expect(RecordingChannel::$count)->toBe(2);
});
