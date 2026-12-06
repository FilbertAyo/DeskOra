<?php

namespace Tests\Feature;

use App\Models\AnnualAchievementReminderConfig;
use App\Models\AnnualAchievementReportResponse;
use App\Models\Document;
use App\Models\User;
use App\Models\WorkPeriod;
use App\Services\AnnualAchievementReportService;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AnnualAchievementReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Cache::flush();
        Carbon::setTestNow(Carbon::create(2026, 12, 8, 10, 0, 0));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_staff_can_download_own_annual_report_pdf(): void
    {
        $period = $this->createPeriod(2026, 10);
        $user = $this->createStaff();
        $this->createSubmittedReportWithAchievement($user, $period, 'Launched outreach campaign');

        $response = $this->actingAs($user)
            ->get(route('annual-achievement-reports.self', ['year' => 2026]));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertTrue(
            AnnualAchievementReportResponse::query()
                ->where('user_id', $user->id)
                ->where('year', 2026)
                ->where('status', AnnualAchievementReportResponse::STATUS_GENERATED)
                ->exists()
        );
    }

    public function test_staff_cannot_download_another_users_report_without_permission(): void
    {
        $period = $this->createPeriod(2026, 10);
        $owner = $this->createStaff();
        $other = $this->createStaff();
        $this->createSubmittedReportWithAchievement($owner, $period, 'Owner achievement');

        $this->actingAs($other)
            ->get(route('annual-achievement-reports.staff', [
                'user_id' => $owner->id,
                'year' => 2026,
            ]))
            ->assertForbidden();
    }

    public function test_manager_can_download_inactive_staff_report(): void
    {
        $period = $this->createPeriod(2026, 5);
        $former = $this->createStaff(['status' => 'inactive']);
        $manager = User::factory()->create(['status' => 'active']);
        $manager->givePermissionTo(AnnualAchievementReminderConfig::PERMISSION_GENERATE_STAFF);

        $this->createSubmittedReportWithAchievement($former, $period, 'Closed Q2 partnership');

        $response = $this->actingAs($manager)
            ->get(route('annual-achievement-reports.staff', [
                'user_id' => $former->id,
                'year' => 2026,
            ]));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
    }

    public function test_achievements_are_returned_chronologically_with_original_text(): void
    {
        $early = $this->createPeriod(2026, 3, '2026-01-13', '2026-01-19');
        $late = $this->createPeriod(2026, 12, '2026-03-17', '2026-03-23');
        $user = $this->createStaff();

        $this->createSubmittedReportWithAchievement($user, $late, 'Later week win');
        $this->createSubmittedReportWithAchievement($user, $early, 'Early week win');

        $weeks = app(AnnualAchievementReportService::class)->achievementsForUser($user, 2026);

        $this->assertCount(2, $weeks);
        $this->assertSame(3, $weeks[0]['week_number']);
        $this->assertSame(['Early week win'], $weeks[0]['achievements']);
        $this->assertSame(12, $weeks[1]['week_number']);
        $this->assertSame(['Later week win'], $weeks[1]['achievements']);
    }

    public function test_reminder_overlay_appears_when_configured_and_is_suppressed_after_response(): void
    {
        $user = $this->createStaff();

        AnnualAchievementReminderConfig::query()->create([
            'year' => 2026,
            'starts_on' => '2026-12-07',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('overlays.annualAchievementReminder.year', 2026)
                ->has('overlays.annualAchievementReminder.downloadUrl')
                ->missing('scorecard')
                ->has('annualAchievementReport.year'));

        $this->actingAs($user)
            ->postJson(route('annual-achievement-reports.already-generated'), ['year' => 2026])
            ->assertOk();

        Cache::flush();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('overlays.annualAchievementReminder', null));
    }

    public function test_remind_later_only_snoozes_current_session(): void
    {
        $user = $this->createStaff();

        AnnualAchievementReminderConfig::query()->create([
            'year' => 2026,
            'starts_on' => '2026-12-01',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->postJson(route('annual-achievement-reports.remind-later'), ['year' => 2026])
            ->assertOk();

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('overlays.annualAchievementReminder', null));

        $this->assertFalse(
            AnnualAchievementReportResponse::query()
                ->where('user_id', $user->id)
                ->where('year', 2026)
                ->exists()
        );
    }

    public function test_admin_can_update_annual_report_reminder_settings(): void
    {
        $admin = User::factory()->create(['status' => 'active']);
        $admin->givePermissionTo('manage system settings');

        $this->actingAs($admin)
            ->get(route('settings.system.edit', ['section' => 'annual_reports']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Settings/System/Edit')
                ->where('section', 'annual_reports')
                ->has('annualReports.year'));

        $this->actingAs($admin)
            ->put(route('settings.system.update'), [
                'section' => 'annual_reports',
                'year' => 2026,
                'starts_on' => '2026-12-07',
                'is_active' => true,
            ])
            ->assertRedirect(route('settings.system.edit', [
                'section' => 'annual_reports',
                'year' => 2026,
            ]));

        $config = AnnualAchievementReminderConfig::query()->where('year', 2026)->first();
        $this->assertNotNull($config);
        $this->assertTrue($config->is_active);
        $this->assertSame('2026-12-07', $config->starts_on->toDateString());
    }

    public function test_executive_pulse_exposes_annual_section_only_with_permission(): void
    {
        WorkPeriod::factory()->create(['status' => WorkPeriod::STATUS_OPEN]);

        $viewer = User::factory()->create(['status' => 'active']);
        $viewer->givePermissionTo('view reports');

        $this->actingAs($viewer)
            ->get(route('executive-pulse.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canGenerateAnnualAchievementReports', false)
                ->where('annualAchievementReport', null));

        $manager = User::factory()->create(['status' => 'active']);
        $manager->givePermissionTo([
            'view reports',
            AnnualAchievementReminderConfig::PERMISSION_GENERATE_STAFF,
        ]);

        $this->actingAs($manager)
            ->get(route('executive-pulse.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('canGenerateAnnualAchievementReports', true)
                ->has('annualAchievementReport.downloadUrl'));
    }

    public function test_staff_options_include_inactive_users_with_submitted_reports(): void
    {
        $period = $this->createPeriod(2026, 8);
        $former = $this->createStaff(['status' => 'inactive', 'name' => 'Former Staff']);
        $this->createSubmittedReportWithAchievement($former, $period, 'Historic achievement');

        $manager = User::factory()->create(['status' => 'active']);
        $manager->givePermissionTo(AnnualAchievementReminderConfig::PERMISSION_GENERATE_STAFF);

        $this->actingAs($manager)
            ->getJson(route('annual-achievement-reports.staff-options', ['year' => 2026, 'q' => 'Former']))
            ->assertOk()
            ->assertJsonFragment([
                'name' => 'Former Staff',
                'status' => 'inactive',
            ]);
    }

    public function test_draft_achievements_are_excluded_from_annual_report(): void
    {
        $period = $this->createPeriod(2026, 9);
        $user = $this->createStaff();

        Document::create([
            'user_id' => $user->id,
            'period_id' => $period->id,
            'type' => Document::TYPE_WEEKLY_PLAN,
            'state' => Document::STATE_SUBMITTED,
            'main_target' => 'Target',
            'content' => [
                'planned_activities' => [],
                'key_meetings' => [],
                'budget' => [],
            ],
        ]);

        Document::create([
            'user_id' => $user->id,
            'period_id' => $period->id,
            'type' => Document::TYPE_WEEKLY_REPORT,
            'state' => Document::STATE_DRAFT,
            'content' => [
                'summary' => 'Draft only',
                'key_achievements' => [
                    ['achievement' => 'Should not appear'],
                ],
                'activity_progress' => [],
                'key_meetings' => [],
                'challenges_mitigation' => [],
                'budget_statuses' => [],
            ],
        ]);

        $weeks = app(AnnualAchievementReportService::class)->achievementsForUser($user, 2026);

        $this->assertCount(0, $weeks);
    }

    public function test_inactive_manager_cannot_download_staff_report(): void
    {
        $period = $this->createPeriod(2026, 4);
        $staff = $this->createStaff();
        $this->createSubmittedReportWithAchievement($staff, $period, 'Still recorded');

        $manager = User::factory()->create(['status' => 'inactive']);
        $manager->givePermissionTo(AnnualAchievementReminderConfig::PERMISSION_GENERATE_STAFF);

        $this->actingAs($manager)
            ->get(route('annual-achievement-reports.staff', [
                'user_id' => $staff->id,
                'year' => 2026,
            ]))
            ->assertForbidden();
    }

    public function test_settings_year_switch_loads_that_years_config(): void
    {
        AnnualAchievementReminderConfig::query()->create([
            'year' => 2025,
            'starts_on' => '2025-12-01',
            'is_active' => true,
        ]);
        AnnualAchievementReminderConfig::query()->create([
            'year' => 2026,
            'starts_on' => '2026-12-07',
            'is_active' => false,
        ]);

        $admin = User::factory()->create(['status' => 'active']);
        $admin->givePermissionTo('manage system settings');

        $this->actingAs($admin)
            ->get(route('settings.system.edit', [
                'section' => 'annual_reports',
                'year' => 2025,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('annualReports.year', 2025)
                ->where('annualReports.startsOn', '2025-12-01')
                ->where('annualReports.isActive', true));

        $this->actingAs($admin)
            ->get(route('settings.system.edit', [
                'section' => 'annual_reports',
                'year' => 2026,
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('annualReports.year', 2026)
                ->where('annualReports.startsOn', '2026-12-07')
                ->where('annualReports.isActive', false));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createStaff(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['status' => 'active'], $attributes));
        $user->givePermissionTo(['create weekly plan', 'create weekly report']);

        return $user;
    }

    private function createPeriod(
        int $year,
        int $weekNumber,
        string $start = '2026-03-02',
        string $end = '2026-03-08',
    ): WorkPeriod {
        return WorkPeriod::create([
            'year' => $year,
            'week_number' => $weekNumber,
            'week_start_date' => $start,
            'week_end_date' => $end,
            'plan_deadline' => Carbon::parse($start)->addDays(5)->toDateString(),
            'report_deadline' => Carbon::parse($start)->addDays(5)->toDateString(),
            'status' => WorkPeriod::STATUS_OPEN,
        ]);
    }

    private function createSubmittedReportWithAchievement(User $user, WorkPeriod $period, string $achievement): Document
    {
        Document::create([
            'user_id' => $user->id,
            'period_id' => $period->id,
            'type' => Document::TYPE_WEEKLY_PLAN,
            'state' => Document::STATE_SUBMITTED,
            'main_target' => 'Target',
            'content' => [
                'planned_activities' => [],
                'key_meetings' => [],
                'budget' => [],
            ],
        ]);

        return Document::create([
            'user_id' => $user->id,
            'period_id' => $period->id,
            'type' => Document::TYPE_WEEKLY_REPORT,
            'state' => Document::STATE_SUBMITTED,
            'content' => [
                'summary' => 'Summary',
                'target_accomplished_status' => 'completed',
                'activity_progress' => [],
                'key_achievements' => [
                    ['achievement' => $achievement],
                ],
                'key_meetings' => [],
                'challenges_mitigation' => [],
                'budget_statuses' => [],
            ],
        ]);
    }
}
