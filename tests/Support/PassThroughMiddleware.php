<?php

namespace Ingenius\Influencers\Tests\Support;

use Closure;

class PassThroughMiddleware
{
    public function handle($request, Closure $next, ...$args)
    {
        return $next($request);
    }
}
