<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Task;
use App\Models\Workspace;
use App\Support\AttachmentFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class BulkTaskController extends Controller
{
    public function __invoke(Request $request, Workspace $workspace, Project $project): JsonResponse
    {
        $this->projectRoleGate($workspace, $project, ['owner', 'admin', 'member']);

        $request->validate([
            'task_ids' => 'required|array|min:1',
            'task_ids.*' => 'required|string|exists:tasks,id',
            'action' => 'required|in:move_status,assign,add_label,remove_label,set_milestone,delete',
            'payload' => 'sometimes|array',
            'payload.status' => 'required_if:action,move_status|in:todo,in_progress,in_review,done',
            // Referenced records must belong to this workspace / project (tenant isolation).
            'payload.user_id' => ['required_if:action,assign', 'string',
                Rule::exists('workspace_members', 'user_id')->where('workspace_id', $workspace->id)],
            'payload.label_id' => ['required_if:action,add_label', 'required_if:action,remove_label', 'string',
                Rule::exists('labels', 'id')->where('workspace_id', $workspace->id)],
            'payload.milestone_id' => ['nullable', 'string',
                Rule::exists('milestones', 'id')->where('project_id', $project->id)],
        ]);

        // Scope to this project for workspace safety
        $tasks = Task::whereIn('id', $request->task_ids)
            ->where('project_id', $project->id)
            ->get();

        $updated = 0;
        $failed = 0;
        $actor = $request->user();
        $payload = $request->payload ?? [];

        foreach ($tasks as $task) {
            try {
                $this->applyAction($task, $request->action, $payload, $actor, $workspace);
                $updated++;
            } catch (\Throwable) {
                $failed++;
            }
        }

        if ($request->action === 'delete') {
            AttachmentFiles::purge();
        }

        return response()->json(compact('updated', 'failed'));
    }

    private function applyAction(Task $task, string $action, array $payload, $actor, Workspace $workspace): void
    {
        match ($action) {
            'move_status' => $task->update(['status' => $payload['status']]),
            'assign' => $task->assignees()->syncWithoutDetaching([$payload['user_id']]),
            'add_label' => $task->labels()->syncWithoutDetaching([$payload['label_id']]),
            'remove_label' => $task->labels()->detach($payload['label_id']),
            'set_milestone' => $task->update(['milestone_id' => $payload['milestone_id'] ?? null]),
            'delete' => $task->delete(),
        };

        if ($action !== 'delete') {
            DB::table('activity_logs')->insert([
                'id' => (string) Str::uuid(),
                'workspace_id' => $workspace->id,
                'user_id' => $actor->id,
                'subject_type' => 'task',
                'subject_id' => $task->id,
                'action' => 'bulk_'.$action,
                'payload' => json_encode($payload),
                'created_at' => now(),
            ]);
        }
    }
}
