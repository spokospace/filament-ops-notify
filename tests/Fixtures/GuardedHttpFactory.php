<?php

namespace Spokospace\OpsNotify\Tests\Fixtures;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;

/**
 * An HTTP client that remembers every request no fake answered.
 *
 * Http::preventStrayRequests() alone is not enough here: the package deliberately contains
 * delivery failures, so the StrayRequestException would be swallowed and the test would still pass.
 * The base TestCase reads {@see self::$stray} after each test and fails it when anything is listed.
 */
class GuardedHttpFactory extends Factory
{
    /** @var list<string> URL of each unfaked request, in the order they were attempted. */
    public array $stray = [];

    protected function newPendingRequest()
    {
        $request = new class($this, $this->globalMiddleware) extends PendingRequest
        {
            /**
             * Laravel asks this only once every fake has passed on the request, right before it
             * throws the StrayRequestException, which makes it the one place a stray call shows.
             */
            public function isAllowedRequestUrl($url)
            {
                $allowed = parent::isAllowedRequestUrl($url);

                if (! $allowed && $this->factory instanceof GuardedHttpFactory) {
                    $this->factory->stray[] = $url;
                }

                return $allowed;
            }
        };

        return $request->withOptions(value($this->globalOptions));
    }
}
