<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BrandingTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seed = true;

    public function test_super_admin_renames_the_software_and_everyone_sees_it(): void
    {
        $this->getJson('/api/v1/branding')->assertOk()
            ->assertJson(['abbreviation' => 'BSGUSS', 'name' => 'Bauchi State Government Tertiary Scholarship Scheme']);

        $supervisor = User::where('email', 'supervisor@bsguss.local')->first();
        Sanctum::actingAs($supervisor);
        $this->putJson('/api/v1/admin/settings/branding', ['name' => 'X', 'short_name' => 'Y', 'abbreviation' => 'Z', 'organisation' => 'W'])->assertForbidden();

        Sanctum::actingAs(User::where('email', 'superadmin@bsguss.local')->first());
        $this->putJson('/api/v1/admin/settings/branding', ['name' => 'Bauchi State Higher Education Scholarship', 'short_name' => 'Higher Education Scholarship', 'abbreviation' => 'BSHES', 'organisation' => 'Bauchi State Scholarship Board'])
            ->assertOk()->assertJsonPath('abbreviation', 'BSHES');
        $this->putJson('/api/v1/admin/settings/branding', ['name' => 'Ok name', 'short_name' => 'Short', 'abbreviation' => 'BAD!!', 'organisation' => 'Board'])
            ->assertStatus(422)->assertJsonValidationErrors('abbreviation');

        $this->getJson('/api/v1/branding')->assertJson(['name' => 'Bauchi State Higher Education Scholarship', 'abbreviation' => 'BSHES']);
    }
}
