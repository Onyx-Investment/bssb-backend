<?php

namespace App\Http\Controllers\Api\Admin\Assisted;

use App\Http\Controllers\Api\Student\ApplicationController as StudentApplicationController;
use App\Models\GuardianConsent;
use App\Support\Audit;
use App\Support\Normalizer;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * An officer fills the application for a student who is present at a verification centre,
 * typically someone on the imported register. Same rules and steps as the student portal.
 */
class ApplicationController extends StudentApplicationController
{
    use ResolvesStudent;

    public function show(Request $r)
    {
        $data = parent::show($r);
        $s = $this->student($r);
        $app = $this->draft($r, $s);
        $data['assisted'] = [
            'channel' => $app->channel,
            'assisted_by' => $app->assistedBy?->name,
            'has_account' => (bool) $s->user_id,
            'phone_editable' => ! $s->user_id,
        ];

        return $data;
    }

    /** Guardian is at the centre: the officer records consent after seeing the signed form. */
    public function consentAttest(Request $r)
    {
        [$s, $app] = $this->editable($r);
        $data = $r->validate([
            'guardian_name' => 'required|string|max:120',
            'relationship' => 'required|in:father,mother,guardian,sibling,other',
            'phone' => 'required|string',
            'guardian_present' => 'accepted',
        ]);
        $phone = Normalizer::phone($data['phone']);
        if (! $phone) {
            throw ValidationException::withMessages(['phone' => 'Enter a valid Nigerian mobile number.']);
        }
        if (! $s->documents()->whereHas('type', fn ($q) => $q->where('code', 'GUARDIAN_CONSENT_FORM'))->exists()) {
            throw ValidationException::withMessages(['guardian_present' => 'Upload the signed parent/guardian consent form first.']);
        }
        $consent = GuardianConsent::create([
            'student_id' => $s->id,
            'guardian_name' => Normalizer::name($data['guardian_name']),
            'relationship' => $data['relationship'],
            'phone' => $phone,
            'scope' => ['photo', 'biometrics', 'data'],
            'otp_verified_at' => now(),
            'attested_by' => $r->user()->id,
        ]);
        $app->markStep('consent');
        Audit::log('consent.attested', $consent);

        return $this->show($r);
    }

    public function submit(Request $r)
    {
        $r->validate(['student_present' => 'accepted']);

        return parent::submit($r);
    }
}
