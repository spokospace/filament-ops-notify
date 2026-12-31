<?php

namespace Spokospace\OpsNotify;

use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Localizable;
use Spokospace\OpsNotify\Channels\Telegram\TelegramChannel;
use Spokospace\OpsNotify\Enums\DeliveryStatus;
use Spokospace\OpsNotify\Exceptions\ChannelException;
use Spokospace\OpsNotify\Exceptions\MessageSkipped;
use Spokospace\OpsNotify\Jobs\SendBurstDigest;
use Spokospace\OpsNotify\Jobs\SendOpsMessage;
use Spokospace\OpsNotify\Models\OpsNotifyLog;
use Spokospace\OpsNotify\Settings\SettingsStore;
use Spokospace\OpsNotify\Support\BurstGuard;
use Spokospace\OpsNotify\Support\Destination;
use Spokospace\OpsNotify\Support\QueueStatus;
use Spokospace\OpsNotify\Support\RoutingRules;
use Throwable;

class OpsNotifier
{
    use Localizable;

    /** Seconds before the log table is checked again for a `send_id` column it did not have. */
    private const SEND_ID_RECHECK_SECONDS = 300;

    /** The savepoint around a log insert. Laravel's own are named trans2, trans3, ... */
    private const LOG_SAVEPOINT = 'ops_notify_log_insert';

    /** Whether the log table has the `send_id` column; null until checked. */
    private ?bool $hasSendId = null;

    /** When $hasSendId was read. */
    private int $sendIdCheckedAt = 0;

    public function __construct(
        private readonly ChannelManager $channels,
        private readonly SettingsStore $settings,
    ) {}

    public function isEnabled(): bool
    {
        if (config('ops-notify.disable_in_tests', true) && app()->runningUnitTests()) {
            return false;
        }

        $this->settings->apply();

        return (bool) config('ops-notify.enabled');
    }

    public function channels(): ChannelManager
    {
        return $this->channels;
    }

    /**
     * The default channel as a Telegram channel, for Telegram-only features (topics, bot profile).
     *
     * @throws ChannelException when the default channel is not a Telegram driver.
     */
    public function telegram(): TelegramChannel
    {
        return $this->channels->telegram();
    }

    /** Language of the text the package puts into messages: ops-notify.locale, else the app's. */
    public function locale(): string
    {
        $this->settings->apply();

        return (string) (config('ops-notify.locale') ?: config('app.locale'));
    }

    /**
     * Runs $callback in the messages' locale. Use it when building a message from package
     * strings, so a message is never half in the viewer's language and half in the chat's.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function inMessageLocale(callable $callback): mixed
    {
        return $this->withLocale($this->locale(), $callback(...));
    }

    /**
     * Queue a message. Never throws: a broken notification setup must not break the request
     * that triggered it (saving an inquiry, finishing a build). Problems are logged as warnings.
     *
     * An event routed to several channels (a rule's `channels`) is queued once per channel; this
     * returns the first of those rows, sendAll() all of them.
     *
     * @return OpsNotifyLog|null The log row as queued, or null when skipped or logging is off.
     */
    public function send(OpsMessage $message): ?OpsNotifyLog
    {
        return $this->sendAll($message)[0] ?? null;
    }

    /**
     * send(), with the log row of every channel the message was queued for, in the order the
     * rule lists them. Each channel is its own delivery: one that cannot be logged, queued or (on
     * the sync queue) delivered is reported as a warning and does not stop the others.
     *
     * @return list<OpsNotifyLog> Empty when skipped or logging is off.
     */
    public function sendAll(OpsMessage $message): array
    {
        try {
            $destinations = $this->resolveDestinations($message, warn: true);
        } catch (Throwable $e) {
            Log::warning('[ops-notify] Could not send "'.$message->event.'": '.$e->getMessage());

            return [];
        }

        $logs = [];
        $sendId = $this->sendId($destinations);

        foreach ($destinations as $destination) {
            if ($log = $this->sendThrough($message, $destination, $sendId)) {
                $logs[] = $log;
            }
        }

        return $logs;
    }

