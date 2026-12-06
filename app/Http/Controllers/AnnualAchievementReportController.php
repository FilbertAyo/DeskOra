<?php

namespace App\Http\Controllers;

use App\Models\AnnualAchievementReminderConfig;
use App\Models\AnnualAchievementReportResponse;
use App\Models\User;
use App\Services\AnnualAchievementReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnnualAchievementReportController extends Controller
{
    public function __construct(
        private readonly AnnualAchievementReportService $reports,
    ) {}

    public function downloadSelf(Request $request): Response|StreamedResponse
    {
        $user = $request->user();
        abort_unless($user && ($user->status ?? '') === 'active', 403);
        abort_if($user->isDemoViewer(), 403);

        $year = $this->reports->resolveYear(
            $request->filled('year') ? (int) $request->query('year') : null
        );

        $pdf = $this->reports->buildPdf($user, $year);
        $this->reports->markResponse($user, $year, AnnualAchievementReportResponse::STATUS_GENERATED);

        return $pdf;
    }

    public function downloadStaff(Request $request): Response|StreamedResponse
    {
        $actor = $request->user();
        abort_unless($actor && ($actor->status ?? '') === 'active', 403);
        abort_if($actor->isDemoViewer(), 403);
        abort_unless($actor->can(AnnualAchievementReminderConfig::PERMISSION_GENERATE_STAFF), 403);

        $validated = $request->validate([
            'user_id' => ['required', 'string', 'exists:users,id'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
        ]);

        $target = User::query()->findOrFail($validated['user_id']);

        return $this->reports->buildPdf($target, (int) $validated['year']);
    }

    public function staffOptions(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor && ($actor->status ?? '') === 'active', 403);
        abort_if($actor->isDemoViewer(), 403);
        abort_unless($actor->can(AnnualAchievementReminderConfig::PERMISSION_GENERATE_STAFF), 403);

        $year = $this->reports->resolveYear(
            $request->filled('year') ? (int) $request->query('year') : null
        );

        $search = $request->query('q');

        return response()->json([
            'year' => $year,
            'staff' => $this->reports->staffOptionsForYear(
                $year,
                is_string($search) ? $search : null
            ),
        ]);
    }

    public function remindLater(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && ($user->status ?? '') === 'active', 403);
        abort_if($user->isDemoViewer(), 403);

        $year = $this->reports->resolveYear(
            $request->filled('year') ? (int) $request->input('year') : null
        );

        $this->reports->snoozeForYear($year);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['ok' => true, 'year' => $year]);
        }

        return back();
    }

    public function alreadyGenerated(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && ($user->status ?? '') === 'active', 403);
        abort_if($user->isDemoViewer(), 403);

        $year = $this->reports->resolveYear(
            $request->filled('year') ? (int) $request->input('year') : null
        );

        $this->reports->markResponse(
            $user,
            $year,
            AnnualAchievementReportResponse::STATUS_ALREADY_GENERATED
        );

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['ok' => true, 'year' => $year]);
        }

        return back();
    }
}
