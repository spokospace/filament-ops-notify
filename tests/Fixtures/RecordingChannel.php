<?php

namespace Spokospace\OpsNotify\Tests\Fixtures;

use Spokospace\OpsNotify\Contracts\Channel;
use Spokospace\OpsNotify\Exceptions\ChannelException;
use Spokospace\OpsNotify\OpsMessage;
use Spokospace\OpsNotify\Support\Destination;

/**
 * A non-Telegram driver that remembers what it was asked to send. Its channel config decides how
 * it behaves: 'fail' => true rejects every message, 'configured' => false reports no credentials.
 */
class RecordingChannel implements Channel
{
    /** @var list<array{channel: string, topic: ?string, event: string}> */
    public static array $sent = [];

    /** @param  array<string, mixed>  $config */
    public function __construct(private readonly array $config) {}

    public function send(OpsMessage $message, Destination $destination): string
    {
        if ($this->config['fail'] ?? false) {
            throw new ChannelException('Recording channel is down.');
        }

        self::$sent[] = ['channel' => $destination->channel, 'topic' => $destination->topic, 'event' => $message->event];

        return 'rec-'.count(self::$sent);
    }

    public function isConfigured(): bool
    {
        return (bool) ($this->config['configured'] ?? true);
    }
}
