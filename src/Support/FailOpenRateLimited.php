<?php

namespace Spokospace\OpsNotify\Support;

use DateTimeInterface;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Laravel's rate limiting job middleware, failing open: the limiter lives in the cache, and with
 * the cache down every attempt would throw before the job runs, until the message is marked
 * failed. A message sent too fast is better than a lost one (it may well be the alert about that
 * outage), and Telegram's own 429 still slows the job down through its retry_after.
 */
class FailOpenRateLimited extends RateLimited
{
    /**
     * @param  mixed  $job
     * @param  callable  $next
     * @param  array<int, object{key: string, maxAttempts: int, decaySeconds: int}>  $limits
     * @return mixed
     */
    protected function handleJob($job, $next, array $limits)
    {
        try {
            $wait = $this->secondsToWait($limits);
        } catch (Throwable $e) {
            // Only the limiter is guarded: an exception from the job itself must reach the queue.
            Log::warning('[ops-notify] Rate limiter unavailable, sending without throttling: '.$e->getMessage());

            return $next($job);
        }

        if ($wait === null) {
            return $next($job);
        }

        return $this->shouldRelease ? $job->release($wait) : false;
    }

    /**
     * How long the job has to wait (seconds or a time), or null when it may run now (the attempt is then counted).
     *
     * @param  array<int, object{key: string, maxAttempts: int, decaySeconds: int}>  $limits
     */
    private function secondsToWait(array $limits): DateTimeInterface|int|null
    {
        foreach ($limits as $limit) {
            if ($this->limiter->tooManyAttempts($limit->key, $limit->maxAttempts)) {
                return $this->releaseAfter ?: $this->getTimeUntilNextRetry($limit->key);
            }
        }

        foreach ($limits as $limit) {
            $this->limiter->hit($limit->key, $limit->decaySeconds);
        }

        return null;
    }
}
