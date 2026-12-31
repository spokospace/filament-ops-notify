<?php

namespace Spokospace\OpsNotify\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Spokospace\OpsNotify\Enums\DeliveryStatus;
use Spokospace\OpsNotify\Enums\SeenEventStatus;
use Spokospace\OpsNotify\Models\OpsNotifyLog;
use Throwable;

/**
 * Event names and bell notification titles from the message history, so Settings can suggest
 * what routing and title rules can match instead of making people look them up in the code.
 */
final class SeenEvents
{
    /** Suggestions offered in one field. */
    public const SUGGESTED = 30;

    /** Event names read. The seen line has to reach rare events too, not just the top ones. */
    public const EVENT_LIMIT = 200;

    /** Titles read: room for the ones a rule already matches, which are not suggested. */
    private const TITLE_LIMIT = self::SUGGESTED * 2;

    /** The form is rebuilt on every Livewire request while Settings is open. */
    private const CACHE_SECONDS = 300;

    /** A failed read is retried sooner, but not on every request. */
    private const FAILED_CACHE_SECONDS = 60;

    /**
     * Messages in a group of log rows. A message sent to several channels has one row per
     * channel, all with one `send_id`: those count once. A row without an id (one destination,
     * or older than the column) is a message of its own. Fast only while the rows come from an
     * index in the order of the grouping, as the event counts do; see read() for titles.
     */
    private const MESSAGES = 'count(distinct send_id) + sum(case when send_id is null then 1 else 0 end)';

    /** Days of history to read: 30, or fewer when the log is pruned sooner. */
    public static function days(): int
    {
        return max(1, min(30, (int) config('ops-notify.log.prune_after_days', 30)));
    }

    /** Start of the history that is read. */
    public static function since(): Carbon
    {
        return now()->subDays(self::days());
    }

    /**
     * Messages per event in the last days(), most frequent first. Messages held back during a
     * burst are not counted: one digest stands for them.
     *
     * @return array<string, int> Event name => messages.
     */
    public static function counts(): array
    {
        return self::frequent('event', self::EVENT_LIMIT);
    }

    /**
     * The most frequent events of counts(), the ones offered as suggestions.
     *
     * @param  array<string, int>  $counts
     * @return array<string, int>
     */
    public static function suggested(array $counts): array
    {
        return array_slice($counts, 0, self::SUGGESTED, true);
    }

    /** The log keeps the first 120 characters of an event name: this one may be longer. */
    public static function isTruncated(string $event): bool
    {
        return mb_strwidth($event) >= OpsNotifyLog::EVENT_LENGTH;
    }

    /**
     * Titles of bell notifications that no current title rule matches, most frequent first.
     * Unmatched titles are sent as `default_event` (see TitleRules). A title the log cut short
     * is offered as a pattern: "Its first 250 characters*".
     *
     * @return list<string>
     */
    public static function titles(): array
    {
        $config = (array) config('ops-notify.forward_database_notifications', []);

        if (($default = TitleRules::defaultEvent($config)) === null) {
            return [];
        }

        $map = (array) ($config['map'] ?? []);

        return array_values(collect(self::frequent('title', self::TITLE_LIMIT, $default))
            ->keys()
            ->map(function (string|int $title) use ($map): ?string {
                $title = (string) $title;
                $truncated = mb_strwidth($title) > OpsNotifyLog::TITLE_LENGTH && str_ends_with($title, OpsNotifyLog::TITLE_END);
                $text = $truncated ? Str::beforeLast($title, OpsNotifyLog::TITLE_END) : $title;

                // History from before a rule was added still carries the default event. The log
                // already holds the plain title, the form TitleRules::ruleFor() also tries.
                if (PatternMap::firstKey($map, $text) !== null) {
                    return null;
                }

                return $truncated ? $text.'*' : $text;
            })
            ->filter()
            ->unique()
            ->take(self::SUGGESTED)
            ->all());
    }

    /**
     * Each event, followed by the wildcard form of each of its prefixes:
     * inquiry.created → inquiry.created, inquiry.*. An event the log cut short is offered only
     * as "its first 120 characters*", since the full name is not known.
     *
     * @param  array<array-key, int>  $counts
     * @return list<string>
     */
    public static function patterns(array $counts): array
    {
        $patterns = [];

        foreach (array_keys($counts) as $event) {
            $event = (string) $event;
            array_push($patterns, self::namePattern($event), ...self::prefixPatterns($event));
        }

        return array_values(array_unique($patterns));
    }

    /**
     * The pattern a new routing rule for this event starts with: the wildcard form of its
     * nearest prefix (inquiry.created → inquiry.*, the first prefix patterns() offers), or the
     * name pattern when it has no prefix or the log cut it short.
     */
    public static function rulePattern(string $event): string
    {
        return self::isTruncated($event) ? self::namePattern($event) : (self::prefixPatterns($event)[0] ?? $event);
    }

    /**
     * The routing rule a logged event falls under, as RoutingRules::ruleFor() finds it. For a
     * name the log cut short, also a rule that may match the full name: its pattern starts with
     * the part that was kept.
     *
     * @param  array<array-key, mixed>  $rules  Pattern => rule.
     */
    public static function ruleKey(array $rules, string $event): ?string
    {
        return self::isTruncated($event) ? PatternMap::firstKeyForStart($rules, $event) : PatternMap::firstKey($rules, $event);
    }

