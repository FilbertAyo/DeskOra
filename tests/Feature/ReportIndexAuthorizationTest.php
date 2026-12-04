<?php

namespace Tests\Feature;

use App\Models\OrganizationReport;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReportIndexAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_user_without_permission_cannot_view_reports(): void
    {
        $actor = User::factory()->create(['status' => 'active']);

        $this->actingAs($actor)
            ->get(route('reports'))
            ->assertForbidden();
    }

    public function test_user_with_permission_can_view_reports_index(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->givePermissionTo('view reports');

        $this->actingAs($user)
            ->get(route('reports'))
            ->assertOk();
    }

    public function test_reports_index_paginates_documents(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->givePermissionTo('view reports');

        for ($index = 1; $index <= 13; $index++) {
            OrganizationReport::create([
                'name' => "Document {$index}",
                'stored_name' => "document-{$index}.pdf",
                'path' => "organization-reports/document-{$index}.pdf",
                'mime_type' => 'application/pdf',
                'size' => 100,
                'uploaded_by' => $user->id,
            ]);
        }

        $this->actingAs($user)
            ->get(route('reports'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Reports/Index')
                ->has('organizationReports.data', 12)
                ->where('organizationReports.current_page', 1)
                ->where('organizationReports.last_page', 2));

        $this->actingAs($user)
            ->get(route('reports', ['page' => 2]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('organizationReports.data', 1)
                ->where('organizationReports.current_page', 2));
    }
}
