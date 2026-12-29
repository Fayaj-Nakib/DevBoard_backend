<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\TrackerAccess;
use App\Http\Controllers\Controller;
use App\Models\RecordType;
use App\Models\SavedView;
use App\Models\User;
use App\Models\Workspace;
use App\Records\RecordQuery;
use App\Support\LocalDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saved table setups. A private view belongs to its creator. A shared view is visible to every
 * tracker member and can be changed by its creator or by a workspace owner or admin.
 */
class SavedViewController extends Controller
{
    use TrackerAccess;

    private const SYSTEM_COLUMNS = ['_title', '_created_at', '_updated_at'];

    public function index(Request $request, Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $defaultId = DB::table('saved_view_defaults')->where('user_id', $user->id)->where('record_type_id', $type->id)->value('saved_view_id');
        $canManage = in_array($workspace->userRole($user), self::TRACKER_MANAGERS, true);

        $views = SavedView::where('record_type_id', $type->id)
            ->where(fn ($q) => $q->where('is_shared', true)->orWhere('user_id', $user->id))
            ->orderByDesc('is_shared')->orderBy('position')->orderBy('name')
            ->get()
            ->map(fn (SavedView $v) => $v->toArray() + [
                'is_default' => $v->id === $defaultId,
                'can_edit' => $v->user_id === $user->id || ($v->is_shared && $canManage),
            ]);

        return response()->json($views);
    }

    public function store(Request $request, Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $data = $this->validated($request, $type, $request, creating: true);

        if (SavedView::where('record_type_id', $type->id)->where('user_id', $user->id)->count() >= SavedView::MAX_PER_USER_AND_TYPE) {
            throw ValidationException::withMessages(['name' => 'You can save at most '.SavedView::MAX_PER_USER_AND_TYPE.' views per tracker.']);
        }

        $view = SavedView::create($data + [
            'record_type_id' => $type->id,
            'user_id' => $user->id,
            'position' => (int) SavedView::where('record_type_id', $type->id)->max('position') + 1,
        ]);

        return response()->json($view->refresh(), 201);
    }

    public function update(Request $request, Workspace $workspace, RecordType $recordType, SavedView $savedView): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $view = $this->editable($workspace, $type, $savedView, $user);

        $view->update($this->validated($request, $type, $request, creating: false));

        return response()->json($view->refresh());
    }

    public function destroy(Workspace $workspace, RecordType $recordType, SavedView $savedView): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $this->editable($workspace, $type, $savedView, $user)->delete();

        return response()->json(null, 204);
    }

    /** PUT …/views/{view}/default: open this view first. Each user has one default per tracker. */
    public function makeDefault(Workspace $workspace, RecordType $recordType, SavedView $savedView): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $view = $this->viewIn($type, $savedView, $user);

        DB::table('saved_view_defaults')->upsert(
            [['user_id' => $user->id, 'record_type_id' => $type->id, 'saved_view_id' => $view->id]],
            ['user_id', 'record_type_id'],
            ['saved_view_id'],
        );

        return response()->json(['default_view_id' => $view->id]);
    }

    public function clearDefault(Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);
        DB::table('saved_view_defaults')->where('user_id', $user->id)->where('record_type_id', $type->id)->delete();

        return response()->json(null, 204);
    }

    /* ── helpers ───────────────────────────────────────────────────────── */

    private function editable(Workspace $workspace, RecordType $type, SavedView $view, User $user): SavedView
    {
        $view = $this->viewIn($type, $view, $user);
        $isManager = in_array($workspace->userRole($user), self::TRACKER_MANAGERS, true);
        abort_unless($view->user_id === $user->id || ($view->is_shared && $isManager), 403);

        return $view;
    }

    private function validated(Request $request, RecordType $type, Request $input, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'name' => "{$req}|string|max:80",
            'layout' => 'sometimes|in:table',
            'columns' => 'sometimes|array|max:80',
            'columns.*.key' => 'required|string',
            'columns.*.width' => 'nullable|integer|min:60|max:800',
            'columns.*.hidden' => 'nullable|boolean',
            'filters' => 'sometimes|nullable|array',
            'sort' => 'sometimes|nullable|array',
            'search' => 'sometimes|nullable|string|max:200',
            'is_shared' => 'sometimes|boolean',
        ]);

        if (isset($data['columns'])) {
            $known = [...$type->liveFields()->keys()->all(), ...self::SYSTEM_COLUMNS];
            $keys = array_column($data['columns'], 'key');
            if (array_diff($keys, $known) !== [] || count($keys) !== count(array_unique($keys))) {
                throw ValidationException::withMessages(['columns' => 'Columns must be fields of this tracker, each once.']);
            }
            $data['columns'] = array_map(fn ($c) => array_filter([
                'key' => $c['key'], 'width' => $c['width'] ?? null, 'hidden' => (bool) ($c['hidden'] ?? false),
            ], fn ($v) => $v !== null), $data['columns']);
        }

        // Filters, sort and search are checked by the same validator the records endpoint uses.
        if (array_key_exists('filters', $data) || array_key_exists('sort', $data) || array_key_exists('search', $data)) {
            $spec = (new RecordQuery($type, LocalDate::today($input)))->validate([
                'q' => $data['search'] ?? null,
                'filters' => $data['filters'] ?? null,
                'sort' => $data['sort'] ?? [],
            ]);
            if (array_key_exists('filters', $data)) {
                $data['filters'] = $spec['filters'];
            }
            if (array_key_exists('sort', $data)) {
                $data['sort'] = $spec['sort'];
            }
        }
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }

        return $data;
    }
}
