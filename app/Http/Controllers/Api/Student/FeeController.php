<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Services\PortalFeeService;
use Illuminate\Http\Request;

/** The student's portal access fee: what is owed, start a Paystack checkout, confirm on return. */
class FeeController extends Controller
{
    public function __construct(private PortalFeeService $fees) {}

    public function show(Request $r)
    {
        return $this->fees->status($r->user()->student);
    }

    public function pay(Request $r)
    {
        return $this->fees->initialize($r->user()->student);
    }

    public function verify(Request $r)
    {
        $data = $r->validate(['reference' => 'required|string|max:60']);
        $s = $r->user()->student;
        $fee = $this->fees->verify($data['reference'], $s);

        return ['status' => $fee->status, 'message' => match ($fee->status) {
            'paid' => 'Payment received. Thank you.',
            'failed' => 'The payment did not go through'.($fee->gateway_response ? ": {$fee->gateway_response}" : '').'. You can try again.',
            default => 'Paystack has not confirmed the payment yet. This page will check again.',
        }] + $this->fees->status($s);
    }
}
