<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Budget top-ups: each addition to a programme's budget is requested, then approved or turned down by a second person.
 * The programme's budget is the total of its approved entries. Budgets set before this become approved opening entries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_topups', function (Blueprint $t) {
            $t->id();
            $t->foreignId('scholarship_programme_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 10)->default('topup'); // opening | topup
            $t->decimal('amount', 15, 2);
            $t->string('reason', 500);
            $t->string('reference', 100)->nullable(); // approval memo or warrant number
            $t->string('status', 12)->default('pending'); // pending | approved | rejected | cancelled
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 500)->nullable();
            $t->decimal('budget_after', 15, 2)->nullable(); // the programme's budget once approved
            $t->timestamps();
            $t->index(['scholarship_programme_id', 'status']);
        });

        foreach (DB::table('scholarship_programmes')->where('budget', '>', 0)->get(['id', 'budget', 'updated_at']) as $p) {
            DB::table('budget_topups')->insert([
                'scholarship_programme_id' => $p->id, 'kind' => 'opening', 'amount' => $p->budget,
                'reason' => 'Budget set before top-ups were recorded', 'status' => 'approved',
                'decided_at' => $p->updated_at, 'budget_after' => $p->budget, 'created_at' => $p->updated_at, 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_topups');
    }
};
