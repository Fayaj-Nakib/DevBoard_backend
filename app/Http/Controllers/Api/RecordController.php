<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\TrackerAccess;
use App\Http\Controllers\Controller;
use App\Models\Record;
use App\Models\RecordType;
use App\Models\Workspace;
use App\Records\RecordQuery;
use App\Records\RecordWriter;
use App\Support\LocalDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Rows of a tracker. Owners, admins and members read and edit; guests have no access. */
class RecordController extends Controller
{
    use TrackerAccess;

    public const MAX_BULK = 200;

    public function __construct(private RecordWriter $writer) {}

    /** GET …/records?q=&filters={json}&sort=key:dir,…&archived=&page=&per_page=&fields=a,b */
    public function index(Request $request, Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);

        $query = new RecordQuery($type, LocalDate::today($request));
        $page = $query->paginate($query->specFromInput($request->query()));

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'total' => $page->total(),
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function show(Workspace $workspace, RecordType $recordType, Record $record): JsonResponse
    {
        $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $record = $this->recordIn($type, $record);

        return response()->json($record->toArray() + [
            'changes' => $record->changes()->with('user')->limit(50)->get(),
        ]);
    }

    public function store(Request $request, Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $this->assertTrackerActive($type);
        $data = $request->validate([
            'values' => 'present|array',
            'external_id' => 'nullable|string|max:120',
        ]);

        $record = $this->writer->create($type, $data['values'], $user, $data['external_id'] ?? null);

        return response()->json($record->toArray() + ['possible_duplicates' => $this->duplicatesOf($record)], 201);
    }

    public function update(Request $request, Workspace $workspace, RecordType $recordType, Record $record): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $record = $this->recordIn($type, $record);
        $data = $request->validate([
            'values' => 'sometimes|array',
            'expected_version' => 'nullable|integer|min:1',
            'external_id' => 'sometimes|nullable|string|max:120',
        ]);

        $record = $this->writer->update(
            $record, $type, $data['values'] ?? [], $user,
            $data['expected_version'] ?? null,
            array_key_exists('external_id', $data) ? ['external_id' => $data['external_id']] : [],
        );

        return response()->json($record->toArray() + ['possible_duplicates' => $this->duplicatesOf($record)]);
    }

    public function archive(Workspace $workspace, RecordType $recordType, Record $record): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);

        return response()->json($this->writer->setArchived($this->recordIn($type, $record), true, $user));
    }

    public function restore(Workspace $workspace, RecordType $recordType, Record $record): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);

        return response()->json($this->writer->setArchived($this->recordIn($type, $record), false, $user));
    }

    /** A copy of the row's values (e.g. the same role at another company). The external id is not copied. */
    public function duplicate(Workspace $workspace, RecordType $recordType, Record $record): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $this->assertTrackerActive($type);
        $source = $this->recordIn($type, $record);
        $live = $type->liveFields();

        $copy = $this->writer->create($type, array_intersect_key($source->values ?? [], $live->all()), $user);

        return response()->json($copy->toArray() + ['possible_duplicates' => $this->duplicatesOf($copy)], 201);
    }

    /** {action: archive|restore|set, ids: [...], field?, value?}: all or nothing. */
    public function bulk(Request $request, Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $user = $this->trackerMember($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $data = $request->validate([
            'action' => 'required|in:archive,restore,set',
            'ids' => 'required|array|min:1|max:'.self::MAX_BULK,
            'ids.*' => 'required|uuid|distinct',
            'field' => 'required_if:action,set|string',
            'value' => 'nullable',
        ]);

        $records = Record::where('record_type_id', $type->id)->whereIn('id', $data['ids'])->get();
        if ($records->count() !== count($data['ids'])) {
            throw ValidationException::withMessages(['ids' => 'Some records are not in this tracker.']);
        }

        DB::transaction(function () use ($records, $type, $data, $user) {
            foreach ($records as $record) {
                match ($data['action']) {
                    'archive' => $this->writer->setArchived($record, true, $user, 'bulk'),
                    'restore' => $this->writer->setArchived($record, false, $user, 'bulk'),
                    'set' => $this->writer->update($record, $type, [$data['field'] => $data['value'] ?? null], $user, null, [], 'bulk'),
                };
            }
        });

        return response()->json(['updated' => $records->count()]);
    }

    /* ── helpers ───────────────────────────────────────────────────────── */

    private function assertTrackerActive(RecordType $type): void
    {
        if ($type->archived_at !== null) {
            throw ValidationException::withMessages(['tracker' => 'This tracker is archived. Restore it to add records.']);
        }
    }

    /** Other live rows with the same duplicate key: a warning, never a block. */
    private function duplicatesOf(Record $record): array
    {
        if ($record->dedup_key === null) {
            return [];
        }

        return Record::where('record_type_id', $record->record_type_id)
            ->where('dedup_key', $record->dedup_key)
            ->whereKeyNot($record->id)
            ->whereNull('archived_at')
            ->limit(5)
            ->get(['id', 'title', 'created_at'])
            ->toArray();
    }
}
