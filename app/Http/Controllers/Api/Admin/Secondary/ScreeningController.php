<?php

namespace App\Http\Controllers\Api\Admin\Secondary;

use App\Http\Controllers\Controller;
use App\Models\SecondaryPupil;
use App\Models\SecondaryPupilDocument;
use App\Services\SecondaryScreeningService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/** Screening desk for secondary school students: find the student, live photo, fingerprints. */
class ScreeningController extends Controller
{
    public function __construct(private SecondaryScreeningService $screening) {}

    private function scoped(Request $r)
    {
        $lgas = $r->user()->scopedLgaIds();

        return SecondaryPupil::query()->when($lgas !== null, fn ($q) => $q->whereIn('lga_id', $lgas));
    }

    private function row(SecondaryPupil $p): array
    {
        return $p->only(['id', 'reference', 'full_name', 'class_level', 'status']) + [
            'school' => $p->school?->name, 'lga' => $p->lga?->name,
            'screening' => $p->screening?->status ?? 'not_started',
            'screening_done' => (bool) $p->screening?->complete(),
        ];
    }

    /** Students still to be screened (enrolled, not yet approved), oldest first; or a search across all. */
    public function index(Request $r)
    {
        $q = $this->scoped($r)->with(['school:id,name', 'lga:id,name', 'screening']);
        if ($r->filled('q')) {
            $q->search($r->q)->whereIn('status', ['nominated', 'approved', 'rejected']);
        } else {
            $q->where('status', 'nominated')->where(fn ($w) => $w->doesntHave('screening')->orWhereHas('screening', fn ($s) => $s->whereNotIn('status', ['enrolled', 'enrolled_with_exception'])));
        }

        return $q->oldest()->limit(50)->get()->map(fn ($p) => $this->row($p));
    }

    public function show(Request $r, SecondaryPupil $pupil)
    {
        $this->authorizeLga($r, $pupil);
        Audit::access('secondary_pupil', $pupil->id, 'screening_desk');
        $pupil->load(['school:id,name', 'lga:id,name', 'screening.fingerprints:id,secondary_screening_id,finger,quality', 'documents']);
        $passport = $pupil->documents->firstWhere('kind', 'passport');
        $s = $pupil->screening;

        return [
            'student' => $this->row($pupil) + $pupil->only(['gender', 'date_of_birth', 'guardian_name', 'guardian_phone']),
            'passport_url' => $passport ? \App\Support\FileUrl::temporary('files.pupil_document', now()->addMinutes(15), ['document' => $passport->id]) : null,
            'screening' => $s ? $s->only(['status', 'photo_band', 'liveness_passed', 'photo_match_score', 'photo_taken_at', 'enrolled_at', 'exceptions', 'dedup_result', 'duplicate_note'])
                + ['fingers' => $s->fingerprints->map->only(['finger', 'quality']),
                    'photo_url' => $s->photo_path ? \App\Support\FileUrl::temporary('files.secondary_screening', now()->addMinutes(15), ['pupil' => $pupil->id]) : null] : null,
            'required_fingers' => config('bsguss.fingerprint.required_fingers'),
            'min_quality' => config('bsguss.fingerprint.min_quality'),
        ];
    }

    private function authorizeLga(Request $r, SecondaryPupil $pupil): void
    {
        $lgas = $r->user()->scopedLgaIds();
        abort_if($lgas !== null && ! in_array($pupil->lga_id, $lgas, true), 403, 'This student is outside your LGA.');
        abort_if($pupil->status === 'withdrawn', 422, 'This student has been withdrawn.');
    }

    public function photoSession(Request $r, SecondaryPupil $pupil)
    {
        $this->authorizeLga($r, $pupil);

        return $this->screening->startPhoto($pupil);
    }

    public function photo(Request $r, SecondaryPupil $pupil)
    {
        $this->authorizeLga($r, $pupil);
        $r->validate(['token' => 'required|string', 'image' => 'required|string', 'frames' => 'array|max:6', 'signals' => 'required|array']);
        $centre = $r->user()->scopes()->whereNotNull('verification_centre_id')->value('verification_centre_id');
        $s = $this->screening->capturePhoto($pupil, $r->token, $r->image, $r->input('frames', []), $r->input('signals'), $r->user(), $centre);

        return $s->only(['status', 'photo_band', 'liveness_passed', 'photo_match_score']);
    }

    public function fingerprints(Request $r, SecondaryPupil $pupil)
    {
        $this->authorizeLga($r, $pupil);
        $data = $r->validate([
            'fingers' => 'array',
            'fingers.*.finger' => 'required|in:L_THUMB,L_INDEX,L_MIDDLE,L_RING,L_LITTLE,R_THUMB,R_INDEX,R_MIDDLE,R_RING,R_LITTLE',
            'fingers.*.template' => 'required|string|max:200000',
            'fingers.*.template_2' => 'nullable|string|max:200000', // second scan of the same finger
            'fingers.*.quality' => 'required|integer|min:0|max:100',
            'fingers.*.scanner_model' => 'nullable|string|max:60',
            'fingers.*.scanner_serial' => 'nullable|string|max:60',
            'exceptions' => 'array',
            'exceptions.*.finger' => 'required|string',
            'exceptions.*.reason' => 'required|in:amputated,injured,unreadable,other',
            'exceptions.*.note' => 'nullable|string|max:500',
        ]);
        $s = $this->screening->enrol($pupil, $data['fingers'] ?? [], $data['exceptions'] ?? [], $r->user());

        return $s->only(['status', 'dedup_result', 'exceptions']);
    }

    public function approveExceptions(Request $r, SecondaryPupil $pupil)
    {
        return ['approved' => $this->screening->approveExceptions($pupil, $r->user())];
    }

    public function clearDuplicate(Request $r, SecondaryPupil $pupil)
    {
        $data = $r->validate(['note' => 'required|string|min:10|max:500']);
        $this->screening->clearDuplicate($pupil, $r->user(), $data['note']);

        return ['ok' => true];
    }
}
