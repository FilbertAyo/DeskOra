<?php

namespace App\Services;

use App\Models\AnnualAchievementReminderConfig;
use App\Models\AnnualAchievementReportResponse;
use App\Models\User;
use App\Models\WeeklyReport;
use App\Models\WorkPeriod;
use App\Support\SchemaTables;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnnualAchievementReportService
{
    public const SESSION_SNOOZE_KEY = 'annual_achievement_report_snoozed_year';

    /**
     * @return Collection<int, array{week_number: int, week_start_date: string|null, week_end_date: string|null, date_range: string, achievements: list<string>}>
     */
    public function achievementsForUser(User $user, int $year): Collection
    {
        if (! SchemaTables::has('weekly_reports') || ! SchemaTables::has('weekly_report_achievements')) {
            return collect();
        }

        $reports = WeeklyReport::query()
            ->with([
                'period',
                'achievements' => fn ($query) => $query->orderBy('sort_order'),
            ])
            ->where('user_id', $user->id)
            ->where('state', 'submitted')
            ->whereHas('period', fn ($query) => $query->where('year', $year))
            ->get()
            ->sortBy(fn (WeeklyReport $report) => sprintf(
                '%04d-%s',
                (int) ($report->period?->week_number ?? 0),
                (string) ($report->period?->week_start_date?->toDateString() ?? ''),
            ))
            ->values();

        return $reports
            ->map(function (WeeklyReport $report) {
                $period = $report->period;
                $achievements = $report->achievements
                    ->map(fn ($row) => trim((string) $row->achievement))
                    ->filter(fn (string $text) => $text !== '')
                    ->values()
                    ->all();

                if ($achievements === []) {
                    return null;
                }

                $weekNumber = (int) ($period?->week_number ?? 0);
                $start = $period?->week_start_date;
                $end = $period?->week_end_date;

                return [
                    'week_number' => $weekNumber,
                    'week_start_date' => $start?->toDateString(),
                    'week_end_date' => $end?->toDateString(),
                    'date_range' => $period?->date_range ?? '',
                    'achievements' => $achievements,
                ];
            })
            ->filter()
            ->values();
    }

    public function buildPdf(User $user, int $year): Response|StreamedResponse
    {
        $weeks = $this->achievementsForUser($user, $year);
        $user->loadMissing(['department:id,name']);

        $pdf = Pdf::loadView('annual-achievement-report.pdf', [
            'user' => $user,
            'year' => $year,
            'weeks' => $weeks,
            'generatedAt' => now(),
            'departmentName' => $user->department?->name,
            'logoAbsolutePath' => app(SystemSettingService::class)->formsLogoAbsolutePath(),
        ])->setPaper('a4', 'portrait');

        $safeName = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) $user->name) ?: 'staff';

        return $pdf->download("annual_achievement_report_{$year}_{$safeName}.pdf");
    }

    public function markResponse(User $user, int $year, string $status): ?AnnualAchievementReportResponse
    {
        if (! SchemaTables::has('annual_achievement_report_responses')) {
            return null;
        }

        $allowed = [
            AnnualAchievementReportResponse::STATUS_GENERATED,
            AnnualAchievementReportResponse::STATUS_ALREADY_GENERATED,
        ];

        if (! in_array($status, $allowed, true)) {
            $status = AnnualAchievementReportResponse::STATUS_GENERATED;
        }

        return AnnualAchievementReportResponse::query()->updateOrCreate(
            [
                'user_id' => $user->id,
                'year' => $year,
            ],
            [
                'status' => $status,
            ]
        );
    }

    public function hasResponse(User $user, int $year): bool
    {
        if (! SchemaTables::has('annual_achievement_report_responses')) {
            return false;
        }

        return AnnualAchievementReportResponse::query()
            ->where('user_id', $user->id)
            ->where('year', $year)
            ->exists();
    }

    /**
     * @return array{year: int, startsOn: string, downloadUrl: string}|null
     */
    public function shouldShowReminder(User $user, ?Carbon $today = null): ?array
    {
        if (($user->status ?? '') !== 'active' || $user->isDemoViewer()) {
            return null;
        }

        if (! SchemaTables::has('annual_achievement_reminder_configs')) {
            return null;
        }

        $today ??= now();
        $config = $this->activeConfigForDate($today);

        if (! $config) {
            return null;
        }

        if ($this->isSnoozedForYear((int) $config->year)) {
            return null;
        }

        if ($this->hasResponse($user, (int) $config->year)) {
            return null;
        }

        return [
            'year' => (int) $config->year,
            'startsOn' => $config->starts_on->toDateString(),
            'downloadUrl' => route('annual-achievement-reports.self', ['year' => (int) $config->year]),
        ];
    }

    public function activeConfigForDate(?Carbon $today = null): ?AnnualAchievementReminderConfig
    {
        if (! SchemaTables::has('annual_achievement_reminder_configs')) {
            return null;
        }

        $today ??= now();

        return AnnualAchievementReminderConfig::query()
            ->where('is_active', true)
            ->whereDate('starts_on', '<=', $today->toDateString())
            ->orderByDesc('year')
            ->first();
    }

    public function resolveYear(?int $requestedYear = null): int
    {
        if ($requestedYear !== null && $requestedYear >= 2000 && $requestedYear <= 2100) {
            return $requestedYear;
        }

        $config = $this->activeConfigForDate();

        if ($config) {
            return (int) $config->year;
        }

        $latestConfig = SchemaTables::has('annual_achievement_reminder_configs')
            ? AnnualAchievementReminderConfig::query()->orderByDesc('year')->first()
            : null;

        if ($latestConfig) {
            return (int) $latestConfig->year;
        }

        return (int) now()->year;
    }

    public function snoozeForYear(int $year): void
    {
        Session::put(self::SESSION_SNOOZE_KEY, $year);
    }

    public function isSnoozedForYear(int $year): bool
    {
        return (int) Session::get(self::SESSION_SNOOZE_KEY, 0) === $year;
    }

    /**
     * @return list<array{id: string, name: string, title: string|null, department: string|null, status: string}>
     */
    public function staffOptionsForYear(int $year, ?string $search = null, int $limit = 30): array
    {
        if (! SchemaTables::has('weekly_reports')) {
            return [];
        }

        $query = User::query()
            ->with(['department:id,name'])
            ->whereHas('weeklyReports', function ($reportQuery) use ($year) {
                $reportQuery
                    ->where('state', 'submitted')
                    ->whereHas('period', fn ($periodQuery) => $periodQuery->where('year', $year));
            })
            ->orderBy('name');

        if ($search !== null && trim($search) !== '') {
            $term = '%'.trim($search).'%';
            $query->where(function ($inner) use ($term) {
                $inner->where('name', 'like', $term)
                    ->orWhere('email', 'like', $term)
                    ->orWhere('title', 'like', $term);
            });
        }

        return $query
            ->limit($limit)
            ->get(['id', 'name', 'title', 'status', 'department_id'])
            ->map(fn (User $user) => [
                'id' => (string) $user->id,
                'name' => (string) $user->name,
                'title' => $user->title,
                'department' => $user->department?->name,
                'status' => (string) ($user->status ?? 'active'),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<int>
     */
    public function availableYears(): array
    {
        $years = collect();

        if (SchemaTables::has('work_periods')) {
            $years = $years->merge(
                WorkPeriod::query()->select('year')->distinct()->pluck('year')
            );
        }

        if (SchemaTables::has('annual_achievement_reminder_configs')) {
            $years = $years->merge(
                AnnualAchievementReminderConfig::query()->pluck('year')
            );
        }

        $years = $years
            ->merge([(int) now()->year])
            ->map(fn ($year) => (int) $year)
            ->unique()
            ->sortDesc()
            ->values();

        return $years->all();
    }

    public function upsertReminderConfig(int $year, Carbon|string $startsOn, bool $isActive): AnnualAchievementReminderConfig
    {
        if (! SchemaTables::has('annual_achievement_reminder_configs')) {
            abort(503, 'Annual achievement reminder configuration is unavailable.');
        }

        $startsOnDate = $startsOn instanceof Carbon
            ? $startsOn->toDateString()
            : Carbon::parse($startsOn)->toDateString();

        $config = AnnualAchievementReminderConfig::query()->updateOrCreate(
            ['year' => $year],
            [
                'starts_on' => $startsOnDate,
                'is_active' => $isActive,
            ]
        );

        SchemaTables::forget('annual_achievement_reminder_configs');

        return $config;
    }

    public function configForYear(int $year): ?AnnualAchievementReminderConfig
    {
        if (! SchemaTables::has('annual_achievement_reminder_configs')) {
            return null;
        }

        return AnnualAchievementReminderConfig::query()->where('year', $year)->first();
    }
}
