<?php

namespace App\Http\Controllers\Api;

use App\Events\TaskCreated as TaskCreatedEvent;
use App\Events\TaskDeleted as TaskDeletedEvent;
use App\Events\TaskUpdated as TaskUpdatedEvent;
use App\Http\Controllers\Controller;
use App\Jobs\EvaluateAutomationRules;
use App\Jobs\SendTaskAssignedNotification;
use App\Jobs\SendTaskWatcherNotification;
use App\Jobs\WebhookDispatchJob;
use App\Models\Project;
use App\Models\ProjectStatus;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Models\Workspace;
use App\Support\AttachmentFiles;
use App\Support\LocalDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TaskController extends Controller
{
    public function index(Request $request, Workspace $workspace, Project $project): JsonResponse
    {
        $this->projectGate($workspace, $project);

        $query = $project->tasks()
            ->whereNull('parent_id')
            ->with([
                'assignees', 'creator:id,name', 'labels',
                'children.assignees',
                'projectStatus:id,name,color,slug,is_done,position',
                'sprint:id,name,start_date,end_date,status',
            ]);

        // ── Filters ─────────────────────────────────────────────────────────
        if ($request->filled('label_ids')) {
            $ids = (array) $request->label_ids;
            $query->whereHas('labels', fn ($q) => $q->whereIn('labels.id', $ids));
        }

        if ($request->filled('assignee_ids')) {
            $ids = (array) $request->assignee_ids;
            $query->whereHas('assignees', fn ($q) => $q->whereIn('users.id', $ids));
        }

        if ($request->filled('milestone_id')) {
            $query->where('milestone_id', $request->milestone_id);
        }

        if ($request->filled('sprint_id')) {
            $query->where('sprint_id', $request->sprint_id);
        }

        if ($request->filled('due_date_from')) {
            $query->whereDate('due_date', '>=', $request->due_date_from);
        }

        if ($request->filled('due_date_to')) {
            $query->whereDate('due_date', '<=', $request->due_date_to);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->boolean('has_subtasks')) {
            $query->whereHas('children');
        }

        if ($request->boolean('is_overdue')) {
            $query->whereDate('due_date', '<', LocalDate::todayString($request))
                ->where('status', '!=', 'done');
        }

        if ($request->filled('watcher_id')) {
            $query->whereHas('watchers', fn ($q) => $q->where('users.id', $request->watcher_id));
        }

        // Open tasks whose due date moved away from the originally planned date.
        if ($request->boolean('is_rescheduled')) {
            $query->where('status', '!=', 'done')
                ->whereNotNull('original_due_date')
                ->whereColumn('due_date', '!=', 'original_due_date');
        }

        if ($request->filled('search')) {
            $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr((string) $request->search, 0, 100)).'%';
            $query->where(fn ($q) => $q->where('title', 'ilike', $term)->orWhere('description', 'ilike', $term));
        }

        // ── Sorting ──────────────────────────────────────────────────────────
        $allowedSorts = ['due_date', 'created_at', 'title', 'estimate'];
        $sortBy = in_array($request->sort_by, $allowedSorts, true) ? $request->sort_by : null;
        $sortDir = $request->sort_dir === 'desc' ? 'desc' : 'asc';

        if ($sortBy) {
            $query->orderBy($sortBy, $sortDir);
        } else {
            $query->orderBy('status')->orderBy('position');
        }

        $tasks = $query->get();

        // Group by project_status_id when available, otherwise fall back to status
        if ($tasks->whereNotNull('project_status_id')->isNotEmpty()) {
            return response()->json($tasks->groupBy('project_status_id'));
        }

        return response()->json($tasks->groupBy('status'));
    }

    public function store(Request $request, Workspace $workspace, Project $project): JsonResponse
    {
        $this->projectRoleGate($workspace, $project, ['owner', 'admin', 'member']);

        $request->validate([
            'title' => 'required_without:template_id|string|max:255',
            'description' => 'nullable|string',
            'priority' => 'in:low,medium,high',
            'due_date' => 'nullable|date',
            'started_at' => 'nullable|date',
            'milestone_id' => ['nullable', 'string', Rule::exists('milestones', 'id')->where('project_id', $project->id)],
            'sprint_id' => ['nullable', 'string', Rule::exists('sprints', 'id')->where('project_id', $project->id)],
            'project_status_id' => ['nullable', 'string', Rule::exists('project_statuses', 'id')->where('project_id', $project->id)],
            'estimate' => 'nullable|integer|min:0|max:9999',
            'planned_minutes' => 'nullable|integer|min:0|max:1440',
            'assignee_ids' => 'nullable|array',
            'assignee_ids.*' => ['string', Rule::exists('workspace_members', 'user_id')->where('workspace_id', $workspace->id)],
            'label_ids' => 'nullable|array',
            'label_ids.*' => ['string', Rule::exists('labels', 'id')->where('workspace_id', $workspace->id)],
            'template_id' => ['nullable', 'string', Rule::exists('task_templates', 'id')->where('project_id', $project->id)],
        ]);

        // Merge template defaults (request values override template)
        $templateData = [];
        if ($request->filled('template_id')) {
            $tpl = TaskTemplate::find($request->template_id);
            if ($tpl && $tpl->project_id === $project->id) {
                $templateData = [
                    'title' => $tpl->default_title ?? 'New Task',
                    'description' => $tpl->description,
                    'priority' => $tpl->priority,
                    'estimate' => $tpl->estimate,
                    'label_ids' => $tpl->label_ids ?? [],
                ];
            }
        }

        // Resolve project_status_id and derive status
        $projectStatusId = $request->project_status_id;
        $statusSlug = 'todo';
        if ($projectStatusId) {
            $ps = ProjectStatus::find($projectStatusId);
            if ($ps) {
                $statusSlug = $ps->slug ?? ($ps->is_done ? 'done' : 'todo');
            }
        } else {
            // Default to first status of this project
            $defaultPs = $project->statuses()->where('is_default', true)->first()
                ?? $project->statuses()->orderBy('position')->first();
            if ($defaultPs) {
                $projectStatusId = $defaultPs->id;
                $statusSlug = $defaultPs->slug ?? 'todo';
            }
        }

        /** @var User $user */
        $user = $request->user();

        $position = $project->tasks()
            ->where('status', $statusSlug)
            ->max('position') + 1;

        $task = Task::create(array_merge($templateData, [
            'project_id' => $project->id,
            'created_by' => $user->id,
            'title' => $request->title ?? ($templateData['title'] ?? 'New Task'),
            'description' => $request->description ?? ($templateData['description'] ?? null),
            'priority' => $request->priority ?? ($templateData['priority'] ?? 'medium'),
            'due_date' => $request->due_date,
            'started_at' => $request->started_at,
            'milestone_id' => $request->milestone_id,
            'sprint_id' => $request->sprint_id,
            'project_status_id' => $projectStatusId,
            'estimate' => $request->estimate ?? ($templateData['estimate'] ?? null),
            'planned_minutes' => $request->planned_minutes,
            'position' => $position,
            'status' => $statusSlug,
        ]));

        if ($request->filled('assignee_ids')) {
            $task->assignees()->sync($request->assignee_ids);
            foreach ($task->assignees as $assignee) {
                if ($assignee->id !== $user->id) {
                    SendTaskAssignedNotification::dispatch($task, $assignee);
                }
            }
        } else {
            // Auto-assign creator so the task surfaces in their "My Tasks" dashboard
            $task->assignees()->sync([$user->id]);
        }

        // Apply label_ids from request or template
        $labelIds = $request->filled('label_ids')
            ? $request->label_ids
            : ($templateData['label_ids'] ?? null);
        if ($labelIds) {
            $task->labels()->sync($labelIds);
        }

        // Activity log
        DB::table('activity_logs')->insert([
            'id' => (string) Str::uuid(),
            'workspace_id' => $project->workspace_id,
            'user_id' => $user->id,
            'subject_type' => 'task',
            'subject_id' => $task->id,
            'action' => 'task_created',
            'payload' => json_encode(['title' => $task->title, 'priority' => $task->priority]),
            'created_at' => now(),
        ]);

        // Dispatch automation rules + webhook + real-time broadcast
        EvaluateAutomationRules::dispatch($task, 'task_created', [], $user->id);
        WebhookDispatchJob::dispatch($project->workspace_id, 'task.created', [
            'task_id' => $task->id,
            'title' => $task->title,
            'project_id' => $project->id,
            'created_by' => $user->id,
        ]);
        broadcast(new TaskCreatedEvent($task->load(['assignees', 'labels', 'projectStatus'])))->toOthers();

        return response()->json($task->load(['assignees', 'labels', 'projectStatus']), 201);
    }

    public function show(Workspace $workspace, Project $project, Task $task): JsonResponse
    {
        $this->projectGate($workspace, $project);
        abort_if($task->project_id !== $project->id, 404);

        return response()->json(
            $task->load([
                'assignees', 'creator:id,name,email',
                'comments.user:id,name,email',
                'labels', 'attachments.uploader:id,name',
                'watchers', 'milestone:id,name',
                'sprint:id,name,status', 'children.assignees',
                'customFieldValues.definition',
            ])
        );
    }

    public function update(Request $request, Workspace $workspace, Project $project, Task $task): JsonResponse
    {
        $this->projectRoleGate($workspace, $project, ['owner', 'admin', 'member']);
        abort_if($task->project_id !== $project->id, 404);

        $request->validate([
            'assignee_ids' => 'sometimes|nullable|array',
            'assignee_ids.*' => ['string', Rule::exists('workspace_members', 'user_id')->where('workspace_id', $workspace->id)],
            'label_ids' => 'sometimes|nullable|array',
            'label_ids.*' => ['string', Rule::exists('labels', 'id')->where('workspace_id', $workspace->id)],
            'sprint_id' => ['sometimes', 'nullable', 'string', Rule::exists('sprints', 'id')->where('project_id', $project->id)],
            'project_status_id' => ['sometimes', 'nullable', 'string', Rule::exists('project_statuses', 'id')->where('project_id', $project->id)],
            'estimate' => 'sometimes|nullable|integer|min:0|max:9999',
            'planned_minutes' => 'sometimes|nullable|integer|min:0|max:1440',
            'is_backlog' => 'sometimes|boolean',
            'title' => 'sometimes|required|string|max:255',
            'description' => 'sometimes|nullable|string',
            'status' => 'sometimes|in:todo,in_progress,in_review,done',
            'priority' => 'sometimes|in:low,medium,high',
            'due_date' => 'sometimes|nullable|date',
            'started_at' => 'sometimes|nullable|date',
            'milestone_id' => ['sometimes', 'nullable', 'string', Rule::exists('milestones', 'id')->where('project_id', $project->id)],
            'position' => 'sometimes|integer',
            'backlog_position' => 'sometimes|nullable|integer',
        ]);

        $oldStatus = $task->status;

        $updateData = $request->only([
            'title', 'description', 'status', 'priority', 'due_date', 'started_at',
            'milestone_id', 'sprint_id', 'project_status_id', 'estimate', 'planned_minutes', 'position',
            'is_backlog', 'backlog_position',
        ]);

        // Status/column consistency and status history are handled by the Task model.
        $oldProjectStatusId = $task->project_status_id;
        $task->update($updateData);
        $newProjectStatusId = $task->project_status_id;

        // Notify watchers when status changes
        if ($task->status !== $oldStatus) {
            $actorId = $request->user()->id;
            foreach ($task->watchers as $watcher) {
                if ($watcher->id !== $actorId) {
                    SendTaskWatcherNotification::dispatch($task, $watcher, 'status_changed', [
                        'from' => $oldStatus,
                        'to' => $task->status,
                    ]);
                }
            }
        }

        if ($request->has('assignee_ids')) {
            $oldIds = $task->assignees()->pluck('users.id')->all();
            $newIds = $request->assignee_ids ?? [];
            $task->assignees()->sync($newIds);
            $addedIds = array_diff($newIds, $oldIds);
            $currentUserId = $request->user()->id;
            if ($addedIds) {
                $task->load('assignees');
                foreach ($task->assignees->whereIn('id', $addedIds) as $assignee) {
                    if ($assignee->id !== $currentUserId) {
                        SendTaskAssignedNotification::dispatch($task, $assignee);
                    }
                    DB::table('activity_logs')->insert([
                        'id' => (string) Str::uuid(),
                        'workspace_id' => $project->workspace_id,
                        'user_id' => $currentUserId,
                        'subject_type' => 'task',
                        'subject_id' => $task->id,
                        'action' => 'assignee_added',
                        'payload' => json_encode(['new_value' => $assignee->name]),
                        'created_at' => now(),
                    ]);
                    EvaluateAutomationRules::dispatch($task, 'assignee_added', [
                        'user_id' => $assignee->id,
                    ], $currentUserId);
                }
            }
        }

        if ($request->has('label_ids')) {
            $task->labels()->sync($request->label_ids ?? []);
        }

        // Activity log for status change (from either project_status_id or status)
        if ($newProjectStatusId !== $oldProjectStatusId && $newProjectStatusId) {
            $request->merge(['project_status_id' => $newProjectStatusId]);
            DB::table('activity_logs')->insert([
                'id' => (string) Str::uuid(),
                'workspace_id' => $project->workspace_id,
                'user_id' => $request->user()->id,
                'subject_type' => 'task',
                'subject_id' => $task->id,
                'action' => 'status_changed',
                'payload' => json_encode([
                    'from_status_id' => $oldProjectStatusId,
                    'to_status_id' => $request->project_status_id,
                    'new_value' => $task->status,
                ]),
                'created_at' => now(),
            ]);

            EvaluateAutomationRules::dispatch($task, 'status_changed', [
                'from_status_id' => $oldProjectStatusId,
                'to_status_id' => $request->project_status_id,
            ], $request->user()->id);

            WebhookDispatchJob::dispatch($project->workspace_id, 'task.status_changed', [
                'task_id' => $task->id,
                'from_status_id' => $oldProjectStatusId,
                'to_status_id' => $request->project_status_id,
                'project_id' => $project->id,
            ]);
        }

        // Activity log for title/description changes
        foreach (['title', 'description'] as $field) {
            if ($request->filled($field)) {
                DB::table('activity_logs')->insert([
                    'id' => (string) Str::uuid(),
                    'workspace_id' => $project->workspace_id,
                    'user_id' => $request->user()->id,
                    'subject_type' => 'task',
                    'subject_id' => $task->id,
                    'action' => "task_{$field}_updated",
                    'payload' => json_encode(['new_value' => $request->$field]),
                    'created_at' => now(),
                ]);
            }
        }

        WebhookDispatchJob::dispatch($project->workspace_id, 'task.updated', [
            'task_id' => $task->id,
            'project_id' => $project->id,
            'updated_by' => $request->user()->id,
        ]);
        broadcast(new TaskUpdatedEvent($task->load(['assignees', 'labels', 'projectStatus'])))->toOthers();

        return response()->json($task->load(['assignees', 'labels']));
    }

    public function destroy(Workspace $workspace, Project $project, Task $task): JsonResponse
    {
        $this->projectRoleGate($workspace, $project, ['owner', 'admin', 'member']);
        abort_if($task->project_id !== $project->id, 404);

        /** @var User $user */
        $user = Auth::user();

        DB::table('activity_logs')->insert([
            'id' => (string) Str::uuid(),
            'workspace_id' => $project->workspace_id,
            'user_id' => $user->id,
            'subject_type' => 'task',
            'subject_id' => $task->id,
            'action' => 'task_deleted',
            'payload' => json_encode(['title' => $task->title]),
            'created_at' => now(),
        ]);

        WebhookDispatchJob::dispatch($project->workspace_id, 'task.deleted', [
            'task_id' => $task->id,
            'title' => $task->title,
            'project_id' => $project->id,
            'deleted_by' => $user->id,
        ]);
        $taskId = $task->id;
        $taskStatus = $task->status;
        $task->delete();
        AttachmentFiles::purge();
        broadcast(new TaskDeletedEvent($taskId, $project->id, $taskStatus))->toOthers();

        return response()->json(null, 204);
    }

    public function watch(Request $request, Task $task): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $workspace = $task->project->workspace;
        $this->wsGate($workspace, ['owner', 'admin', 'member']);

        $task->watchers()->syncWithoutDetaching([$user->id]);

        return response()->json(['message' => 'Watching.']);
    }

    public function unwatch(Request $request, Task $task): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $workspace = $task->project->workspace;
        $this->wsGate($workspace, ['owner', 'admin', 'member']);

        $task->watchers()->detach($user->id);

        return response()->json(null, 204);
    }

    public function indexSubtasks(Workspace $workspace, Project $project, Task $task): JsonResponse
    {
        $this->projectGate($workspace, $project);
        abort_if($task->project_id !== $project->id, 404);

        return response()->json(
            $task->children()->with(['assignees', 'labels'])->get()
        );
    }

    public function storeSubtask(Request $request, Workspace $workspace, Project $project, Task $task): JsonResponse
    {
        // The route parameter is {task}; it was bound as $parent, which Laravel resolved to an
        // empty model, so every subtask creation returned 404.
        $parent = $task;
        $this->projectRoleGate($workspace, $project, ['owner', 'admin', 'member']);
        abort_if($parent->project_id !== $project->id, 404);

        $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'priority' => 'in:low,medium,high',
            'due_date' => 'nullable|date',
            'assignee_ids' => 'nullable|array',
            'assignee_ids.*' => ['string', Rule::exists('workspace_members', 'user_id')->where('workspace_id', $workspace->id)],
        ]);

        $position = $parent->children()->max('position') + 1;

        $subtask = Task::create([
            'project_id' => $project->id,
            'parent_id' => $parent->id,
            'created_by' => $request->user()->id,
            'title' => $request->title,
            'description' => $request->description,
            'priority' => $request->priority ?? 'medium',
            'due_date' => $request->due_date,
            'position' => $position,
            'status' => 'todo',
        ]);

        if ($request->filled('assignee_ids')) {
            $subtask->assignees()->sync($request->assignee_ids);
            $currentUserId = $request->user()->id;
            foreach ($subtask->assignees as $assignee) {
                if ($assignee->id !== $currentUserId) {
                    SendTaskAssignedNotification::dispatch($subtask, $assignee);
                }
            }
        }

        return response()->json($subtask->load(['assignees', 'parent']), 201);
    }

    public function reorder(Request $request, Workspace $workspace, Project $project): JsonResponse
    {
        $this->projectRoleGate($workspace, $project, ['owner', 'admin', 'member']);

        $request->validate([
            'tasks' => 'required|array',
            'tasks.*.id' => 'required|string',
            'tasks.*.status' => 'nullable|in:todo,in_progress,in_review,done',
            'tasks.*.project_status_id' => 'nullable|string|exists:project_statuses,id',
            'tasks.*.position' => 'required|integer',
        ]);

        DB::transaction(function () use ($request, $project) {
            foreach ($request->tasks as $item) {
                $update = ['position' => $item['position']];

                if (! empty($item['project_status_id'])) {
                    $update['project_status_id'] = $item['project_status_id'];
                } elseif (! empty($item['status'])) {
                    $update['status'] = $item['status'];
                }

                // Eloquent save (not a raw update) so the Task model keeps status/column
                // consistent and records status history for drag-and-drop moves too.
                $task = $project->tasks()->find($item['id']);
                $task?->fill($update)->save();
            }
        });

        return response()->json(['message' => 'Reordered.']);
    }

    /**
     * Cross-project task list scoped to a workspace.
     * Supports filtering by assignee_id, status, and pagination via per_page.
     */
    public function workspaceIndex(Request $request, Workspace $workspace): JsonResponse
    {
        $user = $this->wsGate($workspace);

        $query = Task::whereIn('project_id', $this->accessibleProjectIds($workspace, $user))
            ->whereNull('parent_id')
            ->with(['project:id,name', 'assignees:id,name']);

        if ($request->filled('assignee_id')) {
            $query->whereHas('assignees', fn ($q) => $q->where('users.id', $request->assignee_id));
        }

        if ($request->filled('status')) {
            $status = $request->status;
            if ($status === 'open') {
                $query->where('status', '!=', 'done');
            } else {
                $query->where('status', $status);
            }
        }

        $perPage = min((int) ($request->per_page ?? 20), 100);

        $tasks = $query->orderBy('due_date')->orderBy('created_at', 'desc')->paginate($perPage);

        $data = $tasks->getCollection()->map(fn (Task $t) => [
            'id' => $t->id,
            'title' => $t->title,
            'status' => $t->status,
            'priority' => $t->priority,
            'due_date' => $t->due_date?->toDateString(),
            'project_id' => $t->project_id,
            'project_name' => $t->project?->name,
        ]);

        return response()->json($data);
    }
}