    /**
     * @internal send() to one given destination instead of the routed ones, for resending a log
     *           row to one channel only (see resendDestination()). The switches that silence the
     *           event still apply.
     */
    public function sendTo(OpsMessage $message, Destination $destination): ?OpsNotifyLog
    {
        try {
            if (! $this->accepts($message)) {
                return null;
            }
        } catch (Throwable $e) {
            Log::warning('[ops-notify] Could not send "'.$message->event.'": '.$e->getMessage());

            return null;
        }

        return $this->sendThrough($message, $destination);
    }

    /**
     * @internal Queues a message that has already passed routing and the burst guard, such as
     *           a burst digest. May throw on the sync queue.
     *
     * @param  bool  $digest  Marks the log row as a burst digest.
     */
    public function queue(OpsMessage $message, Destination $destination, bool $digest = false): ?OpsNotifyLog
    {
        $log = $this->createLog($message, $destination, digest: $digest);
        $this->dispatch($message, $destination, $log);

        return $log;
    }

    /**
     * Deliver synchronously, bypassing the queue. An event routed to several channels is
     * delivered to each of them, even when one fails; the first failure is then thrown once all
     * were tried. Returns the first channel's log row.
     *
     * @throws MessageSkipped when notifications are disabled globally or for this event, or when
     *                        none of the channels the event's rule lists can be used.
     * @throws ChannelException when the channel rejects the message.
     * @throws Throwable on misconfiguration (unknown channel or driver); the log row is marked failed.
     */
    public function sendNow(OpsMessage $message): ?OpsNotifyLog
    {
        $skipped = [];
        $destinations = $this->resolveDestinations($message, warn: true, skipped: $skipped);

        return $this->deliverNow($message, $destinations, $skipped);
    }

    /**
     * @internal sendNow() to one given destination instead of the routed ones (see sendTo()).
     *
     * @throws MessageSkipped
     * @throws ChannelException
     * @throws Throwable
     */
    public function sendNowTo(OpsMessage $message, Destination $destination): ?OpsNotifyLog
    {
        return $this->deliverNow($message, $this->accepts($message) ? [$destination] : []);
    }

    /**
     * @internal False when the message must not be sent at all: notifications are off globally
     *           or for its event. Says nothing about whether its channels can be used.
     */
    public function accepts(OpsMessage $message): bool
    {
        return $this->isEnabled()
            && RoutingRules::sends(RoutingRules::ruleFor((array) config('ops-notify.events', []), $message->event));
    }

    /**
     * @internal Why the message would go nowhere, or null when it has a destination: for telling
     *           the user before queueing, since send() itself only logs a warning.
     */
    public function skipReason(OpsMessage $message): ?MessageSkipped
    {
        $skipped = [];

        if ($this->resolveDestinations($message, warn: false, skipped: $skipped) !== []) {
            return null;
        }

        return $skipped === [] ? MessageSkipped::for($message->event) : MessageSkipped::channelsUnusable($message->event, $skipped);
    }

    /**
     * @internal Where resending a log row's message goes. The event is routed again, so a rule
     *           corrected since the failure (a mistyped channel, a deleted topic) is followed:
     *
     *           - one destination now: that one;
     *           - several: the one on the row's channel, with its current topic, so the channels
     *             that got their own rows are not sent to again;
     *           - several, none on the row's channel (or none usable at all): the row's own.
     *
     * @param  Destination  $original  Where the row went (OpsNotifyLog::destination()).
     */
    public function resendDestination(OpsMessage $message, Destination $original): Destination
    {
        $current = $this->destinationsFor($message);

        if (count($current) === 1) {
            return $current[0];
        }

        foreach ($current as $destination) {
            if ($destination->channel === $original->channel) {
                return $destination;
            }
        }

        return $original;
    }

