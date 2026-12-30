<?php

namespace Spokospace\OpsNotify\Exceptions;

use RuntimeException;

/**
 * Thrown by sendNow() when the message goes nowhere: notifications are disabled globally or for
 * its event, or none of the channels its rule lists can be used.
 */
class MessageSkipped extends RuntimeException
{
    public static function for(string $event): self
    {
        return new self("Notifications are disabled globally or for the [{$event}] event.");
    }

    /**
     * Every channel the event's rule lists was left out: not defined, unknown driver or not configured.
     *
     * @param  list<string>  $channels
     */
    public static function channelsUnusable(string $event, array $channels): self
    {
        $names = implode(', ', $channels);

        return new self(count($channels) === 1
            ? "The only channel listed for the [{$event}] event cannot be used: {$names}. It is not defined or not configured."
            : "None of the channels listed for the [{$event}] event can be used: {$names}. They are not defined or not configured.");
    }
}
