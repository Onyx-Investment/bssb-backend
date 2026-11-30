<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureStudent
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        abort_unless($user && $user->type === 'student' && $user->is_active && $user->student, 403, 'Student account required.');

        return $next($request);
    }
}