    /**
     * Where the message goes, or null when it must not be sent at all
     * (notifications disabled globally or for this event). For an event routed to several
     * channels this is the first of them; destinationsFor() gives them all.
     */
    public function destinationFor(OpsMessage $message): ?Destination
    {
        return $this->destinationsFor($message)[0] ?? null;
    }

    /**
     * Every destination the message goes to, one per channel. In this order:
     *
     * 1. The message's own channel (OpsMessage::channel()): that channel alone.
     * 2. The rule's `channels` list: each listed channel once. One that is not defined, whose
     *    driver is unknown or that is not configured is left out. The topic (the message's, else
     *    the rule's) goes to the Telegram channels only.
     * 3. The rule's `channel`, else the default channel.
     *
     * Empty when the message must not be sent at all (notifications disabled globally or for
     * this event), or when none of the listed channels can be used.
     *
     * @return list<Destination>
     */
    public function destinationsFor(OpsMessage $message): array
    {
        return $this->resolveDestinations($message, warn: false);
    }

    /**
     * @param  bool  $warn  Log a warning for each listed channel that is left out: when sending,
     *                      not when only asking where a message would go.
     * @param  list<string>  $skipped  Filled with the names of the listed channels left out.
     * @return list<Destination>
     */
    private function resolveDestinations(OpsMessage $message, bool $warn, array &$skipped = []): array
    {
        $skipped = [];

        if (! $this->isEnabled()) {
            return [];
        }

        $rule = RoutingRules::ruleFor((array) config('ops-notify.events', []), $message->event);

        if (! RoutingRules::sends($rule)) {
            return [];
        }

        $topic = $message->topic ?? $rule['topic'] ?? null;
        $topic = filled($topic) ? (string) $topic : null;
        $listed = $message->channel === null ? RoutingRules::listedChannels($rule) : [];

        if ($listed === []) {
            return [new Destination(
                channel: $message->channel ?? $rule['channel'] ?? $this->channels->defaultChannel(),
                topic: $topic,
            )];
        }

        $destinations = [];

        foreach ($listed as $name) {
            try {
                $channel = $this->channels->channel($name);
                $reason = $channel->isConfigured() ? null : 'the channel is not configured.';
            } catch (Throwable $e) {
                $reason = $e->getMessage();
            }

            if ($reason !== null) {
                $skipped[] = $name;

                if ($warn) {
                    Log::warning('[ops-notify] Skipped channel "'.$name.'" for "'.$message->event.'": '.$reason);
                }

                continue;
            }

            // A topic is a Telegram forum thread: it means nothing to the other drivers.
            $destinations[] = new Destination($name, $channel instanceof TelegramChannel ? $topic : null);
        }

        return $destinations;
    }

    /**
     * One destination's share of send(): held back by the burst guard, or logged and queued.
     * Never throws, so the next destination still gets its turn.
     *
     * @param  string|null  $sendId  sendId() of the send this destination is one of.
     */
    private function sendThrough(OpsMessage $message, Destination $destination, ?string $sendId = null): ?OpsNotifyLog
    {
        $log = null;

        try {
            if ($this->heldBack($message, $destination, $log, $sendId)) {
                return $log;
            }

            $log = $this->createLog($message, $destination, sendId: $sendId);

            // On the sync queue a failed delivery throws right here; the job has already marked
            // the row failed, so the caller still gets it back.
            $this->dispatch($message, $destination, $log);
        } catch (Throwable $e) {
            Log::warning('[ops-notify] Could not send "'.$message->event.'": '.$e->getMessage());
        }

        return $log;
    }

