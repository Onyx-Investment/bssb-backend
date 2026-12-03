<?php

namespace App\Http\Middleware;

use App\Services\PortalFeeService;
use Closure;
use Illuminate\Http\Request;

/** When the portal access fee is switched on, the student portal is closed until the fee for this session is paid (or waived). */
class EnsurePortalFeePaid
{
    public function __construct(private PortalFeeService $fees) {}

    public function handle(Request $request, Closure $next)
    {
        $student = $request->user()?->student;
        if ($student && $this->fees->required($student)) {
            return response()->json(['message' => 'Pay the portal access fee to continue.', 'code' => 'fee_required', 'fee' => $this->fees->status($student)], 402);
        }

        return $next($request);
    }
}
