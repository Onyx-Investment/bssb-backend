<?php

namespace App\Services;

use App\Models\BudgetTopup;
use App\Models\ScholarshipProgramme;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Budget top-ups: request, then approval by a second person (the super admin may approve their own). */
class BudgetService
{
    public function request(ScholarshipProgramme $programme, User $by, float $amount, string $reason, ?string $reference): BudgetTopup
    {
        $opening = ! $programme->budgetTopups()->where('status', 'approved')->exists();
        $t = $programme->budgetTopups()->create([
            'kind' => $opening ? 'opening' : 'topup', 'amount' => $amount, 'reason' => $reason, 'reference' => $reference,
            'status' => 'pending', 'requested_by' => $by->id,
        ]);
        Audit::log('budget.topup_requested', $t, ['amount' => $amount, 'programme' => $programme->id]);

        return $t;
    }

    public function approve(BudgetTopup $t, User $by, ?string $note): BudgetTopup
    {
        $this->mustBePending($t);
        $own = $t->requested_by === $by->id;
        if ($own && ! $by->canApproveOwn()) {
            throw ValidationException::withMessages(['topup' => 'You requested this top-up, so someone else must approve it.']);
        }
        DB::transaction(function () use ($t, $by, $note) {
            $programme = ScholarshipProgramme::lockForUpdate()->findOrFail($t->scholarship_programme_id);
            $budget = round((float) $programme->budget + (float) $t->amount, 2);
            $programme->update(['budget' => $budget]);
            $t->update(['status' => 'approved', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note, 'budget_after' => $budget]);
        });
        Audit::log('budget.topup_approved', $t, ['amount' => (float) $t->amount, 'budget_after' => (float) $t->budget_after] + ($own ? ['self_approved' => true] : []));

        return $t->fresh();
    }

    public function reject(BudgetTopup $t, User $by, string $note): BudgetTopup
    {
        $this->mustBePending($t);
        $t->update(['status' => 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);
        Audit::log('budget.topup_rejected', $t, ['note' => $note]);

        return $t;
    }

    public function cancel(BudgetTopup $t, User $by): BudgetTopup
    {
        $this->mustBePending($t);
        if ($t->requested_by !== $by->id && ! $by->hasRole('super_admin')) {
            throw ValidationException::withMessages(['topup' => 'Only the person who asked can withdraw this request.']);
        }
        $t->update(['status' => 'cancelled', 'decided_by' => $by->id, 'decided_at' => now()]);
        Audit::log('budget.topup_cancelled', $t);

        return $t;
    }

    private function mustBePending(BudgetTopup $t): void
    {
        if ($t->status !== 'pending') {
            throw ValidationException::withMessages(['topup' => 'This request has already been decided.']);
        }
    }
}