    /**
     * @param  list<Destination>  $destinations
     * @param  list<string>  $skipped  Listed channels that were left out as unusable.
     *
     * @throws MessageSkipped when there is no destination.
     * @throws Throwable the first failure, once every destination was tried.
     */
    private function deliverNow(OpsMessage $message, array $destinations, array $skipped = []): ?OpsNotifyLog
    {
        if ($destinations === []) {
            throw $skipped === [] ? MessageSkipped::for($message->event) : MessageSkipped::channelsUnusable($message->event, $skipped);
        }

        $logs = [];
        $failure = null;
        $sendId = $this->sendId($destinations);

        foreach ($destinations as $destination) {
            $log = null;

            try {
                $logs[] = $log = $this->createLog($message, $destination, sendId: $sendId);
                $this->deliver($message, $destination, $log);
            } catch (Throwable $e) {
                $failure ??= $e;

                // The row is bookkeeping: failing to update it must neither stop the remaining
                // channels nor replace the delivery error that is thrown below.
                try {
                    $this->markFailed($log, $e->getMessage());
                } catch (Throwable $markError) {
                    Log::warning('[ops-notify] Could not mark the log row of "'.$message->event.'" on "'.$destination->channel.'" as failed: '.$markError->getMessage());
                }
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        return $logs[0];
    }

    /** @internal Called by the queued job and sendNow(). */
    public function deliver(OpsMessage $message, Destination $destination, ?OpsNotifyLog $log): void
    {
        try {
            // Rendering adds package text ("and N more fields"): use the chat's language, not
            // whatever locale this worker or request happens to run in.
            $externalId = $this->inMessageLocale(
                fn (): string => $this->channels->channel($destination->channel)->send($message, $destination),
            );
        } catch (ChannelException $e) {
            $log?->increment('attempts', 1, ['error' => $e->getMessage()]);

            throw $e;
        }

        $log?->increment('attempts', 1, [
            'status' => DeliveryStatus::Sent,
            'external_id' => $externalId,
            'sent_at' => now(),
            'error' => null,
        ]);
    }

    /** @internal */
    public function markFailed(?OpsNotifyLog $log, string $error): void
    {
        $log?->update(['status' => DeliveryStatus::Failed, 'error' => $error]);
    }

    /**
     * During a burst, logs the message as Suppressed instead of sending it, and schedules the
     * digest for the end of the window. Not on the sync queue, which cannot delay the digest.
     */
    private function heldBack(OpsMessage $message, Destination $destination, ?OpsNotifyLog &$log, ?string $sendId = null): bool
    {
        $guard = app(BurstGuard::class);

        if (! $guard->enabled() || app(QueueStatus::class)->isSync()) {
            return false;
        }

        // Bell notifications without a title rule all share the default event name, so a build
        // notification and a new comment would count as one burst. Count those per title.
        $perTitle = $message->event === config('ops-notify.forward_database_notifications.default_event') && filled($message->title);
        $eventKey = $perTitle ? $message->event.'|'.$message->title : $message->event;
        // One event sent to different chats/topics must not share a counter, nor one digest: a
        // quiet destination would be suppressed by a noisy one and the digest go to the wrong chat.
        $key = $destination->channel.'|'.($destination->topic ?? '').'|'.$eventKey;

        try {
            $burst = $guard->hit($key);
        } catch (Throwable $e) {
            // The guard lives in the cache. With the cache down, send rather than lose the message:
            // it may well be the alert about that outage.
            Log::warning('[ops-notify] Burst guard unavailable, sending "'.$message->event.'" anyway: '.$e->getMessage());

            return false;
        }

        if (! $burst['over']) {
            return false;
        }

        try {
            // Schedule before logging the suppressed row: a DB hiccup on the log must not cost
            // the digest, or messages #12..N would be held silently with no summary ever sent.
            // Checked again after the dispatch: a slow one near the window's end could otherwise
            // count this message after the digest has read the count.
            if (! $this->digestQueued($message, $destination, $key, $burst, $perTitle, $guard) || ! $guard->canHold($burst['started_at'])) {
                return false;
            }

            $guard->countHeld($key, $burst['started_at']);
        } catch (Throwable $e) {
            Log::warning('[ops-notify] Could not hold "'.$message->event.'" behind a burst digest, sending it: '.$e->getMessage());

            // Without a digest a held message would vanish silently: send it. The next message
            // over the limit tries to queue the digest again.
            return false;
        }

        $log = $this->createLog($message, $destination, DeliveryStatus::Suppressed, sendId: $sendId);

        return true;
    }

    /**
     * Whether the window's digest is on the queue, queuing it when no other message has claimed
     * that yet. False while another message is still queuing it (or its claim is stale): this
     * message then goes out rather than wait behind a digest that may never come.
     *
     * @param  array{over: bool, started_at: int, ends_at: Carbon}  $burst
     */
    private function digestQueued(OpsMessage $message, Destination $destination, string $key, array $burst, bool $perTitle, BurstGuard $guard): bool
    {
        if (! $guard->claimDigest($key, $burst['started_at'])) {
            return $guard->isDigestScheduled($key, $burst['started_at']);
        }

        try {
            $this->route(
                SendBurstDigest::dispatch($message->event, $destination, $message->level, $burst['started_at'], $key, $perTitle ? $message->title : null)
                    ->delay($burst['ends_at'])
            );
        } catch (Throwable $e) {
            try {
                $guard->releaseDigest($key, $burst['started_at']);
            } catch (Throwable) {
                // The cache is failing too: the short claim expires on its own.
            }

            throw $e;
        }

        try {
            $guard->digestScheduled($key, $burst['started_at']);
        } catch (Throwable) {
            // The digest is queued, but other messages cannot tell: they go out until the claim
            // expires. A second digest for the window then finds the count already cleared.
        }

        return true;
    }

    private function dispatch(OpsMessage $message, Destination $destination, ?OpsNotifyLog $log): void
    {
        $this->route(SendOpsMessage::dispatch($message, $destination, $log));
    }

    /** The connection and queue every ops job is dispatched on, in one place. */
    private function route(PendingDispatch $dispatch): PendingDispatch
    {
        return $dispatch
            ->onConnection(config('ops-notify.queue.connection'))
            ->onQueue(config('ops-notify.queue.name'));
    }

    /**
     * The id the log rows of one send share, so a message that went to several channels is
     * counted once (SeenEvents). Null for a single destination: its one row needs none.
     *
     * @param  list<Destination>  $destinations
     */
    private function sendId(array $destinations): ?string
    {
        return count($destinations) > 1 ? (string) Str::ulid() : null;
    }

    /**
     * @param  string|null  $sendId  sendId(). Left out while the table has no such column yet.
     */
    private function createLog(OpsMessage $message, Destination $destination, DeliveryStatus $status = DeliveryStatus::Queued, bool $digest = false, ?string $sendId = null): ?OpsNotifyLog
    {
        if (! config('ops-notify.log.enabled')) {
            return null;
        }

        $row = [
            'channel' => $destination->channel,
            'topic' => $destination->topic,
            'event' => Str::limit($message->event, OpsNotifyLog::EVENT_LENGTH, ''),
            'level' => $message->level,
            'title' => filled($message->title) ? Str::limit($message->title, OpsNotifyLog::TITLE_LENGTH, OpsNotifyLog::TITLE_END) : null,
            // TEXT holds 64 KB; a stack trace could overflow it and fail the whole send.
            'body' => Str::limit($message->body(), 10000) ?: null,
            'payload' => $message->toArray() + ($digest ? [OpsNotifyLog::DIGEST => true] : []),
            'status' => $status,
        ];

        if ($sendId === null || $this->logHasSendId() !== true) {
            return OpsNotifyLog::query()->create($row);
        }

        try {
            return $this->insertInSavepoint($row + ['send_id' => $sendId]);
        } catch (Throwable $e) {
            // The column may have gone since it was last checked (a migration rolled back under
            // a running worker). Only then is the row written again: with the column in place
            // the failure has another cause, and outside a transaction the row may even exist
            // already. The same goes when the check itself fails: a second insert could then
            // be a second row.
            $this->hasSendId = null;

            if ($this->logHasSendId() !== false) {
                throw $e;
            }

            return OpsNotifyLog::query()->create($row);
        }
    }

    /**
     * Inserts a log row, inside a transaction of the app's own in a savepoint: without one, a
     * failed insert aborts that whole transaction on PostgreSQL, and neither the column check
     * nor a second insert could follow. Two cheap statements more, and only for a message sent
     * to several channels from inside a transaction.
     *
     * The savepoint is the package's own, not a nested Connection::transaction(): that would
     * fire the app's transaction events for every row, never release the savepoint, and leave
     * the connection's transaction level one too high if the rollback to it failed.
     *
     * @param  array<string, mixed>  $row
     *
     * @throws Throwable the failure of the insert itself, never that of the savepoint.
     */
    private function insertInSavepoint(array $row): OpsNotifyLog
    {
        $connection = (new OpsNotifyLog)->getConnection();
        $grammar = $connection->getQueryGrammar();

        if ($connection->transactionLevel() === 0 || ! $grammar->supportsSavepoints()) {
            return OpsNotifyLog::query()->create($row);
        }

        try {
            $pdo = $connection->getPdo();
            $pdo->exec($grammar->compileSavepoint(self::LOG_SAVEPOINT));
        } catch (Throwable) {
            // No savepoint, e.g. no transaction is really open on PostgreSQL: insert without.
            return OpsNotifyLog::query()->create($row);
        }

        // SQL Server has no statement to release a savepoint, and does not need one.
        $release = $connection->getDriverName() === 'sqlsrv' ? null : 'RELEASE SAVEPOINT '.self::LOG_SAVEPOINT;

        try {
            $log = OpsNotifyLog::query()->create($row);
        } catch (Throwable $e) {
            try {
                $pdo->exec($grammar->compileSavepointRollBack(self::LOG_SAVEPOINT));
                $release === null || $pdo->exec($release);
            } catch (Throwable) {
                // The savepoint is gone (a commit in between): the insert's error is the one to report.
            }

            throw $e;
        }

        try {
            $release === null || $pdo->exec($release);
        } catch (Throwable) {
            // The savepoint is gone, the row is written.
        }

        return $log;
    }

    /**
     * Whether the log table has the `send_id` column. An app that runs the migrations itself
     * (ops-notify.run_migrations) may not have it yet: its rows are then written without the id
     * rather than not at all. Asked before the insert instead of after a failed one, which
     * would abort a transaction of the app's own on PostgreSQL.
     *
     * The answer is kept for the life of this instance; a "no" is checked again after a few
     * minutes, so a worker picks the column up without a restart and warns only that often.
     *
     * @return bool|null Null when the table could not be asked. Not kept: the next row asks again.
     */
    private function logHasSendId(): ?bool
    {
        if ($this->hasSendId === true) {
            return true;
        }

        if ($this->hasSendId === false && now()->getTimestamp() - $this->sendIdCheckedAt < self::SEND_ID_RECHECK_SECONDS) {
            return false;
        }

        try {
            $log = new OpsNotifyLog;
            $this->hasSendId = $log->getConnection()->getSchemaBuilder()->hasColumn($log->getTable(), 'send_id');
        } catch (Throwable) {
            // Unknown: leave the id out of this row and ask again for the next one.
            return null;
        }

        $this->sendIdCheckedAt = now()->getTimestamp();

        if (! $this->hasSendId) {
            Log::warning('[ops-notify] The '.$log->getTable().' table has no send_id column, so a message sent to several channels is counted once per channel in Settings. Run the package migrations.');
        }

        return $this->hasSendId;
    }
}
