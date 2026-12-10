<?php

namespace Database\Seeders;

use App\Models\DocumentType;
use App\Models\Lga;
use App\Models\LgaAlias;
use App\Models\ScholarshipProgramme;
use App\Models\SenatorialDistrict;
use App\Models\User;
use App\Services\EligibilityService;
use App\Support\Normalizer;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Base data every environment needs. Run DemoSeeder as well for local testing data.
 * Production: php artisan db:seed --force  (then change the super admin password at first login)
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->roles();
        $this->geography();
        $programme = $this->programme();
        $this->secondaryProgramme();
        $this->documentTypes($programme);
        app(\App\Services\InstitutionCatalogue::class)->sync();
        if (! app()->runningUnitTests()) {
            $this->call(WorldUniversitiesSeeder::class); // about 10,000 rows: tests add the few they need
        }
        $this->call(WardSeeder::class);
        $this->superAdmin();
    }

    private function roles(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['super_admin', 'supervisor', 'import_officer', 'verification_officer', 'indigene_officer', 'biometric_officer', 'executive', 'finance_officer'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function geography(): void
    {
        // Senatorial districts and LGAs. Confirm district groupings with the Board before go-live.
        $districts = [
            'Bauchi South' => ['Bauchi' => 'BAU', 'Tafawa Balewa' => 'TAF', 'Dass' => 'DAS', 'Toro' => 'TOR', 'Bogoro' => 'BOG', 'Alkaleri' => 'ALK', 'Kirfi' => 'KIR'],
            'Bauchi Central' => ['Ningi' => 'NIN', 'Warji' => 'WAR', 'Ganjuwa' => 'GAN', 'Misau' => 'MIS', 'Dambam' => 'DAM', 'Darazo' => 'DAR'],
            'Bauchi North' => ['Katagum' => 'KAT', 'Itas/Gadau' => 'ITA', "Jama'are" => 'JAM', 'Shira' => 'SHI', 'Giade' => 'GIA', 'Zaki' => 'ZAK', 'Gamawa' => 'GAM'],
        ];
        foreach ($districts as $district => $lgas) {
            $d = SenatorialDistrict::firstOrCreate(['name' => $district]);
            foreach ($lgas as $name => $code) {
                Lga::updateOrCreate(['code' => $code], ['name' => $name, 'senatorial_district_id' => $d->id]);
            }
        }
        $aliases = [
            'TAF' => ['T/Balewa', 'T. Balewa', 'Tafawa-Balewa', 'TBalewa'],
            'ITA' => ['Itas', 'Gadau', 'Itas Gadau', 'Itas-Gadau'],
            'JAM' => ['Jamaare', 'Jama are'],
            'DAM' => ['Damban'],
            'BAU' => ['Bauchi Metropolis', 'Bauchi LGA'],
            'KAT' => ['Azare'],
        ];
        foreach ($aliases as $code => $list) {
            $lga = Lga::where('code', $code)->first();
            foreach ($list as $alias) {
                LgaAlias::firstOrCreate(['alias' => Normalizer::key($alias)], ['lga_id' => $lga->id]);
            }
        }
    }

    private function programme(): ScholarshipProgramme
    {
        return ScholarshipProgramme::firstOrCreate(['code' => 'BSGUSS-2027'], [
            'name' => 'Bauchi State Government Tertiary Scholarship Scheme 2027',
            'year' => 2027,
            'session' => '2026/2027',
            'opens_at' => now(),
            'closes_at' => now()->addMonths(3),
            'is_active' => true,
            'eligibility_rules' => EligibilityService::defaultRules(),
        ]);
    }

    /** Governor's scholarship for secondary school pupils from indigent homes. Officers enrol pupils; no online application. */
    private function secondaryProgramme(): ScholarshipProgramme
    {
        return tap(ScholarshipProgramme::firstOrCreate(['code' => 'BSGSS-2027'], [
            'name' => 'Governor\'s Secondary School Scholarship 2027',
            'level' => 'secondary',
            'year' => 2027,
            'session' => '2026/2027',
            'is_active' => true,
        ]), fn ($p) => $p->level === 'secondary' || $p->update(['level' => 'secondary']));
    }

    private function documentTypes(ScholarshipProgramme $p): void
    {
        $types = [
            ['PASSPORT_PHOTO', 'Passport photograph', true, 'identity', [], 'Recent passport photograph on a white background.'],
            ['BIRTH_CERT', 'Birth certificate', true, 'identity', [
                ['key' => 'issuing_authority', 'label' => 'Issuing authority', 'type' => 'choice', 'options' => \App\Models\DocumentType::BIRTH_CERT_AUTHORITIES, 'required' => true],
                ['key' => 'certificate_number', 'label' => 'Certificate number', 'type' => 'text', 'required' => true],
                ['key' => 'date_of_birth_on_certificate', 'label' => 'Date of birth shown on certificate', 'type' => 'date', 'required' => true],
            ], 'National Population Commission birth certificate or approved declaration of age.'],
            ['LGA_INDIGENE_LETTER', 'Indigene letter signed by the LGA Chairman', true, 'indigene', [
                ['key' => 'issuing_lga_id', 'label' => 'Issuing LGA', 'type' => 'lga', 'required' => true],
                ['key' => 'reference_number', 'label' => 'Letter reference number', 'type' => 'text', 'required' => true],
                ['key' => 'date_issued', 'label' => 'Date issued', 'type' => 'date', 'required' => true],
            ], 'Letter of indigeneship signed by the Executive Chairman of your LGA of origin, with the LGA stamp.'],
            ['STATE_INDIGENE_CERT', 'State indigene certificate', false, 'indigene', [
                ['key' => 'certificate_number', 'label' => 'Certificate number', 'type' => 'text', 'required' => false],
                ['key' => 'date_issued', 'label' => 'Date issued', 'type' => 'date', 'required' => false],
            ], 'Optional. Upload if you have one.'],
            ['JAMB_RESULT', 'JAMB UTME result slip', true, 'jamb', [], null],
            ['JAMB_ADMISSION_LETTER', 'JAMB admission letter or CAPS printout', true, 'admission', [
                ['key' => 'jamb_admission_number', 'label' => 'JAMB admission number', 'type' => 'text', 'required' => false],
            ], null],
            ['ADMISSION_LETTER', 'Admission letter', true, 'admission', [], 'Offer of admission from your institution.'],
            ['CURRENT_RESULT', 'Current result (statement of result or transcript)', true, 'result', [], 'Your latest result showing your CGPA, signed or stamped by your institution.'],
            ['SCHOOL_ID_CARD', 'School ID card', true, 'admission', [], 'Front of your current school identity card.'],
            ['SSCE_RESULT', 'WAEC / NECO / NABTEB result', true, 'ssce', [], 'Upload each sitting as one PDF if you have two.'],
            ['TESTIMONIAL', 'Secondary school testimonial', false, 'identity', [], null],
            ['NIN_SLIP', 'NIN slip', false, 'identity', [], 'Optional unless the Board requires it.'],
            ['GUARDIAN_CONSENT_FORM', 'Signed parent/guardian consent form', true, 'identity', [], 'Required if you are under 18.'],
        ];
        // Who each paper is for: new or existing (continuing) students, and whether students abroad need it.
        $conditions = [
            'GUARDIAN_CONSENT_FORM' => ['under_age' => 18],
            'JAMB_RESULT' => ['applicant' => 'new', 'abroad' => false],
            'JAMB_ADMISSION_LETTER' => ['applicant' => 'new', 'abroad' => false],
            'ADMISSION_LETTER' => ['applicant' => 'new'],
            'SSCE_RESULT' => ['applicant' => 'new'],
            'TESTIMONIAL' => ['applicant' => 'new'],
            'CURRENT_RESULT' => ['applicant' => 'existing'],
            'SCHOOL_ID_CARD' => ['applicant' => 'existing'],
        ];
        foreach ($types as $i => [$code, $name, $required, $check, $schema, $desc]) {
            DocumentType::updateOrCreate(['code' => $code, 'scholarship_programme_id' => null], [
                'name' => $name,
                'required' => $required,
                'verified_by_check' => $check,
                'metadata_schema' => $schema,
                'description' => $desc,
                'sort_order' => ($i + 1) * 10,
                'condition' => $conditions[$code] ?? null,
                'active' => true,
            ]);
        }
    }

    private function superAdmin(): void
    {
        $u = User::firstOrCreate(['email' => env('SUPER_ADMIN_EMAIL', 'superadmin@bsguss.local')], [
            'name' => 'System Administrator',
            'phone' => '+2348000000000',
            'type' => User::TYPE_STAFF,
            'password' => env('SUPER_ADMIN_PASSWORD', 'ChangeMe-2026'),
        ]);
        $u->assignRole('super_admin');
    }
}
