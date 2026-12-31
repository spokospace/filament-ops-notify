<?php

namespace Spokospace\OpsNotify\Support;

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
        // Only the limiter's cache calls are guarded. Anything else that throws (the job itself, a
        // bug in this class) must reach the queue instead of passing for a cache outage.
        foreach ($limits as $limit) {
            try {
                $tooMany = $this->limiter->tooManyAttempts($limit->key, $limit->maxAttempts);
            } catch (Throwable $e) {
                return $this->sendUnthrottled($job, $next, $e);
            }

            if (! $tooMany) {
                continue;
            }

            if (! $this->shouldRelease) {
                return false;
            }

            // The property only exists from laravel/framework 12.13; reading it through ?? is safe before that.
            $releaseAfter = $this->releaseAfter ?? null;

            if (! $releaseAfter) {
                try {
                    $releaseAfter = $this->getTimeUntilNextRetry($limit->key);
                } catch (Throwable $e) {
                    return $this->sendUnthrottled($job, $next, $e);
                }
            }

            return $job->release($releaseAfter);
        }

        try {
            foreach ($limits as $limit) {
                $this->limiter->hit($limit->key, $limit->decaySeconds);
            }
        } catch (Throwable $e) {
            return $this->sendUnthrottled($job, $next, $e);
        }

        return $next($job);
    }

    /**
     * @param  mixed  $job
     * @param  callable  $next
     * @return mixed
     */
    private function sendUnthrottled($job, $next, Throwable $e)
    {
        Log::warning('[ops-notify] Rate limiter unavailable, sending without throttling: '.$e->getMessage());

        return $next($job);
    }
}
