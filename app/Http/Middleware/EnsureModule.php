<?php

namespace App\Http\Middleware;

use App\Support\Modules;
use Closure;
use Illuminate\Http\Request;

/** Routes of a switched-off module answer 404, as if they did not exist. */
class EnsureModule
{
    public function handle(Request $request, Closure $next, string $module)
    {
        $on = match ($module) {
            'secondary' => Modules::secondary(),
            default => true,
        };
        abort_unless($on, 404, 'This part of the system is switched off.');

        return $next($request);
    }
}
