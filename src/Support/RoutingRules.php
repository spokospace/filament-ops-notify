<?php

namespace Spokospace\OpsNotify\Support;

use Illuminate\Support\Arr;

/**
 * Reads the `events` routing rules. OpsNotifier::destinationsFor() and the Settings form both
 * go through here, so the form describes an event exactly the way it will be routed.
 */
final class RoutingRules
{
    /**
     * The first rule whose pattern matches the event, or [] when none does.
     *
     * @param  array<string, mixed>  $events  Pattern => rule (config('ops-notify.events')).
     * @return array<string, mixed>
     */
    public static function ruleFor(array $events, string $event): array
    {
        $key = PatternMap::firstKey($events, $event);

        return $key === null ? [] : (array) $events[$key];
    }

    /**
     * Only an explicit `false` stops an event; a missing or other value sends it.
     *
     * @param  array<string, mixed>  $rule  From ruleFor().
     */
    public static function sends(array $rule): bool
    {
        return ($rule['enabled'] ?? true) !== false;
    }

    /**
     * The `channels` key alone: the names a rule's `channels` list holds, trimmed, each once, in
     * order; blank and non-string entries are dropped. [] when the rule has no such list or
     * nothing usable in it: its `channel`, else the default channel, then applies. A `channels`
     * list wins over a `channel` in the same rule.
     *
     * This is what decides fan-out (each name is its own delivery, and an unusable one is
     * skipped). Use channels() to ask which channels a rule names at all.
     *
     * Not to be confused with `forward_notifications.channels`, which names Laravel's
     * notification channels (mail, database, ...).
     *
     * @param  array<string, mixed>  $rule  From ruleFor().
     * @return list<string>
     */
    public static function listedChannels(array $rule): array
    {
        $names = [];

        foreach (Arr::wrap($rule['channels'] ?? []) as $name) {
            if (is_string($name) && trim($name) !== '') {
                $names[] = trim($name);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Both keys: every channel a rule names, whichever way: listedChannels(), else its single
     * `channel`. [] when the rule names none and the default channel applies. For describing a
     * rule (the Settings form); routing itself treats the two keys differently, see
     * OpsNotifier::destinationsFor().
     *
     * @param  array<string, mixed>  $rule  From ruleFor().
     * @return list<string>
     */
    public static function channels(array $rule): array
    {
        $listed = self::listedChannels($rule);

        if ($listed !== [] || blank($rule['channel'] ?? null)) {
            return $listed;
        }

        return [(string) $rule['channel']];
    }
}