    /**
     * @param  array<array-key, mixed>  $rules  Pattern => rule.
     * @return array<string, mixed> ruleKey()'s rule, [] when none.
     */
    public static function ruleFor(array $rules, string $event): array
    {
        $key = self::ruleKey($rules, $event);

        return $key === null ? [] : (array) $rules[$key];
    }

    /**
     * What the routing rules do with a logged event.
     *
     * @param  array<string, mixed>  $rule  ruleFor()
     */
    public static function status(array $rule, string $event): SeenEventStatus
    {
        return match (true) {
            $rule === [] && self::isTruncated($event) => SeenEventStatus::Unknown,
            ! RoutingRules::sends($rule) => SeenEventStatus::Disabled,
            blank($rule['topic'] ?? null) => SeenEventStatus::NoTopic,
            default => SeenEventStatus::Routed,
        };
    }

    /** The event name as a pattern: "its first 120 characters*" when the log cut it short. */
    private static function namePattern(string $event): string
    {
        return self::isTruncated($event) ? $event.'*' : $event;
    }

    /**
     * The wildcard form of each prefix, nearest first: site.build.failed → site.build.*, site.*.
     *
     * @return list<string>
     */
    private static function prefixPatterns(string $event): array
    {
        $patterns = [];

        for ($prefix = $event; str_contains($prefix, '.');) {
            $prefix = Str::beforeLast($prefix, '.');
            $patterns[] = $prefix.'.*';
        }

        return $patterns;
    }

    /**
     * Counts of one column's values without held-back burst messages; for one event, also
     * without burst digests, whose titles are not notification titles. Settings must open even
     * when the history table is missing or unreadable, or the cache is down, so a failed read
     * suggests nothing.
     *
     * @return array<string, int>
     */
    private static function frequent(string $column, int $limit, ?string $event = null): array
    {
        $days = self::days();
        $key = "ops-notify:seen:{$column}:{$event}:{$days}";

        try {
            if (is_array($cached = Cache::get($key))) {
                return $cached;
            }
        } catch (Throwable) {
            // No cache: read the log.
        }

        $ttl = self::CACHE_SECONDS;

        try {
            $values = self::read($column, $limit, $event, self::hasSendId());
        } catch (Throwable $e) {
            Log::warning('[ops-notify] Could not read recent events for Settings: '.$e->getMessage());
            [$values, $ttl] = [[], self::FAILED_CACHE_SECONDS];
        }

        try {
            Cache::put($key, $values, $ttl);
        } catch (Throwable) {
            // Uncached: read again next time.
        }

        return $values;
    }

    /**
     * False in an app that runs the migrations itself (ops-notify.run_migrations) and has not
     * run the one that adds `send_id`. Rows are then counted instead of messages: the same
     * number, except for a message sent to several channels. Asked first, not found out from a
     * failed count, which would abort an open transaction on PostgreSQL.
     */
    private static function hasSendId(): bool
    {
        $log = new OpsNotifyLog;

        $schema = $log->getConnection()->getSchemaBuilder();

        if ($schema->hasColumn($log->getTable(), 'send_id')) {
            return true;
        }

        // Without the table there is no column to add: the read that follows fails and says so.
        if (! $schema->hasTable($log->getTable())) {
            return false;
        }

        Log::warning('[ops-notify] The '.$log->getTable().' table has no send_id column, so Settings counts a message sent to several channels once per channel. Run the package migrations.');

        return false;
    }

    /**
     * @param  bool  $bySend  Count messages, not rows: the table has the `send_id` column.
     * @return array<string, int>
     */
    private static function read(string $column, int $limit, ?string $event, bool $bySend): array
    {
        $since = self::since();

        // Narrowed by indexed columns only, so the event counts are read from the index alone.
        $rows = fn (): Builder => OpsNotifyLog::query()
            ->where('created_at', '>=', $since)
            ->where('status', '!=', DeliveryStatus::Suppressed)
            ->when($event !== null, fn (Builder $query) => $query->where('event', $event));

        $query = $rows()
            ->whereNotNull($column)
            // Only for one event's titles: reading the payload of every row in the window
            // would give up the index that covers the event counts.
            ->when($event !== null, fn (Builder $query) => $query->whereNull('payload->'.OpsNotifyLog::DIGEST));

        // Titles are not in the index, so every row is read from the table, and a distinct
        // count over rows that wide makes MySQL and MariaDB sort them and read each one again
        // (4 times slower, measured). Counting only the first row of each send is the same
        // number, and that row is found in the index.
        if ($bySend && $event !== null) {
            $first = $rows()->whereNotNull('send_id')->groupBy('send_id')->selectRaw('min(id)');

            $query->where(fn (Builder $query) => $query->whereNull('send_id')->orWhereIn('id', $first));
        }

        return $query
            ->select("{$column} as value")
            ->selectRaw(($bySend && $event === null ? self::MESSAGES : 'count(*)').' as aggregate')
            ->groupBy($column)
            ->orderByDesc('aggregate')
            ->orderBy($column)
            ->limit($limit)
            ->get()
            ->mapWithKeys(fn (OpsNotifyLog $row): array => [(string) $row->getAttribute('value') => (int) $row->getAttribute('aggregate')])
            ->all();
    }
}
