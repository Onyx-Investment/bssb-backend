<?php

namespace Tests\Feature;

use App\Models\Lga;
use App\Models\Ward;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\WardSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WardSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_wards_are_seeded_and_reseeding_works_and_only_adds_missing_wards(): void
    {
        // TestCase has already run DatabaseSeeder and DemoSeeder; running db:seed again must work
        // (it used to fail on the demo "Federal University Kashere" next to the catalogue's entry).
        $this->seed(DatabaseSeeder::class);
        $this->assertSame(212, Ward::count());
        $this->assertSame(20, Lga::has('wards')->count());

        $bauchi = Lga::where('code', 'BAU')->first();
        $ward = Ward::where('lga_id', $bauchi->id)->first();
        $ward->delete();

        $this->seed(WardSeeder::class);
        $this->assertSame(212, Ward::count());
        $this->assertTrue(Ward::where('lga_id', $bauchi->id)->where('name', $ward->name)->exists());
    }

    public function test_lgas_and_wards_page_counts_typed_ward_names(): void
    {
        $lga = Lga::where('code', 'NIN')->first();
        $ward = Ward::where('lga_id', $lga->id)->orderBy('name')->first();
        $before = $this->asStaff('verifier@bsguss.local')->getJson('/api/v1/admin/geography')->assertOk()->json();
        $count = fn ($d) => collect($d['districts'])->flatMap(fn ($x) => $x['lgas'])->firstWhere('id', $lga->id)['wards'];
        $was = collect($count($before))->firstWhere('id', $ward->id)['students'];
        $this->assertSame(['districts' => 3, 'lgas' => 20, 'wards' => 212], $before['totals']);

        // A register record with the ward typed in a different case and spacing still counts for that ward.
        \App\Models\Student::create(['source' => 'legacy_import', 'surname' => 'X', 'first_name' => 'Y', 'lga_id' => $lga->id, 'ward_name' => '  '.mb_strtolower($ward->name).' ']);
        $after = $this->getJson('/api/v1/admin/geography')->json();
        $this->assertSame($was + 1, collect($count($after))->firstWhere('id', $ward->id)['students']);
    }
}
