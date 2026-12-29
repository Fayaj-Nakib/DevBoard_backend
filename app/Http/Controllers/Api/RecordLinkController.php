<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\TrackerAccess;
use App\Http\Controllers\Controller;
use App\Models\Record;
use App\Models\RecordLink;
use App\Models\RecordType;
use App\Models\Task;
use App\Models\User;
use App\Models\Workspace;
use App\Records\RecordQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Links from a tracker row to tasks and to other rows of the same workspace.
 * A link never changes the task or row it points to; deleting either removes only the link.
 */
class RecordLinkController extends Controller
{
    use TrackerAccess;

    /** GET …/records/{record}/links: linked tasks and rows (both directions). */
    public function index(Workspace $workspace, RecordType $recordType, Record $record): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $record = $this->recordIn($this->typeIn($workspace, $recordType), $record);

        return response()->json($this->linksOf($record, $workspace, $user));
    }

    /** POST …/records/{record}/links {task_id | target_record_id, relation?} */
    public function store(Request $request, Workspace $workspace, RecordType $recordType, Record $record): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $record = $this->recordIn($this->typeIn($workspace, $recordType), $record);
        $data = $request->validate([
            'task_id' => 'required_without:target_record_id|prohibits:target_record_id|nullable|uuid',
            'target_record_id' => 'required_without:task_id|nullable|uuid',
            'relation' => ['nullable', Rule::in(RecordLink::RELATIONS)],
        ]);

        if (! empty($data['task_id'])) {
            $task = Task::with('project')->find($data['task_id']);
            // A task in another workspace, or in a project this person cannot see, is refused.
            abort_if($task === null || $task->project?->workspace_id !== $workspace->id
                || ! $this->accessibleProjectIds($workspace, $user)->contains($task->project_id), 403);
            $match = ['record_id' => $record->id, 'task_id' => $task->id];
        } else {
            $target = Record::find($data['target_record_id']);
            abort_if($target === null || $target->workspace_id !== $workspace->id, 403);
            if ($target->id === $record->id) {
                throw ValidationException::withMessages(['target_record_id' => 'A row cannot be linked to itself.']);
            }
            // One link per pair, whichever side it was made from.
            $existing = RecordLink::where(fn ($q) => $q->where('record_id', $record->id)->where('target_record_id', $target->id))
                ->orWhere(fn ($q) => $q->where('record_id', $target->id)->where('target_record_id', $record->id))
                ->first();
            if ($existing !== null) {
                return response()->json($existing);
            }
            $match = ['record_id' => $record->id, 'target_record_id' => $target->id];
        }

        if ($existing = RecordLink::where($match)->first()) {
            return response()->json($existing);
        }
        if (RecordLink::where('record_id', $record->id)->count() >= RecordLink::MAX_PER_RECORD) {
            throw ValidationException::withMessages(['record' => 'A row can have at most '.RecordLink::MAX_PER_RECORD.' links.']);
        }

        $link = RecordLink::create($match + [
            'workspace_id' => $workspace->id,
            'relation' => $data['relation'] ?? 'related',
            'created_by' => $user->id,
        ]);

        return response()->json($link, 201);
    }

    public function destroy(Workspace $workspace, RecordType $recordType, Record $record, RecordLink $recordLink): JsonResponse
    {
        $this->trackerMember($workspace);
        $record = $this->recordIn($this->typeIn($workspace, $recordType), $record);
        abort_if($recordLink->record_id !== $record->id && $recordLink->target_record_id !== $record->id, 404);
        $recordLink->delete();

        return response()->json(null, 204);
    }

    /**
     * GET /tasks/{task}/record-links: rows linked to a task, for the task modal. Guests (who
     * have no tracker access) see only how many there are.
     */
    public function forTask(Task $task): JsonResponse
    {
        $this->taskGuestCheck($task);
        /** @var User $user */
        $user = auth()->user();
        $workspace = $task->project->workspace;

        $links = RecordLink::where('task_id', $task->id)->with('record.recordType:id,slug,name,icon')->orderBy('created_at')->get();
        if (! in_array($workspace->userRole($user), self::TRACKER_MEMBERS, true)) {
            return response()->json(['records' => [], 'private_count' => $links->count()]);
        }

        return response()->json([
            'records' => $links->map(fn (RecordLink $l) => [
                'link_id' => $l->id,
                'relation' => $l->relation,
                'record' => $this->recordSummary($l->record),
            ])->values(),
            'private_count' => 0,
        ]);
    }

    /** GET /workspaces/{ws}/record-search?q=: rows in any tracker of the workspace, for linking. */
    public function search(Request $request, Workspace $workspace): JsonResponse
    {
        $this->trackerMember($workspace);
        $data = $request->validate(['q' => 'required|string|min:1|max:200', 'exclude' => 'nullable|uuid']);
        $like = '%'.RecordQuery::escapeLike(mb_strtolower(trim($data['q']))).'%';

        $rows = Record::where('workspace_id', $workspace->id)
            ->whereNull('archived_at')
            ->whereHas('recordType', fn ($q) => $q->whereNull('archived_at'))
            ->whereRaw("lower(title) LIKE ? ESCAPE '!'", [$like])
            ->when($data['exclude'] ?? null, fn ($q, $id) => $q->whereKeyNot($id))
            ->with('recordType:id,slug,name,icon')
            ->orderBy('title')
            ->limit(20)
            ->get();

        return response()->json($rows->map(fn (Record $r) => $this->recordSummary($r))->values());
    }

    /* ── helpers ───────────────────────────────────────────────────────── */

    private function linksOf(Record $record, Workspace $workspace, User $user): array
    {
        $links = RecordLink::where('record_id', $record->id)->orWhere('target_record_id', $record->id)
            ->with(['task.project:id,name', 'task.assignees:id,name', 'record.recordType:id,slug,name,icon', 'target.recordType:id,slug,name,icon'])
            ->orderBy('created_at')
            ->get();
        $visible = $this->accessibleProjectIds($workspace, $user);

        $tasks = $links->whereNotNull('task_id')->map(function (RecordLink $l) use ($visible) {
            $t = $l->task;
            if (! $visible->contains($t->project_id)) {
                return ['link_id' => $l->id, 'relation' => $l->relation, 'private' => true];
            }

            return ['link_id' => $l->id, 'relation' => $l->relation, 'private' => false, 'task' => [
                'id' => $t->id,
                'title' => $t->title,
                'status' => $t->status,
                'done' => $t->status === 'done',
                'due_date' => $t->due_date?->format('Y-m-d'),
                'project_id' => $t->project_id,
                'project_name' => $t->project?->name,
                'assignees' => $t->assignees->map(fn ($a) => ['id' => $a->id, 'name' => $a->name])->values(),
            ]];
        })->values();

        $records = $links->whereNotNull('target_record_id')->map(function (RecordLink $l) use ($record) {
            $outgoing = $l->record_id === $record->id;

            return [
                'link_id' => $l->id,
                'relation' => $l->relation,
                'direction' => $outgoing ? 'outgoing' : 'incoming',
                'record' => $this->recordSummary($outgoing ? $l->target : $l->record),
            ];
        })->values();

        return ['tasks' => $tasks, 'records' => $records];
    }

    private function recordSummary(Record $r): array
    {
        return [
            'id' => $r->id,
            'title' => $r->title,
            'archived' => $r->archived_at !== null,
            'record_type' => $r->recordType ? [
                'id' => $r->recordType->id, 'slug' => $r->recordType->slug, 'name' => $r->recordType->name, 'icon' => $r->recordType->icon,
            ] : null,
        ];
    }
}
