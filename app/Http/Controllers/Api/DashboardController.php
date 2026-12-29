<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Models\Workspace;
use App\Support\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * One request with everything the dashboard shows, computed over the full data set
 * (not a page of tasks). "My work" = top-level tasks assigned to me, plus unassigned
 * tasks I created (imported plans are unassigned).
 */
class DashboardController extends Controller
{
    public function show(Request $request, Workspace $workspace): JsonResponse
    {
        $user = $this->wsGate($workspace);

        $request->validate([
            // The client's local date, so "today" matches the user's timezone.
            'date' => 'nullable|date_format:Y-m-d',
            'scope' => 'nullable|in:mine,all',
        ]);

        // An explicit ?date= shows that day; otherwise "today" is the client's local date.
        $today = $request->filled('date')
            ? CarbonImmutable::parse($request->input('date'))->startOfDay()
            : LocalDate::today($request);
        $todayStr = $today->toDateString();
        $weekStart = $today->startOfWeek();               // Monday
        $lastWeekStart = $weekStart->subWeek();
        $horizon = $today->addDays(7)->toDateString();
        $projectIds = $this->accessibleProjectIds($workspace, $user);
        $mine = $request->input('scope', 'mine') === 'mine';

        $base = fn (): Builder => Task::query()
            ->whereIn('project_id', $projectIds)
            ->whereNull('parent_id')
            ->when($mine, fn ($q) => $q->where(fn ($w) => $w
                ->whereHas('assignees', fn ($a) => $a->where('users.id', $user->id))
                ->orWhere(fn ($u) => $u->doesntHave('assignees')->where('created_by', $user->id))));
        $open = fn (): Builder => $base()->where('status', '!=', 'done');

        $list = fn (Builder $q, int $limit = 10) => $q
            ->with(['project:id,name', 'assignees:id,name', 'labels:id,name,color'])
            ->orderBy('due_date')->orderBy('position')
            ->limit($limit)
            ->get(['id', 'project_id', 'title', 'status', 'priority', 'due_date', 'original_due_date', 'planned_minutes', 'sprint_id', 'milestone_id']);

        $completedThisWeek = $base()->where('status', 'done')
            ->where('completed_at', '>=', $weekStart)->where('completed_at', '<', $today->addDay())->count();
        $completedLastWeek = $base()->where('status', 'done')
            ->where('completed_at', '>=', $lastWeekStart)->where('completed_at', '<', $weekStart)->count();

        $loggedToday = (int) DB::table('task_time_logs')
            ->join('tasks', 'task_time_logs.task_id', '=', 'tasks.id')
            ->whereIn('tasks.project_id', $projectIds)
            ->where('task_time_logs.user_id', $user->id)
            ->where('task_time_logs.started_at', '>=', $today)
            ->where('task_time_logs.started_at', '<', $today->addDay())
            ->sum('task_time_logs.duration_minutes');

        $total = $base()->count();
        $done = $base()->where('status', 'done')->count();

        return response()->json([
            'date' => $todayStr,
            'scope' => $mine ? 'mine' : 'all',
            'counts' => [
                'total' => $total,
                'done' => $done,
                'open' => $total - $done,
                'overdue' => $open()->whereDate('due_date', '<', $todayStr)->count(),
                'due_today' => $open()->whereDate('due_date', $todayStr)->count(),
                'due_next_7_days' => $open()->whereDate('due_date', '>', $todayStr)->whereDate('due_date', '<=', $horizon)->count(),
                'rescheduled' => $open()->whereNotNull('original_due_date')->whereColumn('due_date', '!=', 'original_due_date')->count(),
                'in_progress' => $open()->whereIn('status', ['in_progress', 'in_review'])->count(),
                'completion_rate' => $total > 0 ? round($done / $total * 100, 1) : 0,
            ],
            'trend' => [
                'completed_this_week' => $completedThisWeek,
                'completed_last_week' => $completedLastWeek,
                'created_this_week' => $base()->where('created_at', '>=', $weekStart)->count(),
            ],
            'today' => [
                'planned_minutes' => (int) $open()->whereDate('due_date', $todayStr)->sum('planned_minutes')
                    + (int) $base()->where('status', 'done')->whereDate('due_date', $todayStr)->sum('planned_minutes'),
                'planned_minutes_remaining' => (int) $open()->whereDate('due_date', $todayStr)->sum('planned_minutes'),
                'logged_minutes' => $loggedToday,
                'tasks' => $list($open()->whereDate('due_date', $todayStr), 20),
            ],
            'overdue' => $list($open()->whereDate('due_date', '<', $todayStr)),
            'upcoming' => $list($open()->whereDate('due_date', '>', $todayStr)->whereDate('due_date', '<=', $horizon)),
            'in_progress' => $list($open()->whereIn('status', ['in_progress', 'in_review'])),
        ]);
    }
}
