<?php

namespace App\Http\Controllers\Api;

use App\Fields\FieldType;
use App\Fields\FieldValueException;
use App\Http\Controllers\Api\Concerns\TrackerAccess;
use App\Http\Controllers\Controller;
use App\Models\Record;
use App\Models\RecordField;
use App\Models\RecordType;
use App\Models\User;
use App\Models\Workspace;
use App\Records\Dedup;
use App\Records\RecordWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The columns of a tracker. Owners and admins only. Keys never change; labels, options and order do. */
class RecordFieldController extends Controller
{
    use TrackerAccess;

    private const MAX_CONVERSION_FAILURES_SHOWN = 20;

    public function __construct(private RecordWriter $writer) {}

    public function store(Request $request, Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $this->trackerManager($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $data = $request->validate([
            'label' => 'required|string|max:80',
            'key' => ['nullable', 'string', 'regex:/^[a-z][a-z0-9_]{0,59}$/'],
            'type' => ['required', Rule::in(FieldType::values())],
            'config' => 'nullable|array',
            'required' => 'boolean',
        ]);

        if ($type->liveFields()->count() >= RecordField::MAX_PER_TYPE) {
            throw ValidationException::withMessages(['label' => 'A tracker can have at most '.RecordField::MAX_PER_TYPE.' fields.']);
        }
        $used = $type->fields->pluck('key')->flip()->map(fn () => true)->all();
        if (isset($data['key']) && isset($used[$data['key']])) {
            throw ValidationException::withMessages(['key' => 'This key is already used in this tracker (keys are never reused).']);
        }

        $field = $type->fields()->create([
            'key' => $data['key'] ?? RecordTypeController::uniqueKey(RecordTypeController::keyFromLabel($data['label']), $used),
            'label' => trim($data['label']),
            'type' => $data['type'],
            'config' => $this->config(FieldType::from($data['type']), $data['config'] ?? []),
            'required' => $data['required'] ?? false,
            'position' => (int) $type->fields->max('position') + 1,
        ]);

        return response()->json($field->refresh(), 201);
    }

    public function update(Request $request, Workspace $workspace, RecordType $recordType, RecordField $recordField): JsonResponse
    {
        $this->trackerManager($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $field = $this->fieldIn($type, $recordField);
        $data = $request->validate([
            'label' => 'sometimes|string|max:80',
            'config' => 'sometimes|array',
            'required' => 'sometimes|boolean',
        ]);

        if (array_key_exists('config', $data)) {
            $config = $this->config($field->fieldType(), $data['config']);
            $this->assertRemovedOptionsUnused($field, $config);
            $data['config'] = $config;
        }
        if (isset($data['label'])) {
            $data['label'] = trim($data['label']);
        }
        $field->update($data);

        return response()->json($field);
    }

    /**
     * Change a field's type. Every stored value is converted and re-validated first; if any
     * does not fit, nothing changes and the failures are listed. ?dry_run=1 only reports.
     */
    public function convert(Request $request, Workspace $workspace, RecordType $recordType, RecordField $recordField): JsonResponse
    {
        $user = $this->trackerManager($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $field = $this->fieldIn($type, $recordField);
        $data = $request->validate([
            'type' => ['required', Rule::in(FieldType::values())],
            'config' => 'nullable|array',
        ]);
        $from = $field->fieldType();
        $to = FieldType::from($data['type']);

        if (! $from->canConvertTo($to)) {
            throw ValidationException::withMessages(['type' => "A {$from->value} field cannot be changed to {$to->value}."]);
        }
        if ($field->key === $type->title_field_key) {
            throw ValidationException::withMessages(['type' => 'The title field must stay a text field.']);
        }
        if (in_array($field->key, $type->dedup_fields ?? [], true) && ! $to->dedupable()) {
            throw ValidationException::withMessages(['type' => 'Remove this field from duplicate matching first.']);
        }
        $toConfig = $this->config($to, $data['config'] ?? $field->config ?? []);

        $converted = [];
        $failures = [];
        $failureCount = 0;
        Record::where('record_type_id', $type->id)->select(['id', 'title', 'values'])->chunkById(500, function ($records) use ($field, $from, $to, $toConfig, &$converted, &$failures, &$failureCount) {
            foreach ($records as $record) {
                $old = ($record->values ?? [])[$field->key] ?? null;
                if ($old === null) {
                    continue;
                }
                try {
                    $new = $to->normalise($from->convertTo($to, $old, $field->config ?? [], $toConfig), $toConfig);
                    if ($new !== $old) {
                        $converted[$record->id] = [$old, $new];
                    }
                } catch (FieldValueException $e) {
                    $failureCount++;
                    if (count($failures) < self::MAX_CONVERSION_FAILURES_SHOWN) {
                        $failures[] = ['record_id' => $record->id, 'title' => $record->title, 'value' => $from->display($old, $field->config ?? []), 'reason' => $e->getMessage()];
                    }
                }
            }
        });

        $report = ['from' => $from->value, 'to' => $to->value, 'records_to_change' => count($converted), 'failure_count' => $failureCount, 'failures' => $failures];
        if ($request->boolean('dry_run')) {
            return response()->json($report + ['applied' => false]);
        }
        if ($failureCount > 0) {
            return response()->json($report + ['applied' => false, 'message' => 'Some values cannot be converted. Nothing was changed.'], 422);
        }

        try {
            $this->applyConversion($type, $field, $from, $to, $toConfig, array_keys($converted), $user);
        } catch (FieldValueException) {
            // A value was edited between the check and the change: nothing was applied.
            return response()->json(['message' => 'A record changed while converting. Nothing was changed; try again.'], 409);
        }

        return response()->json($report + ['applied' => true, 'field' => $field->refresh()]);
    }

    private function applyConversion(RecordType $type, RecordField $field, FieldType $from, FieldType $to, array $toConfig, array $ids, User $user): void
    {
        DB::transaction(function () use ($type, $field, $from, $to, $toConfig, $ids, $user) {
            $fromConfig = $field->config ?? [];
            $field->update(['type' => $to->value, 'config' => $toConfig]);
            $type->load('fields');
            foreach ($ids as $id) {
                // Re-read under a lock: a value edited since the check is converted as it is now.
                $record = Record::lockForUpdate()->findOrFail($id);
                $values = $record->values ?? [];
                $old = $values[$field->key] ?? null;
                if ($old === null) {
                    continue;
                }
                $new = $to->normalise($from->convertTo($to, $old, $fromConfig, $toConfig), $toConfig);
                $values[$field->key] = $new;
                $record->forceFill([
                    'values' => (object) $values,
                    'dedup_key' => Dedup::key($type, $values),
                    'version' => $record->version + 1,
                    'updated_by' => $user->id,
                ])->save();
                $this->writer->log($record, $user, 'converted', 'convert', [$field->key => ['from' => $old, 'to' => $new]]);
            }
        });
    }

    public function reorder(Request $request, Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $this->trackerManager($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $data = $request->validate(['ids' => 'required|array', 'ids.*' => 'string|distinct']);

        $existing = $type->fields->pluck('id')->sort()->values()->all();
        $given = collect($data['ids'])->sort()->values()->all();
        if ($existing !== $given) {
            throw ValidationException::withMessages(['ids' => 'Send every field of this tracker exactly once.']);
        }
        DB::transaction(function () use ($data) {
            foreach ($data['ids'] as $position => $id) {
                RecordField::whereKey($id)->update(['position' => $position]);
            }
        });

        return response()->json($type->load('fields')->fields);
    }

    public function archive(Workspace $workspace, RecordType $recordType, RecordField $recordField): JsonResponse
    {
        $this->trackerManager($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $field = $this->fieldIn($type, $recordField);

        if ($field->key === $type->title_field_key) {
            throw ValidationException::withMessages(['field' => 'The title field cannot be archived. Choose another title field first.']);
        }
        if (in_array($field->key, $type->dedup_fields ?? [], true)) {
            throw ValidationException::withMessages(['field' => 'Remove this field from duplicate matching first.']);
        }
        // Values stay on every record; restoring the field shows them again.
        $field->update(['archived_at' => $field->archived_at ?? now()]);

        return response()->json($field);
    }

    public function restore(Workspace $workspace, RecordType $recordType, RecordField $recordField): JsonResponse
    {
        $this->trackerManager($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $field = $this->fieldIn($type, $recordField);
        if ($field->archived_at !== null && $type->liveFields()->count() >= RecordField::MAX_PER_TYPE) {
            throw ValidationException::withMessages(['field' => 'A tracker can have at most '.RecordField::MAX_PER_TYPE.' fields.']);
        }
        $field->update(['archived_at' => null]);

        return response()->json($field);
    }

    /* ── helpers ───────────────────────────────────────────────────────── */

    private function fieldIn(RecordType $type, RecordField $field): RecordField
    {
        abort_if($field->record_type_id !== $type->id, 404);

        return $field;
    }

    private function config(FieldType $type, array $config): array
    {
        try {
            return $type->normaliseConfig($config);
        } catch (FieldValueException $e) {
            throw ValidationException::withMessages(['config' => $e->getMessage()]);
        }
    }

    /** An option still used by a record cannot be removed: archive it instead, so old rows keep their value. */
    private function assertRemovedOptionsUnused(RecordField $field, array $newConfig): void
    {
        $removed = array_diff(array_column($field->config['options'] ?? [], 'id'), array_column($newConfig['options'] ?? [], 'id'));
        foreach ($removed as $id) {
            $value = $field->type === FieldType::MultiSelect->value ? [$id] : $id;
            $used = Record::where('record_type_id', $field->record_type_id)
                ->whereRaw('"values" @> CAST(? AS jsonb)', [json_encode([$field->key => $value])])
                ->exists();
            if ($used) {
                $label = collect($field->config['options'])->firstWhere('id', $id)['label'] ?? $id;
                throw ValidationException::withMessages(['config' => "\"{$label}\" is used by existing records. Archive the option instead of removing it."]);
            }
        }
    }
}
