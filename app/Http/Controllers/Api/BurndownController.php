<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Sprint;
use App\Models\Workspace;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;

class BurndownController extends Controller
{
    public function show(Workspace $workspace, Project $project, Sprint $sprint): JsonResponse
    {
        $this->projectGate($workspace, $project);
        abort_if($sprint->project_id !== $project->id, 404);

        // Top-level sprint tasks. Burn story points when the sprint has any; otherwise burn
        // task counts, so plans without estimates still get a meaningful chart.
        $tasks = $sprint->tasks()
            ->whereNull('parent_id')
            ->get(['id', 'estimate', 'status', 'completed_at']);

        $unit = $tasks->sum(fn ($t) => (int) $t->estimate) > 0 ? 'points' : 'tasks';
        $weight = fn ($t) => $unit === 'points' ? (int) $t->estimate : 1;
        $total = (int) $tasks->sum($weight);

        $sprintInfo = [
            'id' => $sprint->id,
            'name' => $sprint->name,
            'start_date' => $sprint->start_date?->toDateString(),
            'end_date' => $sprint->end_date?->toDateString(),
            'total_points' => $total,
            'unit' => $unit,
            'total_tasks' => $tasks->count(),
            'done_tasks' => $tasks->where('status', 'done')->count(),
        ];

        if (! $sprint->start_date || ! $sprint->end_date) {
            return response()->json(['sprint' => $sprintInfo, 'daily' => []]);
        }

        $start = $sprint->start_date->copy()->startOfDay();
        $end = $sprint->end_date->copy()->startOfDay();
        $today = now()->startOfDay();
        // Plot up to the sprint end, or up to today for a sprint still in progress.
        $plotEnd = $end->lt($today) ? $end : $today;

        // A task counts as burned from the day it was completed (completed_at is cleared when a
        // task is reopened, so reopened work goes back into "remaining").
        $done = $tasks->filter(fn ($t) => $t->status === 'done')
            ->map(fn ($t) => ['day' => ($t->completed_at ?? $start)->copy()->startOfDay(), 'w' => $weight($t)]);

        $totalDays = max(1, $start->diffInDays($end));
        $daily = [];

        if ($start->lte($plotEnd)) {
            foreach (CarbonPeriod::create($start, $plotEnd) as $date) {
                $burned = $done->filter(fn ($d) => $d['day']->lte($date))->sum('w');
                $ideal = max(0, (int) round($total * (1 - $start->diffInDays($date) / $totalDays)));
                $daily[] = [
                    'date' => $date->toDateString(),
                    'remaining_points' => max(0, $total - $burned),
                    'ideal_points' => $ideal,
                ];
            }
        }

        return response()->json(['sprint' => $sprintInfo, 'daily' => $daily]);
    }
}
