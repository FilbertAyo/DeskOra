<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\User;
use App\Models\WeeklyPlanMeeting;
use App\Models\WeeklyReportMeeting;
use App\Models\WorkPeriod;
use App\Services\ActionLogProgressService;
use App\Services\Documents\DocumentContentAssembler;
use App\Services\Documents\DocumentDomainSyncService;
use App\Services\Documents\DocumentListingService;
use App\Services\Documents\WeeklyBudgetReviewService;
use App\Services\ManagementTaskAssignmentService;
use App\Services\MonthlyReportYearPlanActivities;
use App\Services\WeeklyActivityAssignmentService;
use App\Services\WeeklyBudgetNotificationService;
use App\Services\WeeklySubmissionReminderService;
use App\Services\WorkflowEmailNotificationService;
use App\Services\WorkPeriodService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class DocumentController extends Controller
{
    public function __construct(
        protected readonly WorkPeriodService $workPeriodService,
        protected readonly WeeklySubmissionReminderService $weeklySubmissionReminderService,
        protected readonly WeeklyActivityAssignmentService $weeklyActivityAssignmentService,
        protected readonly ManagementTaskAssignmentService $managementTaskAssignmentService,
        protected readonly WorkflowEmailNotificationService $workflowEmailNotificationService,
        protected readonly WeeklyBudgetNotificationService $weeklyBudgetNotificationService,
        protected readonly DocumentListingService $documentListingService,
        protected readonly WeeklyBudgetReviewService $weeklyBudgetReviewService,
        protected readonly DocumentDomainSyncService $documentDomainSyncService,
        protected readonly ActionLogProgressService $actionLogProgressService,
    ) {}

    /**
     * @param  Collection<int, Document>  $weeklyDocs
     * @return Collection<int, array<string, mixed>>
     */
    protected function buildWeeklyRowsForIndex(Collection $weeklyDocs): Collection
    {
        return $this->documentListingService->buildWeeklyRowsForIndex($weeklyDocs);
    }

    /**
     * @param  Collection<int, Document>  $weeklyDocs
     * @return Collection<int, User>
     */
    protected function resolveWeeklyDocSharedUsersForIndex(?Document $doc, Collection $weeklyDocs): Collection
    {
        return $this->documentListingService->resolveWeeklyDocSharedUsersForIndex($doc, $weeklyDocs);
    }

    /**
     * @return Collection<int, User>
     */
    protected function explicitWeeklyDocSharedUsersForIndex(?Document $doc): Collection
    {
        return $this->documentListingService->explicitWeeklyDocSharedUsersForIndex($doc);
    }

    /**
     * @return Collection<int, mixed>
     */
    protected function assignedWeeklyActivitiesForWeeklyPlanDocument(Document $document): Collection
    {
        if ($document->type !== Document::TYPE_WEEKLY_PLAN || ! $document->period_id) {
            return collect();
        }

        $document->loadMissing('sharedUsers:id');
        $planParticipantIds = collect($document->allEditableUserIds())
            ->map(static fn ($id) => (string) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        return $this->weeklyActivityAssignmentService->assignmentsForUsers(
            $planParticipantIds,
            (string) $document->period_id
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function managementAssignedTasksForDocument(Document $document): array
    {
        if (! $document->period_id) {
            return [];
        }

        if ($document->type === Document::TYPE_WEEKLY_PLAN) {
            $document->loadMissing('sharedUsers:id');
            $participantIds = collect($document->allEditableUserIds())
                ->map(static fn ($id) => (string) $id)
                ->filter()
                ->unique()
                ->values()
                ->all();

            return $this->managementTaskAssignmentService
                ->forAssignees($participantIds, (string) $document->period_id)
                ->map(fn ($recipient) => $this->managementTaskAssignmentService->recipientPlanPayload($recipient))
                ->values()
                ->all();
        }

        if ($document->type === Document::TYPE_WEEKLY_REPORT) {
            return $this->managementTaskAssignmentService
                ->forAssignee((string) $document->user_id, (string) $document->period_id)
                ->map(fn ($recipient) => $this->managementTaskAssignmentService->recipientPlanPayload($recipient))
                ->values()
                ->all();
        }

        return [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function managementAssignedTasksForUserPeriod(string $userId, ?string $periodId): array
    {
        if (! $periodId) {
            return [];
        }

        return $this->managementTaskAssignmentService
            ->forAssignee($userId, $periodId)
            ->map(fn ($recipient) => $this->managementTaskAssignmentService->recipientPlanPayload($recipient))
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>|null  $rows
     */
    protected function syncManagementTaskProgressFromReport(Document $document, ?array $rows = null): void
    {
        if ($document->type !== Document::TYPE_WEEKLY_REPORT) {
            return;
        }

        if ($rows === null) {
            $content = is_array($document->content) ? $document->content : [];
            $rows = is_array($content['management_task_progress'] ?? null)
                ? $content['management_task_progress']
                : [];
        }

        $this->managementTaskAssignmentService->syncRecipientProgressFromReport(
            (string) $document->id,
            (string) $document->user_id,
            $rows
        );
    }

    /**
     * Employee dashboard - Show pending submissions and history
     */
    public function employeeDashboard(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        // Allow users who can create documents (have initial permissions)
        // Restrict users who only have approval/view permissions
        $canCreateDocs = $user->hasAnyPermission([
            'create weekly plan',
            'create weekly report',
            'create monthly report',
            'create action logs',
        ]);

        if (! $canCreateDocs && ! $user->hasPermissionTo('approve documents')) {
            abort(403, 'Unauthorized access. This dashboard is for document creators only.');
        }

        $availableTypes = Document::getAvailableTypesForUser($user);
        $currentPeriod = $this->workPeriodService->periodForWeeklyReportSubmission();
        $nextPeriod = $this->workPeriodService->periodForWeeklyPlanSubmission();

        $periodFilterId = $request->input('period_id');
        $periodOptions = WorkPeriod::orderBy('year', 'desc')
            ->orderBy('week_number', 'desc')
            ->take(20)
            ->get();

        $deadlineStatuses = $this->workPeriodService->deadlineStatusesForUi($currentPeriod, $nextPeriod);

        // Get pending submissions (draft documents)
        $pendingDocumentsQuery = Document::query()
            ->forOwnerOrSharedUser($user->id)
            ->drafts()
            ->latest();

        $allDocumentsQuery = Document::query()
            ->forOwnerOrSharedUser($user->id)
            ->latest();

        if ($periodFilterId) {
            $pendingDocumentsQuery->where('period_id', $periodFilterId);
            $allDocumentsQuery->where('period_id', $periodFilterId);
        }

        $pendingDocuments = $pendingDocumentsQuery->get();

        // Get all documents (history)
        $allDocuments = $allDocumentsQuery->get();

        // Group pending by type for better organization
        $pendingByType = [
            'weekly_plan' => $pendingDocuments->where('type', Document::TYPE_WEEKLY_PLAN),
            'weekly_report' => $pendingDocuments->where('type', Document::TYPE_WEEKLY_REPORT),
            'monthly_report' => $pendingDocuments->where('type', Document::TYPE_MONTHLY_REPORT),
        ];

        // Statistics
        $stats = [
            'total_pending' => $pendingDocuments->count(),
            'total_submitted' => $allDocuments->where('state', Document::STATE_SUBMITTED)->count(),
            'weekly_plan_pending' => $pendingByType['weekly_plan']->count(),
            'weekly_report_pending' => $pendingByType['weekly_report']->count(),
            'monthly_report_pending' => $pendingByType['monthly_report']->count(),
        ];

        $periodInfo = [
            'current' => $currentPeriod,
            'next' => $nextPeriod,
        ];

        $timelineData = WorkPeriod::orderBy('year', 'desc')
            ->orderBy('week_number', 'desc')
            ->take(6)
            ->get()
            ->map(function ($period) use ($user) {
                $plan = Document::query()
                    ->forOwnerOrSharedUser($user->id)
                    ->where('period_id', $period->id)
                    ->where('type', Document::TYPE_WEEKLY_PLAN)
                    ->orderByRaw('CASE WHEN state = ? THEN 0 ELSE 1 END', [Document::STATE_SUBMITTED])
                    ->latest('id')
                    ->first();

                $report = Document::query()
                    ->forOwnerOrSharedUser($user->id)
                    ->where('period_id', $period->id)
                    ->where('type', Document::TYPE_WEEKLY_REPORT)
                    ->orderByRaw('CASE WHEN state = ? THEN 0 ELSE 1 END', [Document::STATE_SUBMITTED])
                    ->latest('id')
                    ->first();

                return [
                    'period' => $period,
                    'plan' => $plan,
                    'report' => $report,
                    'plan_status' => $plan?->state ?? 'missing',
                    'report_status' => $report?->state ?? 'missing',
                ];
            })
            ->sortByDesc(fn ($entry) => $entry['period']->week_start_date)
            ->values();

        $selectedPeriod = $periodOptions->firstWhere('id', $periodFilterId);

        return Inertia::render('Documents/EmployeeDashboard', [
            'pendingDocuments' => $pendingDocuments,
            'allDocuments' => $allDocuments,
            'pendingByType' => $pendingByType,
            'stats' => $stats,
            'periodInfo' => $periodInfo,
            'deadlineStatuses' => $deadlineStatuses,
            'availableTypes' => $availableTypes,
            'periodOptions' => $periodOptions,
            'selectedPeriod' => $selectedPeriod,
            'periodFilterId' => $periodFilterId,
            'timelineData' => $timelineData,
        ]);
    }

    protected function resolveWeeklyBudgetReviewDefaultPeriod(Request $request): ?WorkPeriod
    {
        return $this->weeklyBudgetReviewService->resolveWeeklyBudgetReviewDefaultPeriod($request);
    }

    protected function buildWeeklyBudgetReviewQuery(Request $request, ?WorkPeriod $defaultPeriod, ?string $statusFilter)
    {
        return $this->weeklyBudgetReviewService->buildWeeklyBudgetReviewQuery($request, $defaultPeriod, $statusFilter);
    }

    protected function weeklyBudgetReviewFilterSummary(Request $request, ?WorkPeriod $defaultPeriod, ?string $statusFilter): array
    {
        return $this->weeklyBudgetReviewService->weeklyBudgetReviewFilterSummary($request, $defaultPeriod, $statusFilter);
    }

    protected function weeklyBudgetReviewExportFilename(string $extension, array $filterSummary): string
    {
        return $this->weeklyBudgetReviewService->weeklyBudgetReviewExportFilename($extension, $filterSummary);
    }

    /**
     * Group budget documents by department -> staff -> budget items for the review UI.
     *
     * @return array<string, array{department_name: string, department_id: string|null, requested_total: float, provided_total: float, staff: array}>
     */
    protected function groupBudgetDocumentsByDepartment(\Illuminate\Support\Collection $documents, ?User $viewer = null, ?string $statusFilter = null): array
    {
        return $this->weeklyBudgetReviewService->groupBudgetDocumentsByDepartment($documents, $viewer, $statusFilter);
    }

    /**
     * Compute aggregate stats across multiple budget documents.
     */
    protected function computeBudgetStats(\Illuminate\Support\Collection $documents): array
    {
        return $this->weeklyBudgetReviewService->computeBudgetStats($documents);
    }

    protected function resolveBudgetApprovalActionStage(string $currentStage, User $user): ?string
    {
        return \App\Support\WeeklyBudgetApprovalFlow::resolveNextActionStage($currentStage, $user);
    }

    protected function stageAfterAction(string $actionStage, string $decision): string
    {
        if ($decision === Document::BUDGET_REVIEW_REJECTED) {
            return Document::BUDGET_REVIEW_STAGE_REJECTED;
        }

        return match ($actionStage) {
            'review' => Document::BUDGET_REVIEW_STAGE_REVIEWED,
            'approve' => Document::BUDGET_REVIEW_STAGE_APPROVED,
            'authorize' => Document::BUDGET_REVIEW_STAGE_AUTHORIZED,
            default => Document::BUDGET_REVIEW_STAGE_PENDING,
        };
    }

    protected function determinePlanBudgetReviewStatus(array $summary): string
    {
        if ($summary['all_completed'] ?? false) {
            return Document::BUDGET_REVIEW_COMPLETED;
        }
        if ($summary['all_approved']) {
            return Document::BUDGET_REVIEW_APPROVED;
        }
        if ($summary['all_rejected']) {
            return Document::BUDGET_REVIEW_REJECTED;
        }
        if ($summary['pending'] === 0 && $summary['items_total'] > 0) {
            return Document::BUDGET_REVIEW_APPROVED;
        }

        return Document::BUDGET_REVIEW_PENDING;
    }

    protected function resolvePlanBudgetReviewStatus(array $summary, ?string $currentStatus = null): string
    {
        if ($currentStatus === Document::BUDGET_REVIEW_COMPLETED) {
            return Document::BUDGET_REVIEW_COMPLETED;
        }

        return $this->determinePlanBudgetReviewStatus($summary);
    }

    /**
     * Build document_id => latest rejection reason map for visible documents.
     */
    protected function getReturnedDocumentMapForIds(array $documentIds): array
    {
        return $this->documentListingService->getReturnedDocumentMapForIds($documentIds);
    }

    protected function budgetReviewDefaultsForWeeklyPlan(?array $content, ?array $existingReviewItems = null, ?Document $existingDocument = null): array
    {
        if (! $this->templateHasBudgetRows($content)) {
            return [
                'budget_review_status' => null,
                'budget_reviewed_by' => null,
                'budget_reviewed_at' => null,
                'budget_provided_amount' => null,
                'budget_review_note' => null,
                'budget_review_items' => null,
            ];
        }

        // Build initial per-item review entries, preserving existing decisions if UIDs match
        $existingByUid = [];
        if (is_array($existingReviewItems)) {
            foreach ($existingReviewItems as $row) {
                if (is_array($row) && ! empty($row['budget_uid'])) {
                    $existingByUid[(string) $row['budget_uid']] = $row;
                }
            }
        }

        $budgetRows = $content['budget'] ?? [];
        $itemReviews = [];
        foreach ($budgetRows as $budgetRow) {
            if (! is_array($budgetRow)) {
                continue;
            }
            $uid = trim((string) ($budgetRow['budget_uid'] ?? ''));
            if ($uid === '') {
                continue;
            }

            if (isset($existingByUid[$uid])) {
                $itemReviews[] = $existingByUid[$uid];
            } else {
                $itemReviews[] = [
                    'budget_uid' => $uid,
                    'decision' => Document::BUDGET_REVIEW_PENDING,
                    'provided_amount' => 0,
                    'note' => null,
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                ];
            }
        }

        $keepCompleted = $existingDocument?->budget_review_status === Document::BUDGET_REVIEW_COMPLETED;

        return [
            'budget_review_status' => $keepCompleted
                ? Document::BUDGET_REVIEW_COMPLETED
                : Document::BUDGET_REVIEW_PENDING,
            'budget_reviewed_by' => $keepCompleted ? $existingDocument->budget_reviewed_by : null,
            'budget_reviewed_at' => $keepCompleted ? $existingDocument->budget_reviewed_at : null,
            'budget_provided_amount' => $keepCompleted ? $existingDocument->budget_provided_amount : null,
            'budget_review_note' => $keepCompleted ? $existingDocument->budget_review_note : null,
            'budget_review_items' => $itemReviews,
        ];
    }

    private const MONTHLY_IMPLEMENTATION_STATUSES = [
        'Not started',
        'In progress',
        'Completed',
        'Deferred',
        'Not applicable',
    ];

    protected function withEffectiveWeeklyReportCollaborators($documents, User $viewer)
    {
        return collect($documents)->map(function (Document $document) use ($viewer) {
            $effectiveSharedUsers = $document->sharedUsers;

            if ($document->type === Document::TYPE_WEEKLY_REPORT && $effectiveSharedUsers->isEmpty() && $document->period_id) {
                $relatedPlan = Document::findWeeklyPlanForUserAndPeriod($document->period_id, (string) $viewer->id);
                if ($relatedPlan) {
                    $relatedPlan->loadMissing(['user:id,name', 'sharedUsers:id,name']);
                    $effectiveSharedUsers = $relatedPlan->sharedUsers
                        ->push($relatedPlan->user)
                        ->filter(fn ($member) => $member && (string) $member->id !== (string) $document->user_id)
                        ->unique('id')
                        ->values();
                }
            }

            $document->setRelation('effectiveSharedUsers', $effectiveSharedUsers);

            return $document;
        });
    }

    protected function shareableDepartmentUsersFor(User $owner)
    {
        if (! $owner->department_id) {
            return collect();
        }

        return User::query()
            ->active()
            ->select('id', 'name')
            ->where('department_id', $owner->department_id)
            ->where('id', '!=', $owner->id)
            ->orderBy('name')
            ->get();
    }

    protected function teamUsersForSelection()
    {
        return User::query()
            ->active()
            ->select('id', 'name')
            ->orderBy('name')
            ->get();
    }

    protected function activeUserIdRule(): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists('users', 'id')->where(static fn ($query) => $query->where('status', 'active'));
    }

    /**
     * @return array<int, string>
     */
    protected function weeklyReportSharedUserIdsFromPlanContext(User $actingUser, ?string $periodId): array
    {
        if (! $periodId) {
            return [];
        }

        $plan = Document::findWeeklyPlanForUserAndPeriod($periodId, (string) $actingUser->id);
        if (! $plan) {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn ($id) => (string) $id,
            $plan->allEditableUserIds()
        )));
    }

    /**
     * @return array<int, string>
     */
    protected function extractRequestedSharedUserIds(Request $request): array
    {
        $rawIds = $request->input('shared_user_ids', []);
        if (! is_array($rawIds)) {
            return [];
        }

        $normalized = array_map(static fn ($id) => trim((string) $id), $rawIds);
        $normalized = array_values(array_filter($normalized, static fn ($id) => $id !== ''));

        return array_values(array_unique($normalized));
    }

    /**
     * @param  array<int, string>  $sharedUserIds
     * @return array<int, string>
     */
    protected function validateSharedMembersWithinDepartment(User $owner, array $sharedUserIds): array
    {
        if ($sharedUserIds === []) {
            return [];
        }

        $sharedUserIds = array_values(array_filter(
            $sharedUserIds,
            static fn ($id) => $id !== '' && $id !== (string) $owner->id
        ));

        if ($sharedUserIds === []) {
            return [];
        }

        if (! $owner->department_id) {
            throw ValidationException::withMessages([
                'shared_user_ids' => 'You can only share weekly documents after you are assigned to a department.',
            ]);
        }

        $validIds = User::query()
            ->whereIn('id', $sharedUserIds)
            ->where('department_id', $owner->department_id)
            ->pluck('id')
            ->map(static fn ($id) => (string) $id)
            ->all();

        if (count($validIds) !== count($sharedUserIds)) {
            throw ValidationException::withMessages([
                'shared_user_ids' => 'Selected staff must belong to your department.',
            ]);
        }

        return $validIds;
    }

    /**
     * @param  array<int, string>  $memberIds
     */
    protected function firstCollaborationConflictMessage(
        ?string $periodId,
        string $type,
        array $memberIds,
        ?string $excludeDocumentId = null
    ): ?string {
        if (! $periodId || ! Document::supportsSharedEditing($type) || $memberIds === []) {
            return null;
        }

        $query = Document::query()
            ->with(['user:id,name', 'sharedUsers:id,name'])
            ->where('period_id', $periodId)
            ->where('type', $type)
            ->where(function ($nested) use ($memberIds) {
                $nested->whereIn('user_id', $memberIds)
                    ->orWhereHas('sharedUsers', function ($sharedUsers) use ($memberIds) {
                        $sharedUsers->whereIn('users.id', $memberIds);
                    });
            });

        if ($excludeDocumentId) {
            $query->where('id', '!=', $excludeDocumentId);
        }

        /** @var Document|null $conflict */
        $conflict = $query->first();
        if (! $conflict) {
            return null;
        }

        $ownerName = $conflict->user?->name ?? 'another staff member';
        $typeLabel = $type === Document::TYPE_WEEKLY_PLAN ? 'weekly plan' : 'weekly report';

        return "A {$typeLabel} collaboration already exists for this week with {$ownerName}. Open that document instead of creating a new group.";
    }

    /**
     * @param  array<int, string>  $sharedUserIds
     */
    protected function syncDocumentShares(Document $document, array $sharedUserIds, User $actor): void
    {
        $weeklyPlanId = null;
        $weeklyReportId = null;
        if ($document->type === Document::TYPE_WEEKLY_PLAN) {
            $weeklyPlanId = (string) $document->id;
        } elseif ($document->type === Document::TYPE_WEEKLY_REPORT) {
            $weeklyReportId = (string) $document->id;
        }

        $desiredIds = array_values(array_unique(array_filter(
            array_map(static fn ($id) => trim((string) $id), $sharedUserIds),
            static fn ($id) => $id !== '' && $id !== (string) $document->user_id
        )));

        $existingIds = $document->sharedUsers()
            ->pluck('users.id')
            ->map(static fn ($id) => (string) $id)
            ->all();

        $document->sharedUsers()->sync($desiredIds);

        $addedIds = array_values(array_diff($desiredIds, $existingIds));
        $removedIds = array_values(array_diff($existingIds, $desiredIds));
        if ($addedIds === [] && $removedIds === []) {
            return;
        }

        $now = now();
        $events = [];
        foreach ($addedIds as $targetUserId) {
            $events[] = [
                'weekly_plan_id' => $weeklyPlanId,
                'weekly_report_id' => $weeklyReportId,
                'actor_user_id' => $actor->id,
                'target_user_id' => $targetUserId,
                'event_type' => Document::SHARE_EVENT_ADDED,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach ($removedIds as $targetUserId) {
            $events[] = [
                'weekly_plan_id' => $weeklyPlanId,
                'weekly_report_id' => $weeklyReportId,
                'actor_user_id' => $actor->id,
                'target_user_id' => $targetUserId,
                'event_type' => Document::SHARE_EVENT_REMOVED,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('document_share_events')->insert($events);
    }

    /**
     * Newest work period first, then last update as tiebreaker.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\Document>  $query
     */
    protected function applyWeeklyListSortForUser($query, User $user): void
    {
        $this->documentListingService->applyWeeklyListSortForUser($query, $user);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{planned: list<array<string, mixed>>, off_plan: list<array<string, mixed>>, month_summary: string}
     */
    protected function normalizeMonthlyReportContent(
        User $owner,
        int $calendarYear,
        int $month,
        array $input,
        string $action
    ): array {
        $activities = MonthlyReportYearPlanActivities::plannedForUserMonth($owner, $calendarYear, $month);
        $rawPlanned = collect($input['planned'] ?? [])->keyBy(fn ($r) => (int) (is_array($r) ? ($r['year_plan_activity_id'] ?? 0) : 0));

        $planned = [];
        foreach ($activities as $act) {
            $row = $rawPlanned->get($act->id);
            if (! is_array($row)) {
                $row = [];
            }
            $status = $row['implementation_status'] ?? 'Not started';
            if (! in_array($status, self::MONTHLY_IMPLEMENTATION_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'content.planned' => 'Invalid implementation status for a year plan activity.',
                ]);
            }
            $planned[] = [
                'year_plan_activity_id' => $act->id,
                'implementation_status' => $status,
                'achievements' => $this->clipString(trim((string) ($row['achievements'] ?? '')), 5000),
                'challenges' => $this->clipString(trim((string) ($row['challenges'] ?? '')), 5000),
                'next_steps' => $this->clipString(trim((string) ($row['next_steps'] ?? '')), 4000),
            ];
        }

        $offPlan = [];
        foreach ($input['off_plan'] ?? [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $title = trim((string) ($row['title'] ?? ''));
            $description = trim((string) ($row['description'] ?? ''));
            if ($title === '' && $description === '') {
                continue;
            }
            $offPlan[] = [
                'title' => $this->clipString($title, 500),
                'description' => $this->clipString($description, 4000),
                'status' => $this->clipString(trim((string) ($row['status'] ?? '')), 100),
                'notes' => $this->clipString(trim((string) ($row['notes'] ?? '')), 4000),
            ];
        }

        $summary = $this->clipString(trim((string) ($input['month_summary'] ?? '')), 10000);

        if ($action === 'submit') {
            if ($planned !== []) {
                foreach ($planned as $p) {
                    $idle = $p['implementation_status'] === 'Not started'
                        && $p['achievements'] === ''
                        && $p['challenges'] === ''
                        && $p['next_steps'] === '';
                    if ($idle) {
                        throw ValidationException::withMessages([
                            'content.planned' => 'For each year plan activity, select a status or describe achievements, challenges, or next steps.',
                        ]);
                    }
                }
            } elseif ($summary === '' && $offPlan === []) {
                throw ValidationException::withMessages([
                    'content.month_summary' => 'Add a month summary, off-plan work, or assign sub-departments with planned activities for this month in the year plan.',
                ]);
            }
        }

        return [
            'planned' => $planned,
            'off_plan' => $offPlan,
            'month_summary' => $summary,
        ];
    }

    protected function clipString(string $value, int $max): string
    {
        if ($max <= 0) {
            return '';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr') && mb_strlen($value) > $max) {
            return mb_substr($value, 0, $max);
        }

        return strlen($value) > $max ? substr($value, 0, $max) : $value;
    }

    /**
     * Normalize + trim template payload before saving.
     * - removes empty rows so weekly_report budget loads cleanly
     * - trims string values to reduce accidental whitespace-only entries
     */
    protected function normalizeTemplateContent(array $content, string $type): array
    {
        $content = $this->trimDeep($content);

        if ($type === Document::TYPE_WEEKLY_PLAN) {
            $objective = is_array($content['objective'] ?? null) ? $content['objective'] : [];
            $reflectionProgress = $this->clipString(trim((string) ($objective['reflection_progress'] ?? '')), 4000);
            $description = $this->clipString(trim((string) ($objective['description'] ?? '')), 2000);
            $content['objective'] = array_filter([
                'description' => $description,
                'reflection_progress' => $reflectionProgress,
            ], static fn ($value) => is_string($value) ? $value !== '' : $value !== null);

            // Expand multi-day draft rows (days[]) into one row per weekday, then
            // keep only "complete" activity rows (Day + Activity).
            $plannedActivities = is_array($content['planned_activities'] ?? null) ? $content['planned_activities'] : [];
            $plannedActivities = $this->expandWeeklyPlanActivityDays($plannedActivities);
            $content['planned_activities'] = array_values(array_filter($plannedActivities, function ($row) {
                if (! is_array($row)) {
                    return false;
                }

                $day = trim((string) ($row['day'] ?? ''));
                $activity = trim((string) ($row['activity'] ?? ''));

                // Treat blank rows as empty.
                if ($day === '' && $activity === '') {
                    return false;
                }

                // Discard incomplete rows; they should be caught by validation anyway.
                return $day !== '' && $activity !== '';
            }));
            $content['planned_activities'] = $this->dedupeWeeklyPlanPlannedActivities($content['planned_activities']);
            $content = app(DocumentContentAssembler::class)->normalizeWeeklyPlanContent($content);
            $content['planned_activities'] = $this->ensureWeeklyPlanActivityUids($content['planned_activities']);

            $content['key_meetings'] = $this->filterNonEmptyRows(
                $content['key_meetings'] ?? [],
                ['date', 'meeting', 'participant_user_ids', 'participants', 'location', 'reactions_notes']
            );
            $content['key_meetings'] = array_values(array_map(function ($row) {
                if (! is_array($row)) {
                    return [];
                }

                $participantIds = is_array($row['participant_user_ids'] ?? null)
                    ? $row['participant_user_ids']
                    : [];
                $row['participant_user_ids'] = array_values(array_unique(array_filter(array_map(
                    static fn ($id) => trim((string) $id),
                    $participantIds
                ))));
                $uid = trim((string) ($row['meeting_uid'] ?? ''));
                if ($uid === '') {
                    $row['meeting_uid'] = (string) Str::ulid();
                }

                return $row;
            }, $content['key_meetings']));

            $content['budget'] = $this->filterNonEmptyRows(
                $content['budget'] ?? [],
                ['item', 'description_purpose', 'unit', 'amount']
            );
            $content['budget'] = $this->ensureBudgetRowUids($content['budget']);
        }

        if ($type === Document::TYPE_WEEKLY_REPORT) {
            $content = app(DocumentContentAssembler::class)->normalizeWeeklyReportContent($content);

            $content['key_achievements'] = array_values(array_filter(array_map(function ($item) {
                if (is_string($item)) {
                    $text = trim($item);

                    return $text !== '' ? $text : null;
                }

                if (is_array($item)) {
                    $text = trim((string) ($item['achievement'] ?? ''));

                    return $text !== '' ? $text : null;
                }

                return null;
            }, is_array($content['key_achievements'] ?? null) ? $content['key_achievements'] : [])));

            $content['key_meetings'] = $this->filterNonEmptyRows(
                $content['key_meetings'] ?? [],
                ['date', 'meeting', 'participant_user_ids', 'status', 'location', 'reactions_notes']
            );
            $content['key_meetings'] = array_values(array_map(function ($row) {
                if (! is_array($row)) {
                    return [];
                }

                $participantIds = is_array($row['participant_user_ids'] ?? null)
                    ? $row['participant_user_ids']
                    : [];
                $row['participant_user_ids'] = array_values(array_unique(array_filter(array_map(
                    static fn ($id) => trim((string) $id),
                    $participantIds
                ))));
                $row['status'] = trim((string) ($row['status'] ?? ''));
                $row['date'] = $this->formatMeetingDateField($row['date'] ?? '');

                return $row;
            }, $content['key_meetings']));

            $content['activity_progress'] = $this->filterNonEmptyRows(
                $content['activity_progress'] ?? [],
                ['activity_output', 'off_plan_activity', 'progress', 'remarks_challenges', 'next_step']
            );
            $content['activity_progress'] = array_values(array_map(function ($row) {
                if (! is_array($row)) {
                    return [];
                }

                $activityOutput = trim((string) ($row['activity_output'] ?? ''));
                $offPlanActivity = trim((string) ($row['off_plan_activity'] ?? ''));
                if ($activityOutput !== '__off_plan__') {
                    $offPlanActivity = '';
                }
                $progress = trim((string) ($row['progress'] ?? ''));
                $row['carry_to_next_plan'] = in_array($progress, ['Partially done', 'Done and carry'], true);

                $row['activity_output'] = $activityOutput;
                $row['off_plan_activity'] = $offPlanActivity;

                return $row;
            }, $content['activity_progress']));

            $content['challenges_mitigation'] = $this->filterNonEmptyRows(
                $content['challenges_mitigation'] ?? [],
                ['challenge', 'action_taken_planned']
            );

            unset($content['lessons_recommendations']);

            $content['budget_statuses'] = $this->filterNonEmptyRows(
                $content['budget_statuses'] ?? [],
                ['budget_uid', 'status', 'notes']
            );

            $managementTaskProgress = is_array($content['management_task_progress'] ?? null)
                ? $content['management_task_progress']
                : [];
            $content['management_task_progress'] = array_values(array_filter(array_map(function ($row) {
                if (! is_array($row)) {
                    return null;
                }

                $recipientId = trim((string) ($row['management_task_recipient_id'] ?? ''));
                if ($recipientId === '') {
                    return null;
                }

                $progress = trim((string) ($row['progress'] ?? ''));
                if ($progress !== '' && ! in_array($progress, [
                    'Not started',
                    'In progress',
                    'Done',
                    'Partially done',
                ], true)) {
                    $progress = '';
                }

                return [
                    'management_task_recipient_id' => $recipientId,
                    'task_id' => trim((string) ($row['task_id'] ?? '')),
                    'title' => trim((string) ($row['title'] ?? '')),
                    'description' => trim((string) ($row['description'] ?? '')),
                    'deadline' => trim((string) ($row['deadline'] ?? '')) ?: null,
                    'assigned_by' => trim((string) ($row['assigned_by'] ?? '')),
                    'status' => trim((string) ($row['status'] ?? '')),
                    'progress' => $progress,
                    'report_feedback' => trim((string) ($row['report_feedback'] ?? '')),
                ];
            }, $managementTaskProgress)));
        }

        return $content;
    }

    /**
     * Weekly-plan planned activities must be either completely empty or contain both:
     * - day
     * - activity
     *
     * For submit we also require at least one complete activity row.
     *
     * @param  array<string,mixed>  $content
     */
    protected function validateWeeklyPlanPlannedActivities(array $content, string $action): void
    {
        $plannedActivities = is_array($content['planned_activities'] ?? null)
            ? $content['planned_activities']
            : [];

        if (! is_array($plannedActivities)) {
            $plannedActivities = [];
        }

        $messages = [];
        $completeRows = 0;

        foreach ($plannedActivities as $idx => $row) {
            if (! is_array($row)) {
                continue;
            }

            $day = trim((string) ($row['day'] ?? ''));
            $days = [];
            if (is_array($row['days'] ?? null)) {
                foreach ($row['days'] as $candidate) {
                    $candidate = trim((string) $candidate);
                    if (in_array($candidate, ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'], true)) {
                        $days[] = $candidate;
                    }
                }
            }
            $hasDay = $day !== '' || $days !== [];
            $activity = trim((string) ($row['activity'] ?? ''));
            $location = trim((string) ($row['location'] ?? ''));
            $notes = trim((string) ($row['notes_inclusion'] ?? ''));

            $teamIds = is_array($row['team_member_ids'] ?? null) ? $row['team_member_ids'] : [];
            $teamIds = array_values(array_filter(array_map(static fn ($id) => trim((string) $id), $teamIds), static fn ($id) => $id !== ''));

            $hasAny =
                $hasDay
                || $activity !== ''
                || $location !== ''
                || $notes !== ''
                || $teamIds !== [];

            if (! $hasAny) {
                continue;
            }

            if (! $hasDay || $activity === '') {
                // Drafts are allowed to be incomplete; we rely on normalization
                // to discard half-filled rows. Submitting should be strict.
                if ($action === 'submit') {
                    $rowNo = is_numeric($idx) ? ((int) $idx + 1) : $idx;
                    $messages["content.planned_activities.$idx.day"] = "Activity row {$rowNo} requires both Day and Activity.";
                }

                continue;
            }

            $completeRows++;
        }

        if ($action === 'submit' && $completeRows === 0) {
            $messages['content.planned_activities'] = 'Please add at least one activity (Day + Activity text) before submitting.';
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    /**
     * @param  array<string, mixed>  $existingRow
     * @param  array<string, mixed>  $defaults
     */
    protected function preferWeeklyReportMeetingField(array $existingRow, array $defaults, string $field): string
    {
        $existingValue = trim((string) ($existingRow[$field] ?? ''));
        if ($existingValue !== '') {
            return $field === 'date' ? $this->formatMeetingDateField($existingValue) : $existingValue;
        }

        $defaultValue = trim((string) ($defaults[$field] ?? ''));

        return $field === 'date' ? $this->formatMeetingDateField($defaultValue) : $defaultValue;
    }

    protected function formatMeetingDateField(mixed $date): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        if ($date instanceof \Carbon\CarbonInterface) {
            return $date->toDateString();
        }

        $trimmed = trim((string) $date);
        if ($trimmed === '') {
            return '';
        }

        try {
            return \Carbon\Carbon::parse($trimmed)->toDateString();
        } catch (\Throwable) {
            return $trimmed;
        }
    }

    /**
     * Staff cannot set budget status or notes when creating a weekly report.
     *
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    protected function lockWeeklyReportBudgetStatusesForStaff(array $content): array
    {
        $incomingStatuses = is_array($content['budget_statuses'] ?? null) ? $content['budget_statuses'] : [];
        foreach ($incomingStatuses as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $incomingStatuses[$index]['status'] = 'Not started';
            $incomingStatuses[$index]['notes'] = '';
        }
        $content['budget_statuses'] = $incomingStatuses;

        return $content;
    }

    /**
     * Staff cannot update budget status or notes on weekly reports — keep stored values.
     *
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    protected function preserveWeeklyReportBudgetNotes(array $content, Document $document): array
    {
        $existingStatuses = is_array($document->content) ? ($document->content['budget_statuses'] ?? []) : [];
        $existingByUid = [];
        foreach ($existingStatuses as $row) {
            if (! is_array($row)) {
                continue;
            }
            $uid = trim((string) ($row['budget_uid'] ?? ''));
            if ($uid !== '') {
                $existingByUid[$uid] = $row;
            }
        }

        $incomingStatuses = is_array($content['budget_statuses'] ?? null) ? $content['budget_statuses'] : [];
        foreach ($incomingStatuses as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $uid = trim((string) ($row['budget_uid'] ?? ''));
            $existing = $uid !== '' ? ($existingByUid[$uid] ?? null) : (is_array($existingStatuses[$index] ?? null) ? $existingStatuses[$index] : null);
            if (! is_array($existing)) {
                // New rows still default; staff cannot invent status/notes beyond display defaults.
                $incomingStatuses[$index]['status'] = 'Not started';
                $incomingStatuses[$index]['notes'] = '';

                continue;
            }

            $incomingStatuses[$index]['status'] = trim((string) ($existing['status'] ?? '')) !== ''
                ? (string) $existing['status']
                : 'Not started';
            $incomingStatuses[$index]['notes'] = (string) ($existing['notes'] ?? '');
        }

        // Prefer existing rows when staff omit budget_statuses entirely.
        if ($incomingStatuses === [] && $existingStatuses !== []) {
            $content['budget_statuses'] = $existingStatuses;

            return $content;
        }

        $content['budget_statuses'] = $incomingStatuses;

        return $content;
    }

    protected function assertWeeklyReportActionTasksUpdated(User $user): void
    {
        // Action-task updates live on the Action Logs / dashboard panels.
        // Weekly report submission only requires the review (target) step.
    }

    protected function normalizeDocumentAction(Request $request): string
    {
        $action = $request->input('action', 'draft');

        return in_array($action, ['submit', 'draft', 'continue'], true) ? $action : 'draft';
    }

    protected function ensureWeeklyReportWizardDocument(Document $document): void
    {
        if ($document->type !== Document::TYPE_WEEKLY_REPORT) {
            abort(404);
        }

        if ($document->isDraft()) {
            return;
        }

        // The report is already submitted. A follow-up visit to this wizard
        // (including an Inertia asset-version reload after submit) must land
        // on the document with a success notice, not the Blade 404 page.
        throw new \Illuminate\Http\Exceptions\HttpResponseException(
            redirect()
                ->route('documents.show', $document)
                ->with('success', 'Weekly report submitted successfully.')
        );
    }

    protected function redirectToWeeklyReportWizardNextStep(Document $document, User $user, string $successMessage = ''): RedirectResponse
    {
        $redirect = redirect()->route('documents.weekly-report.review', $document);
        if ($successMessage !== '') {
            $redirect->with('success', $successMessage);
        }

        return $redirect;
    }

    protected function redirectAfterWeeklyReportWrite(
        Document $document,
        string $action,
        string $successMessage,
        User $user
    ): RedirectResponse {
        $resolved = Document::fromDomainId((string) $document->id) ?? $document;

        if ($document->type !== Document::TYPE_WEEKLY_REPORT) {
            return $this->redirectToWeeklyDocument($resolved, $successMessage);
        }

        if ($action === 'continue') {
            return $this->redirectToWeeklyReportWizardNextStep($resolved, $user, $successMessage);
        }

        if ($action === 'draft') {
            return redirect()->route('documents.edit', $resolved->id)
                ->with('success', $successMessage);
        }

        if ($action === 'submit') {
            $successMessage = 'Weekly report submitted successfully.';
        }

        return $this->redirectToWeeklyDocument($resolved, $successMessage);
    }

    protected function resolveWeeklyReportTargetStatus(Request $request, ?Document $document = null): ?string
    {
        $status = trim((string) $request->input('target_accomplished_status', ''));
        if ($status === '' && $request->has('target_accomplished')) {
            $raw = $request->input('target_accomplished');
            if ($raw === true || $raw === 1 || $raw === '1') {
                $status = 'completed';
            } elseif ($raw === false || $raw === 0 || $raw === '0') {
                $status = 'not_completed';
            }
        }

        if ($status === '' && $document) {
            $content = is_array($document->content) ? $document->content : [];
            $status = trim((string) ($content['target_accomplished_status'] ?? ''));
            if ($status === '') {
                if ($document->target_accomplished === true || $document->target_accomplished === 1 || $document->target_accomplished === '1') {
                    $status = 'completed';
                } elseif ($document->target_accomplished === false || $document->target_accomplished === 0 || $document->target_accomplished === '0') {
                    $status = 'not_completed';
                }
            }
        }

        return in_array($status, ['completed', 'partially_completed', 'not_completed'], true) ? $status : null;
    }

    protected function targetAccomplishedBooleanFromStatus(?string $status): ?bool
    {
        return match ($status) {
            'completed' => true,
            'partially_completed', 'not_completed' => false,
            default => null,
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function buildCarriedActivitiesFromWeeklyReport(Document $weeklyReport): array
    {
        if ($weeklyReport->type !== Document::TYPE_WEEKLY_REPORT || ! $weeklyReport->period_id) {
            return [];
        }

        $reportContent = is_array($weeklyReport->content) ? $weeklyReport->content : [];
        $activityProgress = is_array($reportContent['activity_progress'] ?? null) ? $reportContent['activity_progress'] : [];
        if ($activityProgress === []) {
            return [];
        }

        $sourcePlan = Document::findWeeklyPlanForPeriodOwner($weeklyReport->period_id, (string) $weeklyReport->user_id);
        $planActivities = is_array($sourcePlan?->content ?? null) ? ($sourcePlan->content['planned_activities'] ?? []) : [];
        $planActivities = is_array($planActivities) ? $planActivities : [];

        $planByLabel = [];
        foreach ($planActivities as $planRow) {
            if (! is_array($planRow)) {
                continue;
            }
            $activity = trim((string) ($planRow['activity'] ?? ''));
            if ($activity === '') {
                continue;
            }
            $day = trim((string) ($planRow['day'] ?? ''));
            $label = $day !== '' ? ($day.' - '.$activity) : $activity;
            $planByLabel[$label] = $planRow;
        }

        $carriedRows = [];
        $seenKeys = [];
        foreach ($activityProgress as $row) {
            if (! is_array($row)) {
                continue;
            }

            $progress = trim((string) ($row['progress'] ?? ''));
            if (! in_array($progress, ['Partially done', 'Done and carry'], true)) {
                continue;
            }

            $activityOutput = trim((string) ($row['activity_output'] ?? ''));
            $offPlanActivity = trim((string) ($row['off_plan_activity'] ?? ''));
            $day = '';
            $activity = '';
            $location = '';
            $teamMemberIds = [];
            $sourceActivityUid = '';

            if ($activityOutput === '__off_plan__') {
                $activity = $offPlanActivity;
            } elseif ($activityOutput !== '' && isset($planByLabel[$activityOutput]) && is_array($planByLabel[$activityOutput])) {
                $sourceRow = $planByLabel[$activityOutput];
                $day = trim((string) ($sourceRow['day'] ?? ''));
                $activity = trim((string) ($sourceRow['activity'] ?? ''));
                $location = trim((string) ($sourceRow['location'] ?? ''));
                $teamMemberIds = is_array($sourceRow['team_member_ids'] ?? null) ? array_values(array_filter($sourceRow['team_member_ids'])) : [];
                $sourceActivityUid = trim((string) ($sourceRow['activity_uid'] ?? ''));
            } else {
                $activity = $activityOutput;
                if (str_contains($activityOutput, ' - ')) {
                    [$parsedDay, $parsedActivity] = array_map('trim', explode(' - ', $activityOutput, 2));
                    if (in_array($parsedDay, ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'], true)) {
                        $day = $parsedDay;
                        $activity = $parsedActivity;
                    }
                }
            }

            $activity = trim($activity);
            if ($activity === '') {
                continue;
            }

            $dedupeKey = mb_strtolower(trim($day).'|'.$activity);
            if (isset($seenKeys[$dedupeKey])) {
                continue;
            }
            $seenKeys[$dedupeKey] = true;

            $carryNote = trim((string) ($row['remarks_challenges'] ?? ''));
            $notes = 'Carried from weekly report: '.$progress;
            if ($carryNote !== '') {
                $notes .= ' - '.$carryNote;
            }

            $carriedRows[] = [
                'activity_uid' => $sourceActivityUid !== '' ? $sourceActivityUid : (string) Str::ulid(),
                'day' => $day,
                'activity' => $activity,
                'location' => $location,
                'team_member_ids' => $teamMemberIds,
                'notes_inclusion' => $this->clipString($notes, 4000),
                'carry_over_source_weekly_report_id' => optional($weeklyReport->weeklyReportDomain)->id,
            ];
        }

        return $carriedRows;
    }

    /**
     * Resolve activities carried from previous week for weekly-plan view/edit fallbacks.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function carriedActivitiesForWeeklyPlanDocument(Document $document): array
    {
        if ($document->type !== Document::TYPE_WEEKLY_PLAN) {
            return [];
        }

        $period = $document->period;
        if (! $period) {
            return [];
        }

        $previousPeriod = $period->getPreviousPeriod();
        if (! $previousPeriod) {
            return [];
        }

        $ownerUserId = (string) $document->user_id;
        $latestWeeklyReport = Document::findWeeklyReportForPeriodOwner($previousPeriod->id, $ownerUserId);
        if (! $latestWeeklyReport) {
            // Fallback for draft plans created/edited outside expected week cadence:
            // use the active weekly-report period as a carry source when available.
            $currentReportPeriod = $this->workPeriodService->periodForWeeklyReportSubmission();
            if ($currentReportPeriod) {
                $latestWeeklyReport = Document::findWeeklyReportForPeriodOwner($currentReportPeriod->id, $ownerUserId);
            }
        }
        if (! $latestWeeklyReport) {
            return [];
        }

        return $this->buildCarriedActivitiesFromWeeklyReport($latestWeeklyReport);
    }

    /**
     * Collect meeting rows from peer weekly plans in the same period where this
     * plan owner (or shared collaborator) was selected as a participant.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function incomingMeetingsForWeeklyPlanDocument(Document $document): array
    {
        if ($document->type !== Document::TYPE_WEEKLY_PLAN || ! $document->period_id) {
            return [];
        }

        $document->loadMissing('sharedUsers:id');

        return $this->incomingMeetingsForUserAndPeriod(
            (string) $document->period_id,
            $document->allEditableUserIds(),
            (string) $document->id
        );
    }

    /**
     * Meetings from other staff plans in this period where the given users were selected.
     *
     * @param  array<int, string>  $assigneeUserIds
     * @return array<int, array<string, mixed>>
     */
    protected function incomingMeetingsForUserAndPeriod(string $periodId, array $assigneeUserIds, ?string $excludePlanId = null): array
    {
        $periodId = trim($periodId);
        $assigneeIds = collect($assigneeUserIds)
            ->map(static fn ($id) => trim((string) $id))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($periodId === '' || $assigneeIds === []) {
            return [];
        }

        $meetings = WeeklyPlanMeeting::query()
            ->with([
                'participants:id,name',
                'weeklyPlan:id,user_id,period_id',
                'weeklyPlan.user:id,name',
            ])
            ->whereHas('weeklyPlan', function ($query) use ($periodId, $assigneeIds, $excludePlanId) {
                $query->where('period_id', $periodId)
                    ->whereNotIn('user_id', $assigneeIds);
                if ($excludePlanId) {
                    $query->where('id', '!=', $excludePlanId);
                }
            })
            ->whereHas('participants', function ($query) use ($assigneeIds) {
                $query->whereIn('users.id', $assigneeIds);
            })
            ->orderBy('date')
            ->orderBy('sort_order')
            ->get();

        $incomingRows = [];
        $seen = [];
        foreach ($meetings as $meeting) {
            $participantIds = $meeting->participants
                ->pluck('id')
                ->map(static fn ($id) => (string) $id)
                ->values()
                ->all();
            $mapped = $this->mapWeeklyPlanMeetingToIncomingRow($meeting, $participantIds);
            if ($mapped === null) {
                continue;
            }

            $rowKey = $this->incomingMeetingRowKey($mapped);
            if (isset($seen[$rowKey])) {
                continue;
            }
            $seen[$rowKey] = true;
            $incomingRows[] = $mapped;
        }

        return $incomingRows;
    }

    /**
     * @param  array<int, string>  $participantIds
     * @return array<string, mixed>|null
     */
    protected function mapWeeklyPlanMeetingToIncomingRow(WeeklyPlanMeeting $meeting, array $participantIds): ?array
    {
        $date = $this->formatMeetingDateField($meeting->date);
        $title = trim((string) ($meeting->meeting ?? ''));
        $location = trim((string) ($meeting->location ?? ''));
        $notes = trim((string) ($meeting->reactions_notes ?? ''));
        if ($date === '' && $title === '' && $location === '' && $notes === '') {
            return null;
        }

        $uid = trim((string) ($meeting->meeting_uid ?? ''));
        if ($uid === '') {
            $uid = (string) Str::ulid();
        }

        $sourcePlan = $meeting->weeklyPlan;

        return [
            'meeting_uid' => $uid,
            'date' => $date,
            'meeting' => $title,
            'participant_user_ids' => array_values($participantIds),
            'location' => $location,
            'reactions_notes' => $notes,
            'incoming_source_plan_id' => $sourcePlan ? (string) $sourcePlan->id : (string) $meeting->weekly_plan_id,
            'incoming_source_user_id' => $sourcePlan ? (string) $sourcePlan->user_id : '',
            'incoming_source_user_name' => trim((string) ($sourcePlan?->user?->name ?? '')),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function incomingMeetingRowKey(array $row): string
    {
        $uid = trim((string) ($row['meeting_uid'] ?? ''));
        if ($uid !== '') {
            return 'uid:'.$uid;
        }

        $participantIds = is_array($row['participant_user_ids'] ?? null)
            ? array_values(array_filter(array_map(static fn ($id) => trim((string) $id), $row['participant_user_ids'])))
            : [];
        sort($participantIds);

        return mb_strtolower(implode('|', [
            trim((string) ($row['date'] ?? '')),
            trim((string) ($row['meeting'] ?? '')),
            trim((string) ($row['location'] ?? '')),
            implode(',', $participantIds),
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    protected function weeklyPlanMeetingToReportRow(WeeklyPlanMeeting $meeting): array
    {
        return [
            'meeting_uid' => (string) ($meeting->meeting_uid ?? ''),
            'date' => $this->formatMeetingDateField($meeting->date),
            'meeting' => trim((string) ($meeting->meeting ?? '')),
            'participant_user_ids' => $meeting->participants
                ->pluck('id')
                ->map(static fn ($id) => (string) $id)
                ->values()
                ->all(),
            'status' => trim((string) ($meeting->status ?? '')),
            'location' => trim((string) ($meeting->location ?? '')),
            'reactions_notes' => trim((string) ($meeting->reactions_notes ?? '')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function weeklyReportMeetingToRow(WeeklyReportMeeting $meeting): array
    {
        return [
            'meeting_uid' => (string) ($meeting->meeting_uid ?? ''),
            'date' => $this->formatMeetingDateField($meeting->date),
            'meeting' => trim((string) ($meeting->meeting ?? '')),
            'participant_user_ids' => $meeting->participants
                ->pluck('id')
                ->map(static fn ($id) => (string) $id)
                ->values()
                ->all(),
            'status' => trim((string) ($meeting->status ?? '')),
            'location' => trim((string) ($meeting->location ?? '')),
            'reactions_notes' => trim((string) ($meeting->reactions_notes ?? '')),
        ];
    }

    protected function isAssignedMeetingSourceType(string $sourceType): bool
    {
        return in_array(trim($sourceType), ['assigned_plan', 'assigned_report'], true);
    }

    protected function isReadonlyAssignedMeetingForUser(string $sourceType, string $sourceOwnerUserId, string $actingUserId): bool
    {
        return $this->isAssignedMeetingSourceType($sourceType)
            && trim($sourceOwnerUserId) !== ''
            && trim($sourceOwnerUserId) !== trim($actingUserId);
    }

    /**
     * Build weekly report meeting rows for a viewer in a period:
     * - own planned meetings (editable)
     * - assigned meetings from peer plans (view-only)
     * - assigned meetings from peer reports (view-only)
     * - unmatched draft report rows (editable)
     *
     * @param  array<int, mixed>  $existingReportRows
     * @return array<int, array<string, mixed>>
     */
    protected function weeklyReportMeetingRowsForUserPeriod(string $periodId, string $viewerUserId, array $existingReportRows = []): array
    {
        if (trim($periodId) === '' || trim($viewerUserId) === '') {
            return [];
        }

        $existingByKey = [];
        foreach ($existingReportRows as $existingReportRow) {
            if (! is_array($existingReportRow)) {
                continue;
            }
            $normalizedExisting = $this->normalizeWeeklyReportMeetingRow(
                $existingReportRow,
                'report_manual',
                null,
                $viewerUserId,
                false
            );
            $existingKey = $this->weeklyReportMeetingRowKey($normalizedExisting);
            $existingByKey[$existingKey] = $normalizedExisting;
        }

        $rows = [];
        $seen = [];

        $ownPlan = Document::findWeeklyPlanForUserAndPeriod($periodId, $viewerUserId);
        if ($ownPlan && is_array($ownPlan->content)) {
            $ownPlanMeetings = is_array($ownPlan->content['key_meetings'] ?? null)
                ? $ownPlan->content['key_meetings']
                : [];
            foreach ($ownPlanMeetings as $ownPlanMeetingRow) {
                if (! is_array($ownPlanMeetingRow)) {
                    continue;
                }
                $normalizedOwnRow = $this->normalizeWeeklyReportMeetingRow(
                    $ownPlanMeetingRow,
                    'own_plan',
                    (string) $ownPlan->id,
                    (string) $viewerUserId,
                    false
                );
                $rowKey = $this->weeklyReportMeetingRowKey($normalizedOwnRow);
                if (isset($existingByKey[$rowKey])) {
                    $existingRow = $existingByKey[$rowKey];
                    $normalizedOwnRow['date'] = $this->preferWeeklyReportMeetingField($existingRow, $normalizedOwnRow, 'date');
                    $normalizedOwnRow['meeting'] = $this->preferWeeklyReportMeetingField($existingRow, $normalizedOwnRow, 'meeting');
                    $normalizedOwnRow['status'] = $this->preferWeeklyReportMeetingField($existingRow, $normalizedOwnRow, 'status');
                    $normalizedOwnRow['participant_user_ids'] = is_array($existingRow['participant_user_ids'] ?? null)
                        && $existingRow['participant_user_ids'] !== []
                        ? $existingRow['participant_user_ids']
                        : $normalizedOwnRow['participant_user_ids'];
                    $normalizedOwnRow['location'] = $this->preferWeeklyReportMeetingField($existingRow, $normalizedOwnRow, 'location');
                    $normalizedOwnRow['reactions_notes'] = $this->preferWeeklyReportMeetingField($existingRow, $normalizedOwnRow, 'reactions_notes');
                }
                if (isset($seen[$rowKey])) {
                    continue;
                }
                $seen[$rowKey] = true;
                $rows[] = $normalizedOwnRow;
            }
        }

        $peerPlanMeetings = WeeklyPlanMeeting::query()
            ->with(['participants:id', 'weeklyPlan:id,user_id,period_id'])
            ->whereHas('weeklyPlan', function ($query) use ($periodId, $viewerUserId) {
                $query->where('period_id', $periodId)
                    ->where('user_id', '!=', $viewerUserId);
            })
            ->whereHas('participants', function ($query) use ($viewerUserId) {
                $query->where('users.id', $viewerUserId);
            })
            ->orderBy('date')
            ->orderBy('sort_order')
            ->get();

        foreach ($peerPlanMeetings as $peerPlanMeeting) {
            $peerPlan = $peerPlanMeeting->weeklyPlan;
            if (! $peerPlan) {
                continue;
            }
            $normalizedAssignedRow = $this->normalizeWeeklyReportMeetingRow(
                $this->weeklyPlanMeetingToReportRow($peerPlanMeeting),
                'assigned_plan',
                (string) $peerPlan->id,
                (string) $peerPlan->user_id,
                true
            );
            $rowKey = $this->weeklyReportMeetingRowKey($normalizedAssignedRow);
            if (isset($seen[$rowKey])) {
                continue;
            }
            $seen[$rowKey] = true;
            $rows[] = $normalizedAssignedRow;
        }

        $peerReportMeetings = WeeklyReportMeeting::query()
            ->with(['participants:id', 'weeklyReport:id,user_id,period_id'])
            ->whereHas('weeklyReport', function ($query) use ($periodId, $viewerUserId) {
                $query->where('period_id', $periodId)
                    ->where('user_id', '!=', $viewerUserId);
            })
            ->whereHas('participants', function ($query) use ($viewerUserId) {
                $query->where('users.id', $viewerUserId);
            })
            ->orderBy('date')
            ->orderBy('sort_order')
            ->get();

        foreach ($peerReportMeetings as $peerReportMeeting) {
            if ($this->isAssignedMeetingSourceType((string) ($peerReportMeeting->source_type ?? ''))) {
                continue;
            }
            $peerReport = $peerReportMeeting->weeklyReport;
            if (! $peerReport) {
                continue;
            }
            $normalizedAssignedRow = $this->normalizeWeeklyReportMeetingRow(
                $this->weeklyReportMeetingToRow($peerReportMeeting),
                'assigned_report',
                null,
                (string) $peerReport->user_id,
                true
            );
            $rowKey = $this->weeklyReportMeetingRowKey($normalizedAssignedRow);
            if (isset($seen[$rowKey])) {
                continue;
            }
            $seen[$rowKey] = true;
            $rows[] = $normalizedAssignedRow;
        }

        foreach ($existingByKey as $existingKey => $existingRow) {
            if (isset($seen[$existingKey])) {
                continue;
            }
            $sourceType = trim((string) ($existingRow['source_type'] ?? ''));
            $sourceOwnerUserId = trim((string) ($existingRow['source_owner_user_id'] ?? ''));
            if ($this->isReadonlyAssignedMeetingForUser($sourceType, $sourceOwnerUserId, $viewerUserId)) {
                continue;
            }
            $existingRow['is_readonly_for_current_user'] = false;
            if ($sourceType === '') {
                $existingRow['source_type'] = 'report_manual';
            }
            if ($sourceOwnerUserId === '') {
                $existingRow['source_owner_user_id'] = $viewerUserId;
            }
            $rows[] = $existingRow;
        }

        if ($rows === []) {
            $rows[] = $this->normalizeWeeklyReportMeetingRow(
                ['date' => '', 'meeting' => '', 'participant_user_ids' => [], 'location' => '', 'reactions_notes' => ''],
                'report_manual',
                null,
                $viewerUserId,
                false
            );
        }

        return array_values($rows);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function normalizeWeeklyReportMeetingRow(
        array $row,
        string $sourceType,
        ?string $sourcePlanId,
        string $sourceOwnerUserId,
        bool $isReadonlyForCurrentUser
    ): array {
        $participantIds = is_array($row['participant_user_ids'] ?? null)
            ? array_values(array_unique(array_filter(array_map(static fn ($id) => trim((string) $id), $row['participant_user_ids']))))
            : [];
        sort($participantIds);

        $meetingUid = trim((string) ($row['meeting_uid'] ?? ''));
        if ($meetingUid === '' && $sourcePlanId !== null && in_array($sourceType, ['own_plan', 'assigned_plan'], true)) {
            $meetingUid = 'derived_'.substr(sha1(implode('|', [
                $sourcePlanId,
                trim((string) ($row['date'] ?? '')),
                trim((string) ($row['meeting'] ?? '')),
                trim((string) ($row['location'] ?? '')),
                implode(',', $participantIds),
            ])), 0, 20);
        }

        return [
            'meeting_uid' => $meetingUid,
            'date' => $this->formatMeetingDateField($row['date'] ?? ''),
            'meeting' => trim((string) ($row['meeting'] ?? '')),
            'participant_user_ids' => $participantIds,
            'status' => trim((string) ($row['status'] ?? '')),
            'location' => trim((string) ($row['location'] ?? '')),
            'reactions_notes' => trim((string) ($row['reactions_notes'] ?? '')),
            'source_type' => trim($sourceType) !== '' ? trim($sourceType) : 'report_manual',
            'source_plan_id' => $sourcePlanId !== null ? trim($sourcePlanId) : '',
            'source_owner_user_id' => trim($sourceOwnerUserId),
            'is_readonly_for_current_user' => $isReadonlyForCurrentUser,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function weeklyReportMeetingRowKey(array $row): string
    {
        $meetingUid = trim((string) ($row['meeting_uid'] ?? ''));
        if ($meetingUid !== '') {
            return 'uid:'.$meetingUid;
        }

        $participantIds = is_array($row['participant_user_ids'] ?? null)
            ? array_values(array_filter(array_map(static fn ($id) => trim((string) $id), $row['participant_user_ids'])))
            : [];
        sort($participantIds);

        return mb_strtolower(implode('|', [
            trim((string) ($row['date'] ?? '')),
            trim((string) ($row['meeting'] ?? '')),
            trim((string) ($row['location'] ?? '')),
            implode(',', $participantIds),
            trim((string) ($row['source_plan_id'] ?? '')),
            trim((string) ($row['source_owner_user_id'] ?? '')),
        ]));
    }

    /**
     * Keep only editable own/manual meeting rows for weekly report save.
     *
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    protected function stripReadonlyAssignedMeetingsFromWeeklyReportContent(array $content, User $actingUser, ?string $periodId): array
    {
        if (trim((string) $periodId) === '') {
            return $content;
        }

        $resolvedRows = $this->weeklyReportMeetingRowsForUserPeriod((string) $periodId, (string) $actingUser->id);
        $lockedUidSet = [];
        $lockedKeySet = [];
        foreach ($resolvedRows as $resolvedRow) {
            if (! is_array($resolvedRow) || ! ($resolvedRow['is_readonly_for_current_user'] ?? false)) {
                continue;
            }
            $uid = trim((string) ($resolvedRow['meeting_uid'] ?? ''));
            if ($uid !== '') {
                $lockedUidSet[$uid] = true;
            }
            $lockedKeySet[$this->weeklyReportMeetingRowKey($resolvedRow)] = true;
        }

        $inputRows = is_array($content['key_meetings'] ?? null) ? $content['key_meetings'] : [];
        $filteredRows = [];
        foreach ($inputRows as $inputRow) {
            if (! is_array($inputRow)) {
                continue;
            }

            $submittedSourceType = trim((string) ($inputRow['source_type'] ?? ''));
            $submittedOwnerUserId = trim((string) ($inputRow['source_owner_user_id'] ?? ''));
            if ($this->isReadonlyAssignedMeetingForUser($submittedSourceType, $submittedOwnerUserId, (string) $actingUser->id)) {
                continue;
            }

            $uid = trim((string) ($inputRow['meeting_uid'] ?? ''));
            if ($uid !== '' && isset($lockedUidSet[$uid])) {
                continue;
            }

            $normalizedInputRow = $this->normalizeWeeklyReportMeetingRow(
                $inputRow,
                (string) ($inputRow['source_type'] ?? ''),
                isset($inputRow['source_plan_id']) ? trim((string) $inputRow['source_plan_id']) : null,
                (string) ($inputRow['source_owner_user_id'] ?? ''),
                false
            );
            $inputKey = $this->weeklyReportMeetingRowKey($normalizedInputRow);
            if (isset($lockedKeySet[$inputKey])) {
                continue;
            }

            unset(
                $inputRow['source_type'],
                $inputRow['source_plan_id'],
                $inputRow['source_owner_user_id'],
                $inputRow['is_readonly_for_current_user']
            );
            $filteredRows[] = $inputRow;
        }

        $content['key_meetings'] = $filteredRows;

        return $content;
    }

    protected function syncNextWeeklyPlanCarryOverFromReport(Document $weeklyReport): void
    {
        if ($weeklyReport->type !== Document::TYPE_WEEKLY_REPORT) {
            return;
        }

        $weeklyReport->loadMissing('period');
        $currentPeriod = $weeklyReport->period;
        if (! $currentPeriod) {
            return;
        }

        $nextPeriod = $currentPeriod->getNextPeriod();
        if (! $nextPeriod) {
            return;
        }

        $nextPlan = Document::findWeeklyPlanForPeriodOwner($nextPeriod->id, (string) $weeklyReport->user_id);
        if (! $nextPlan || ! $nextPlan->isDraft()) {
            return;
        }

        $domainWeeklyReportId = optional($weeklyReport->weeklyReportDomain)->id;
        $nextPlanContent = is_array($nextPlan->content) ? $nextPlan->content : [];
        $existingActivities = is_array($nextPlanContent['planned_activities'] ?? null) ? $nextPlanContent['planned_activities'] : [];

        $carriedRows = $this->buildCarriedActivitiesFromWeeklyReport($weeklyReport);
        $carriedByUid = [];
        foreach ($carriedRows as $carriedRow) {
            if (! is_array($carriedRow)) {
                continue;
            }
            $uid = trim((string) ($carriedRow['activity_uid'] ?? ''));
            if ($uid !== '') {
                $carriedByUid[$uid] = $carriedRow;
            }
        }

        $mergedActivities = [];
        $existingKeys = [];
        foreach ($existingActivities as $existingRow) {
            if (! is_array($existingRow)) {
                continue;
            }

            $carrySource = trim((string) ($existingRow['carry_over_source_weekly_report_id'] ?? ''));
            $uid = trim((string) ($existingRow['activity_uid'] ?? ''));
            if ($domainWeeklyReportId !== null && $carrySource === (string) $domainWeeklyReportId) {
                if ($uid !== '' && isset($carriedByUid[$uid])) {
                    unset($carriedByUid[$uid]);
                } else {
                    $existingActivity = mb_strtolower(trim((string) ($existingRow['activity'] ?? '')));
                    foreach ($carriedByUid as $carriedUid => $carriedRow) {
                        $carriedActivity = mb_strtolower(trim((string) ($carriedRow['activity'] ?? '')));
                        if ($carriedActivity === '' || $existingActivity === '') {
                            continue;
                        }
                        if ($existingActivity === $carriedActivity
                            || str_starts_with($existingActivity, $carriedActivity)
                            || str_starts_with($carriedActivity, $existingActivity)) {
                            unset($carriedByUid[$carriedUid]);
                            break;
                        }
                    }
                }

                $mergedActivities[] = $existingRow;
                $existingKeys[mb_strtolower(trim((string) ($existingRow['day'] ?? '')).'|'.trim((string) ($existingRow['activity'] ?? '')))] = true;

                continue;
            }

            $mergedActivities[] = $existingRow;
            $existingKeys[mb_strtolower(trim((string) ($existingRow['day'] ?? '')).'|'.trim((string) ($existingRow['activity'] ?? '')))] = true;
        }

        foreach ($carriedByUid as $carriedRow) {
            $rowKey = mb_strtolower(trim((string) ($carriedRow['day'] ?? '')).'|'.trim((string) ($carriedRow['activity'] ?? '')));
            if (isset($existingKeys[$rowKey])) {
                continue;
            }
            $mergedActivities[] = $carriedRow;
            $existingKeys[$rowKey] = true;
        }

        $nextPlanContent['planned_activities'] = $this->ensureWeeklyPlanActivityUids($mergedActivities);
        $nextPlanContent = $this->normalizeTemplateContent($nextPlanContent, Document::TYPE_WEEKLY_PLAN);
        $nextPlan->update(['content' => $nextPlanContent]);
        $this->documentDomainSyncService->syncFromDocument($nextPlan);
        $this->syncWeeklyPlanAssignments($nextPlan);
    }

    protected function ensureWeeklyPlanActivityUids(array $rows): array
    {
        foreach ($rows as &$row) {
            if (! is_array($row)) {
                continue;
            }

            $uid = trim((string) ($row['activity_uid'] ?? ''));
            if ($uid === '') {
                $row['activity_uid'] = (string) Str::ulid();
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * Turn a single activity that lists multiple weekdays into one row per day.
     *
     * @param  array<int, mixed>  $rows
     * @return array<int, array<string, mixed>>
     */
    protected function expandWeeklyPlanActivityDays(array $rows): array
    {
        $dayOrder = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $expanded = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $days = [];
            if (is_array($row['days'] ?? null)) {
                foreach ($row['days'] as $day) {
                    $day = trim((string) $day);
                    if (in_array($day, $dayOrder, true)) {
                        $days[] = $day;
                    }
                }
            }

            $single = trim((string) ($row['day'] ?? ''));
            if ($days === [] && $single !== '' && in_array($single, $dayOrder, true)) {
                $days = [$single];
            }

            $days = array_values(array_unique($days));
            usort($days, static fn (string $a, string $b): int => array_search($a, $dayOrder, true) <=> array_search($b, $dayOrder, true));

            if ($days === []) {
                unset($row['days']);
                $expanded[] = $row;

                continue;
            }

            foreach ($days as $index => $day) {
                $copy = $row;
                unset($copy['days']);
                $copy['day'] = $day;
                // Later days need fresh uids so dedupe does not collapse them.
                if ($index > 0) {
                    $copy['activity_uid'] = '';
                }
                $expanded[] = $copy;
            }
        }

        return $expanded;
    }

    /**
     * Collapse duplicate carried activities (e.g. original carry row + staff-edited copy).
     *
     * @param  array<int, mixed>  $rows
     * @return array<int, array<string, mixed>>
     */
    protected function dedupeWeeklyPlanPlannedActivities(array $rows): array
    {
        $deduped = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $uid = trim((string) ($row['activity_uid'] ?? ''));
            $carrySource = trim((string) ($row['carry_over_source_weekly_report_id'] ?? ''));
            $activity = mb_strtolower(trim((string) ($row['activity'] ?? '')));
            $day = mb_strtolower(trim((string) ($row['day'] ?? '')));

            $skip = false;
            foreach ($deduped as $index => $existing) {
                $existingUid = trim((string) ($existing['activity_uid'] ?? ''));
                if ($uid !== '' && $existingUid !== '' && $uid === $existingUid) {
                    $skip = true;
                    break;
                }

                $existingCarry = trim((string) ($existing['carry_over_source_weekly_report_id'] ?? ''));
                $existingActivity = mb_strtolower(trim((string) ($existing['activity'] ?? '')));
                $existingDay = mb_strtolower(trim((string) ($existing['day'] ?? '')));

                if ($carrySource !== '' && $carrySource === $existingCarry) {
                    $sameDay = $day === $existingDay || $day === '' || $existingDay === '';
                    $relatedActivity = $activity === $existingActivity
                        || ($activity !== '' && $existingActivity !== ''
                            && (str_starts_with($activity, $existingActivity) || str_starts_with($existingActivity, $activity)));

                    if ($relatedActivity && $sameDay) {
                        if (strlen($activity) >= strlen($existingActivity)) {
                            $deduped[$index] = $row;
                        }
                        $skip = true;
                        break;
                    }
                }

                if ($day.'|'.$activity !== '|' && $day.'|'.$activity === $existingDay.'|'.$existingActivity) {
                    $skip = true;
                    break;
                }
            }

            if (! $skip) {
                $deduped[] = $row;
            }
        }

        return array_values($deduped);
    }

    protected function syncWeeklyPlanAssignments(Document $document): void
    {
        if ($document->type !== Document::TYPE_WEEKLY_PLAN) {
            return;
        }

        // Avoid `$document->refresh()` which queries the `documents` union view.
        // In SQLite test environments (and during cutover states), the union view
        // may not reflect the just-synced domain row within the same transaction.
        $this->weeklyActivityAssignmentService->syncForWeeklyPlan($document);
    }

    protected function trimDeep(mixed $value): mixed
    {
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = $this->trimDeep($v);
            }

            return $value;
        }

        return is_string($value) ? trim($value) : $value;
    }

    protected function filterNonEmptyRows(mixed $rows, array $keys): array
    {
        if (! is_array($rows)) {
            return [];
        }

        return array_values(array_filter($rows, function ($row) use ($keys) {
            if (! is_array($row)) {
                return false;
            }

            foreach ($keys as $key) {
                if (! array_key_exists($key, $row)) {
                    continue;
                }
                $v = $row[$key];
                if (is_array($v)) {
                    if (! empty($v)) {
                        return true;
                    }

                    continue;
                }
                if ($v !== null && $v !== '') {
                    return true;
                }
            }

            return false;
        }));
    }

    protected function templateHasBudgetRows(?array $content): bool
    {
        if (! is_array($content)) {
            return false;
        }

        $budgetRows = $content['budget'] ?? [];
        if (! is_array($budgetRows)) {
            return false;
        }

        foreach ($budgetRows as $budgetRow) {
            if (! is_array($budgetRow)) {
                continue;
            }

            $item = trim((string) ($budgetRow['item'] ?? ''));
            $description = trim((string) ($budgetRow['description_purpose'] ?? ''));
            $unit = trim((string) ($budgetRow['unit'] ?? ''));
            $amount = trim((string) ($budgetRow['amount'] ?? ''));
            if ($item !== '' || $description !== '' || $unit !== '' || $amount !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Assign a stable unique identifier to each budget row that doesn't already have one.
     */
    protected function ensureBudgetRowUids(array $budgetRows): array
    {
        foreach ($budgetRows as &$row) {
            if (! is_array($row)) {
                continue;
            }
            $uid = trim((string) ($row['budget_uid'] ?? ''));
            if ($uid === '') {
                $row['budget_uid'] = (string) Str::ulid();
            }
        }
        unset($row);

        return $budgetRows;
    }

    protected function requestedBudgetTotal(Document $document): float
    {
        if (! is_array($document->content)) {
            return 0.0;
        }

        $budgetRows = $document->content['budget'] ?? [];
        if (! is_array($budgetRows)) {
            return 0.0;
        }

        $total = 0.0;
        foreach ($budgetRows as $budgetRow) {
            if (! is_array($budgetRow)) {
                continue;
            }

            $rawAmount = trim((string) ($budgetRow['amount'] ?? ''));
            if ($rawAmount === '') {
                continue;
            }

            $normalizedAmount = preg_replace('/[^0-9.\-]/', '', str_replace(',', '', $rawAmount));
            if ($normalizedAmount === null || $normalizedAmount === '' || ! is_numeric($normalizedAmount)) {
                continue;
            }

            $total += (float) $normalizedAmount;
        }

        return $total;
    }

    /**
     * @return array{0: ?Document, 1: ?array<string, mixed>}
     */
    protected function resolveWeeklyRelatedDocumentContext(Document $document, bool $includeCreateAction = true): array
    {
        if (! in_array($document->type, [Document::TYPE_WEEKLY_PLAN, Document::TYPE_WEEKLY_REPORT], true)) {
            return [null, null];
        }

        $relatedDocument = $document->relatedWeeklyDocument();

        $relatedAction = null;
        if ($includeCreateAction && $relatedDocument === null && Auth::check()) {
            /** @var \App\Models\User $user */
            $user = Auth::user();
            $relatedAction = $document->relatedWeeklyCreateActionFor($user);
        }

        if ($relatedDocument) {
            $relatedDocument->loadMissing('user');
        }

        return [$relatedDocument, $relatedAction];
    }

    protected function shouldShowWeeklyRelatedPanel(
        Document $document,
        ?Document $relatedDocument,
        ?array $relatedAction,
        bool $reviewerPresentation = false
    ): bool {
        if (! in_array($document->type, [Document::TYPE_WEEKLY_PLAN, Document::TYPE_WEEKLY_REPORT], true)) {
            return false;
        }

        if ($relatedDocument || $relatedAction) {
            return true;
        }

        if ($reviewerPresentation) {
            return true;
        }

        /** @var \App\Models\User|null $user */
        $user = Auth::user();

        return $user?->hasPermissionTo('view all documents') ?? false;
    }

    protected function redirectToWeeklyDocument(Document $document, string $successMessage): RedirectResponse
    {
        $resolved = Document::fromDomainId((string) $document->id) ?? $document;

        if ($resolved->isSubmitted()) {
            $successMessage = match ($resolved->type) {
                Document::TYPE_WEEKLY_PLAN => 'Weekly plan submitted successfully.',
                Document::TYPE_WEEKLY_REPORT => 'Weekly report submitted successfully.',
                default => $successMessage,
            };
        }

        return redirect()->route('documents.show', ['document' => $resolved->id])
            ->with('success', $successMessage);
    }

    protected function documentPayload(Document $document): array
    {
        $document->loadMissing(['user', 'period', 'sharedUsers:id,name']);

        return [
            'id' => $document->id,
            'type' => $document->type,
            'typeName' => $document->type_name,
            'title' => $document->display_title,
            'state' => $document->state,
            'userId' => $document->user_id,
            'userName' => $document->user?->name,
            'periodId' => $document->period_id,
            'period' => $document->period ? [
                'id' => $document->period->id,
                'weekNumber' => $document->period->week_number,
                'year' => $document->period->year,
                'dateRange' => $document->period->date_range,
                'isOpen' => $document->period->isOpen(),
            ] : null,
            'month' => $document->month,
            'year' => $document->year,
            'mainTarget' => $document->main_target,
            'targetAccomplished' => $document->target_accomplished,
            'targetExplanation' => $document->target_explanation,
            'reviewRejectionReason' => $document->review_rejection_reason,
            'budgetReviewStatus' => $document->type === Document::TYPE_WEEKLY_PLAN
                ? $document->budget_review_status_label
                : null,
            'content' => is_array($document->content) ? $document->content : [],
            'sharedUsers' => $document->sharedUsers->map(fn (User $sharedUser) => [
                'id' => $sharedUser->id,
                'name' => $sharedUser->name,
            ])->values(),
            'createdAt' => $document->created_at?->format('M d, Y'),
            'updatedAt' => $document->updated_at?->format('M d, Y'),
            'updatedAgo' => $document->updated_at?->diffForHumans(),
            'canEdit' => $document->canBeEdited(),
            'rejectUrl' => Gate::allows('reject', $document)
                ? route('documents.reject', $document)
                : null,
            'showUrl' => route('documents.show', $document),
            'editUrl' => route('documents.edit', $document),
            'fileName' => $document->original_filename,
            'downloadUrl' => match (true) {
                in_array($document->type, [Document::TYPE_WEEKLY_PLAN, Document::TYPE_WEEKLY_REPORT], true) => route('documents.download', $document),
                $document->type === Document::TYPE_MONTHLY_REPORT && filled($document->file_path) => $document->file_url,
                default => null,
            },
        ];
    }

    protected function notifyWeeklySubmissionQuietly(Document $document, User $user): void
    {
        try {
            $document->loadMissing('period');
            $this->workflowEmailNotificationService->notifyWeeklyDocumentSubmitted($document, $user);
            $this->workflowEmailNotificationService->notifyWeeklyBudgetSubmitted($document, $user);
        } catch (\Throwable $e) {
            logger()->error('WEEKLY_SUBMIT_NOTIFY_FAILED', [
                'document_id' => (string) $document->id,
                'user_id' => (string) $user->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    protected function periodPayload(?WorkPeriod $period): ?array
    {
        if (! $period) {
            return null;
        }

        return [
            'id' => $period->id,
            'weekNumber' => $period->week_number,
            'year' => $period->year,
            'dateRange' => $period->date_range,
            'status' => $period->status,
        ];
    }
}
