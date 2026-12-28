<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Workspace;
use App\Support\LocalDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WorkloadController extends Controller
{
    public function index(Request $request, Workspace $workspace, Project $project): JsonResponse
    {
        $this->projectGate($workspace, $project);

        $request->validate([
            'sprint_id' => ['nullable', 'string', Rule::exists('sprints', 'id')->where('project_id', $project->id)],
            'include_done' => 'nullable|boolean',
        ]);

        // Workload is the work still to do: open top-level tasks, unless asked otherwise.
        $query = $project->tasks()
            ->whereNull('parent_id')
            ->with('assignees:id,name,email');

        if (! $request->boolean('include_done')) {
            $query->where('status', '!=', 'done');
        }
        if ($request->filled('sprint_id')) {
            $query->where('sprint_id', $request->sprint_id);
        }

        $tasks = $query->orderBy('due_date')->get(['id', 'title', 'due_date', 'status', 'priority', 'estimate', 'planned_minutes', 'project_status_id']);

        $today = LocalDate::todayString($request);
        $byAssignee = [];
        $bucket = function (string $id, string $name, ?string $email) use (&$byAssignee) {
            $byAssignee[$id] ??= [
                'user' => ['id' => $id, 'name' => $name, 'email' => $email],
                'tasks' => [],
                'total_tasks' => 0,
                'overdue_count' => 0,
                'total_estimate' => 0,
                'planned_minutes' => 0,
                'today_planned_minutes' => 0,
                'daily_planned_minutes' => [],   // due date => planned minutes
            ];
        };
        $add = function (string $id, $task) use (&$byAssignee, $today) {
            $due = $task->due_date?->toDateString();
            $isOverdue = $due && $due < $today && $task->status !== 'done';
            $minutes = (int) $task->planned_minutes;
            $b = &$byAssignee[$id];
            $b['tasks'][] = [
                'id' => $task->id,
                'title' => $task->title,
                'due_date' => $due,
                'status' => $task->status,
                'priority' => $task->priority,
                'estimate' => $task->estimate,
                'planned_minutes' => $task->planned_minutes,
                'is_overdue' => $isOverdue,
            ];
            $b['total_tasks']++;
            $b['total_estimate'] += (int) $task->estimate;
            $b['planned_minutes'] += $minutes;
            if ($isOverdue) {
                $b['overdue_count']++;
            }
            if ($due) {
                $b['daily_planned_minutes'][$due] = ($b['daily_planned_minutes'][$due] ?? 0) + $minutes;
                if ($due === $today) {
                    $b['today_planned_minutes'] += $minutes;
                }
            }
        };

        foreach ($tasks as $task) {
            if ($task->assignees->isEmpty()) {
                $bucket('unassigned', 'Unassigned', null);
                $add('unassigned', $task);

                continue;
            }
            foreach ($task->assignees as $assignee) {
                $bucket($assignee->id, $assignee->name, $assignee->email);
                $add($assignee->id, $task);
            }
        }

        // Most loaded first; the Unassigned bucket last.
        $rows = array_values($byAssignee);
        usort($rows, fn ($a, $b) => [($a['user']['id'] === 'unassigned'), $b['total_tasks']] <=> [($b['user']['id'] === 'unassigned'), $a['total_tasks']]);

        return response()->json($rows);
    }
}
