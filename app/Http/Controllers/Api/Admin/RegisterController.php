<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\SendClaimInvitations;
use App\Models\RecordClaim;
use App\Models\Student;
use App\Models\User;
use App\Support\Audit;
use App\Support\Normalizer;
use App\Support\StudentPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The legacy register: the imported records and their claim status. */
class RegisterController extends Controller
{
    private function query(Request $r)
    {
        return Student::query()
            ->inLgas($r->user()->scopedLgaIds())
            ->when($r->source, fn ($q) => $q->where('source', $r->source), fn ($q) => $q->where('source', Student::SOURCE_LEGACY))
            ->when($r->record_status, fn ($q) => $q->where('record_status', $r->record_status))
            ->when($r->lga_id, fn ($q) => $q->where('lga_id', $r->lga_id))
            ->when($r->ward_id, fn ($q) => $q->where('ward_id', $r->ward_id))
            ->when($r->import_batch_id, fn ($q) => $q->where('import_batch_id', $r->import_batch_id))
            ->when($r->has_phone !== null && $r->has_phone !== '', fn ($q) => $r->boolean('has_phone') ? $q->whereNotNull('phone') : $q->whereNull('phone'))
            ->when($r->has_photo !== null && $r->has_photo !== '', fn ($q) => $r->boolean('has_photo') ? $q->whereNotNull('legacy_photo_path') : $q->whereNull('legacy_photo_path'))
            ->search($r->q);
    }

    public function index(Request $r)
    {
        $page = $this->query($r)->with(['lga:id,name', 'jambRecords:id,student_id,reg_no'])->orderBy('surname')
            ->paginate(min((int) $r->input('per_page', 25), 100));
        $page->getCollection()->transform(fn ($s) => [
            'id' => $s->id,
            'full_name' => $s->full_name,
            'first_name' => $s->first_name,
            'surname' => $s->surname,
            'other_names' => $s->other_names,
            'date_of_birth' => $s->date_of_birth?->toDateString(),
            'gender' => $s->gender,
            'lga' => $s->lga?->name,
            'phone' => $s->phone,
            'jamb_reg_no' => $s->jambRecords->first()?->reg_no,
            'record_status' => $s->record_status,
            'payment_stop' => \App\Services\PaymentStopService::of($s),
            'has_photo' => (bool) $s->legacy_photo_path,
            'claimed_at' => $s->claimed_at,
        ]);

        return $page;
    }

    public function summary(Request $r)
    {
        $base = Student::query()->inLgas($r->user()->scopedLgaIds())->where('source', Student::SOURCE_LEGACY);

        return [
            'by_status' => (clone $base)->selectRaw('record_status, count(*) c')->groupBy('record_status')->pluck('c', 'record_status'),
            'without_phone' => (clone $base)->whereNull('phone')->where('record_status', 'unclaimed')->count(),
            'by_lga' => (clone $base)->join('lgas', 'lgas.id', '=', 'students.lga_id')
                ->selectRaw("lgas.name, count(*) total, sum(case when record_status <> 'unclaimed' then 1 else 0 end) claimed")
                ->groupBy('lgas.name')->orderBy('lgas.name')->get(),
        ];
    }

    public function show(Request $r, Student $student)
    {
        $this->authorizeLga($r, $student);
        Audit::access('student', $student->id);

        return [
            'profile' => StudentPresenter::profile($student),
            'legacy_extra' => $student->legacy_extra,
            'payment_stop' => \App\Services\PaymentStopService::of($student->loadMissing(\App\Services\PaymentStopService::PEOPLE)),
            'import_batch' => $student->importBatch?->only(['id', 'source_name', 'original_filename', 'committed_at']),
            'legacy_photo_url' => $student->legacy_photo_path ? \App\Support\FileUrl::temporary('files.legacy', now()->addMinutes(5), ['student' => $student->id]) : null,
            'photos' => StudentPresenter::photos($student),
            'claims' => $student->claims()->with('officer:id,name')->get(),
            'application' => $student->applications()->latest()->first()?->only(['id', 'reference', 'status']),
        ];
    }

    /** Officer links a record to a new account after checking the student's documents in person. */
    public function assistedClaim(Request $r, Student $student)
    {
        $this->authorizeLga($r, $student);
        $data = $r->validate([
            'phone' => 'required|string',
            'password' => 'required|string|min:8',
            'documents_checked' => 'accepted',
            'note' => 'nullable|string|max:500',
        ]);
        if ($student->user_id) {
            throw ValidationException::withMessages(['phone' => 'This record is already activated.']);
        }
        $phone = Normalizer::phone($data['phone']);
        if (! $phone || User::where('phone', $phone)->exists()) {
            throw ValidationException::withMessages(['phone' => 'Enter a valid phone number that is not already used by another account.']);
        }
        $user = DB::transaction(function () use ($student, $phone, $data, $r) {
            $user = User::create([
                'name' => $student->surname.' '.$student->first_name,
                'phone' => $phone,
                'type' => User::TYPE_STUDENT,
                'password' => $data['password'],
                'phone_verified_at' => now(),
            ]);
            $student->update(['user_id' => $user->id, 'phone' => $phone, 'record_status' => 'claimed', 'claimed_at' => now()]);
            RecordClaim::create(['student_id' => $student->id, 'user_id' => $user->id, 'method' => 'assisted', 'officer_id' => $r->user()->id, 'phone_used' => $phone, 'ip' => $r->ip()]);

            return $user;
        });
        Audit::log('student.claimed', $student, ['method' => 'assisted', 'note' => $data['note'] ?? null]);

        return ['message' => 'Record activated. The student can now log in with this phone number and password.', 'user_id' => $user->id];
    }

    public function remind(Request $r)
    {
        $ids = $this->query($r)->where('record_status', 'unclaimed')->whereNotNull('phone')->pluck('id');
        $ids->chunk(500)->each(fn ($c) => SendClaimInvitations::dispatch($c->values()->all()));
        Audit::log('register.reminded', null, ['count' => $ids->count(), 'filters' => $r->only(['lga_id', 'ward_id', 'import_batch_id'])]);

        return ['queued' => $ids->count()];
    }

    public function export(Request $r)
    {
        $rows = $this->query($r)->with('lga:id,name', 'ward:id,name', 'jambRecords:id,student_id,reg_no')->orderBy('surname');
        Audit::log('register.exported', null, ['filters' => $r->except('token')]);

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Surname', 'First name', 'Other names', 'Date of birth', 'Gender', 'LGA', 'Ward', 'Community', 'Phone', 'JAMB reg no', 'School', 'Status']);
            $rows->chunk(1000, function ($chunk) use ($out) {
                foreach ($chunk as $s) {
                    fputcsv($out, [$s->surname, $s->first_name, $s->other_names, $s->date_of_birth?->toDateString(), $s->gender, $s->lga?->name, $s->ward?->name,
                        $s->community, $s->phone, $s->jambRecords->first()?->reg_no, $s->school_name, $s->record_status]);
                }
            });
            fclose($out);
        }, 'register_'.now()->format('Ymd_His').'.csv', ['Content-Type' => 'text/csv']);
    }

    private function authorizeLga(Request $r, Student $s): void
    {
        $lgas = $r->user()->scopedLgaIds();
        abort_if($lgas !== null && ! in_array($s->lga_id, $lgas), 403, 'This student is outside your LGA.');
    }
}
