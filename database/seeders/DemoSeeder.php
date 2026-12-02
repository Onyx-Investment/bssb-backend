<?php

namespace Database\Seeders;

use App\Models\Course;
use App\Models\Institution;
use App\Models\Lga;
use App\Models\StaffScope;
use App\Models\User;
use App\Models\VerificationCentre;
use Illuminate\Database\Seeder;

/**
 * Local/staging data only: sample institutions, courses, centres and one staff user per role.
 * The Board's approved institution list replaces the institutions here.
 *   php artisan db:seed --class=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $institutions = [
            ['Abubakar Tafawa Balewa University', 'ATBU', 'federal', 'university', 'Bauchi'],
            ['Bauchi State University, Gadau', 'BASUG', 'state', 'university', 'Bauchi'],
            ['Ahmadu Bello University', 'ABU', 'federal', 'university', 'Kaduna'],
            ['Bayero University Kano', 'BUK', 'federal', 'university', 'Kano'],
            ['University of Maiduguri', 'UNIMAID', 'federal', 'university', 'Borno'],
            ['University of Jos', 'UNIJOS', 'federal', 'university', 'Plateau'],
            ['Federal University Kashere', 'FUKASHERE', 'federal', 'university', 'Gombe'],
            ['Gombe State University', 'GSU', 'state', 'university', 'Gombe'],
            ['University of Ibadan', 'UI', 'federal', 'university', 'Oyo'],
            ['University of Lagos', 'UNILAG', 'federal', 'university', 'Lagos'],
        ];
        $courses = [
            ['Medicine and Surgery', 'Clinical Sciences', 'Medicine', 6],
            ['Nursing Science', 'Allied Health Sciences', 'Nursing', 5],
            ['Pharmacy', 'Pharmaceutical Sciences', 'Pharmacy', 5],
            ['Computer Science', 'Science', 'Computer Science', 4],
            ['Civil Engineering', 'Engineering', 'Civil Engineering', 5],
            ['Electrical Engineering', 'Engineering', 'Electrical Engineering', 5],
            ['Accounting', 'Management Sciences', 'Accounting', 4],
            ['Economics', 'Social Sciences', 'Economics', 4],
            ['Law', 'Law', 'Law', 5],
            ['Agriculture', 'Agriculture', 'Agricultural Science', 5],
            ['Education and Biology', 'Education', 'Science Education', 4],
        ];
        foreach ($institutions as [$name, $acr, $type, $cat, $state]) {
            // The national list is loaded first, so find these by acronym and give them sample courses.
            $inst = Institution::where('acronym', $acr)->orWhere('name', $name)->first()
                ?? Institution::create(['name' => $name, 'acronym' => $acr, 'type' => $type, 'category' => $cat, 'state' => $state]);
            foreach ($courses as [$c, $fac, $dept, $yrs]) {
                Course::firstOrCreate(['institution_id' => $inst->id, 'name' => $c], ['faculty' => $fac, 'department' => $dept, 'duration_years' => $yrs]);
            }
        }

        $centres = [
            ['Bauchi Central Verification Centre', 'BAU', 'Scholarship Board Office, Bauchi'],
            ['Azare Verification Centre', 'KAT', 'Katagum LGA Secretariat, Azare'],
            ['Misau Verification Centre', 'MIS', 'Misau LGA Secretariat'],
        ];
        foreach ($centres as [$name, $code, $addr]) {
            VerificationCentre::firstOrCreate(['name' => $name], ['lga_id' => Lga::where('code', $code)->value('id'), 'address' => $addr, 'daily_capacity' => 120]);
        }

        $bauchi = Lga::where('code', 'BAU')->value('id');
        $centre = VerificationCentre::first()->id;
        $staff = [
            ['supervisor', 'Supervisor Demo', 'supervisor@bsguss.local', '+2348000000001', [], []],
            ['import_officer', 'Import Officer Demo', 'import@bsguss.local', '+2348000000002', [], []],
            ['verification_officer', 'Verification Officer Demo', 'verifier@bsguss.local', '+2348000000003', Lga::pluck('id')->all(), []],
            ['indigene_officer', 'Indigene Officer Demo', 'indigene@bsguss.local', '+2348000000004', [$bauchi], []],
            ['biometric_officer', 'Biometric Officer Demo', 'biometrics@bsguss.local', '+2348000000005', [], [$centre]],
            ['executive', 'Executive Viewer Demo', 'executive@bsguss.local', '+2348000000006', [], []],
            ['finance_officer', 'Finance Officer Demo', 'finance@bsguss.local', '+2348000000007', [], []],
        ];
        foreach ($staff as [$role, $name, $email, $phone, $lgas, $centres]) {
            $u = User::firstOrCreate(['email' => $email], ['name' => $name, 'phone' => $phone, 'type' => User::TYPE_STAFF, 'password' => 'Password-2026']);
            $u->syncRoles([$role]);
            foreach ($lgas as $id) {
                StaffScope::firstOrCreate(['user_id' => $u->id, 'lga_id' => $id]);
            }
            foreach ($centres as $id) {
                StaffScope::firstOrCreate(['user_id' => $u->id, 'verification_centre_id' => $id]);
            }
        }

        // A few demo secondary schools (Secondary → Schools). Replace with the real list.
        foreach ([['Government Day Secondary School, Demo', 'Bauchi'], ['Government Girls Secondary School, Demo', 'Misau'], ['Community Secondary School, Demo', 'Toro']] as [$name, $lga]) {
            \App\Models\SecondarySchool::firstOrCreate(['name' => $name], ['lga_id' => Lga::where('name', $lga)->value('id') ?? Lga::value('id'), 'ownership' => str_starts_with($name, 'Community') ? 'community' : 'public']);
        }
    }
}
