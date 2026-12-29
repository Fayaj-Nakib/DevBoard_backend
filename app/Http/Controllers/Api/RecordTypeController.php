<?php

namespace App\Http\Controllers\Api;

use App\Fields\FieldType;
use App\Fields\FieldValueException;
use App\Http\Controllers\Api\Concerns\TrackerAccess;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordField;
use App\Models\RecordType;
use App\Models\Workspace;
use App\Records\Dedup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Trackers (record types) in a workspace. */
class RecordTypeController extends Controller
{
    use TrackerAccess;

    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        $this->trackerMember($workspace);

        $types = RecordType::where('workspace_id', $workspace->id)
            ->when(! $request->boolean('archived'), fn ($q) => $q->whereNull('archived_at'))
            ->with('fields')
            ->withCount(['records as record_count' => fn ($q) => $q->whereNull('archived_at')])
            ->orderBy('position')->orderBy('name')
            ->get();

        return response()->json($types);
    }

    public function show(Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $this->trackerMember($workspace);

        return response()->json($this->typeIn($workspace, $recordType)->loadCount(['records as record_count' => fn ($q) => $q->whereNull('archived_at')]));
    }

    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        $user = $this->trackerManager($workspace);
        $data = $request->validate([
            'name' => 'required|string|max:80',
            'icon' => 'nullable|string|max:40|regex:/^[a-z0-9-]+$/',
            'title_field_key' => 'nullable|string|max:60',
            'dedup_fields' => 'nullable|array|max:'.Dedup::MAX_FIELDS,
            'dedup_fields.*' => 'string|distinct',
            'fields' => 'nullable|array|max:'.RecordField::MAX_PER_TYPE,
            'fields.*' => 'array',
        ]);

        if (RecordType::where('workspace_id', $workspace->id)->count() >= RecordType::MAX_PER_WORKSPACE) {
            throw ValidationException::withMessages(['name' => 'A workspace can have at most '.RecordType::MAX_PER_WORKSPACE.' trackers.']);
        }

        $fields = $this->prepareFields($data['fields'] ?? [['key' => 'name', 'label' => 'Name', 'type' => 'text']]);
        $titleKey = $data['title_field_key'] ?? collect($fields)->firstWhere('type', 'text')['key'] ?? null;
        $titleField = collect($fields)->firstWhere('key', $titleKey);
        if ($titleField === null || $titleField['type'] !== 'text') {
            throw ValidationException::withMessages(['title_field_key' => 'Choose a text field as the row title.']);
        }
        $dedup = $this->validDedup($data['dedup_fields'] ?? [], collect($fields)->keyBy('key')->map(fn ($f) => $f['type']));

        $type = DB::transaction(function () use ($workspace, $user, $data, $fields, $titleKey, $dedup) {
            $type = RecordType::create([
                'workspace_id' => $workspace->id,
                'name' => trim($data['name']),
                'slug' => RecordType::uniqueSlug($workspace->id, $data['name']),
                'icon' => $data['icon'] ?? null,
                'title_field_key' => $titleKey,
                'dedup_fields' => $dedup,
                'position' => (int) RecordType::where('workspace_id', $workspace->id)->max('position') + 1,
                'created_by' => $user->id,
            ]);
            foreach ($fields as $i => $f) {
                $type->fields()->create($f + ['position' => $i]);
            }

            return $type;
        });

        return response()->json($type->refresh()->load('fields'), 201);
    }

    public function update(Request $request, Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $this->trackerManager($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $data = $request->validate([
            'name' => 'sometimes|string|max:80',
            'icon' => 'sometimes|nullable|string|max:40|regex:/^[a-z0-9-]+$/',
            'title_field_key' => 'sometimes|string|max:60',
            'dedup_fields' => 'sometimes|array|max:'.Dedup::MAX_FIELDS,
            'dedup_fields.*' => 'string|distinct',
            'position' => 'sometimes|integer|min:0|max:10000',
            'title_fields' => 'sometimes|array|max:3',
            'title_fields.*' => 'string|distinct',
            'default_project_id' => 'sometimes|nullable|uuid',
        ]);
        $live = $type->liveFields();

        if (array_key_exists('title_fields', $data)) {
            foreach ($data['title_fields'] as $key) {
                if (($live[$key] ?? null)?->type !== 'text') {
                    throw ValidationException::withMessages(['title_fields' => 'The row title can only be built from text fields.']);
                }
            }
            $data['title_fields'] = array_values($data['title_fields']);
        }
        if (! empty($data['default_project_id'])
            && ! Project::whereKey($data['default_project_id'])->where('workspace_id', $workspace->id)->exists()) {
            throw ValidationException::withMessages(['default_project_id' => 'Choose a project in this workspace.']);
        }

        if (isset($data['title_field_key']) && ($live[$data['title_field_key']] ?? null)?->type !== 'text') {
            throw ValidationException::withMessages(['title_field_key' => 'Choose a text field as the row title.']);
        }
        if (array_key_exists('dedup_fields', $data)) {
            $data['dedup_fields'] = $this->validDedup($data['dedup_fields'], $live->map(fn ($f) => $f->type));
        }

        DB::transaction(function () use ($type, $data) {
            $titleChanged = (isset($data['title_field_key']) && $data['title_field_key'] !== $type->title_field_key)
                || (array_key_exists('title_fields', $data) && $data['title_fields'] !== ($type->title_fields ?? []));
            $dedupChanged = array_key_exists('dedup_fields', $data) && $data['dedup_fields'] !== $type->dedup_fields;
            $type->update($data);
            if ($titleChanged || $dedupChanged) {
                $this->recomputeDerived($type->refresh()->load('fields'));
            }
        });

        return response()->json($type->refresh()->load('fields'));
    }

    public function archive(Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $this->trackerManager($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $type->update(['archived_at' => $type->archived_at ?? now()]);

        return response()->json($type);
    }

    public function restore(Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $this->trackerManager($workspace);
        $type = $this->typeIn($workspace, $recordType);
        $type->update(['archived_at' => null]);

        return response()->json($type);
    }

    /** Permanent deletion: owner only, only once archived, and the name must be typed to confirm. */
    public function destroy(Request $request, Workspace $workspace, RecordType $recordType): JsonResponse
    {
        $this->wsGate($workspace, ['owner']);
        $type = $this->typeIn($workspace, $recordType);
        $request->validate(['confirm_name' => 'required|string']);

        if ($type->archived_at === null) {
            throw ValidationException::withMessages(['confirm_name' => 'Archive the tracker before deleting it.']);
        }
        if ($request->input('confirm_name') !== $type->name) {
            throw ValidationException::withMessages(['confirm_name' => 'Type the tracker name exactly to confirm.']);
        }
        $type->delete();

        return response()->json(null, 204);
    }

    /* ── helpers ───────────────────────────────────────────────────────── */

    /** @return list<array{key: string, label: string, type: string, config: array, required: bool}> */
    private function prepareFields(array $fields): array
    {
        $out = [];
        $errors = [];
        $used = [];
        foreach (array_values($fields) as $i => $f) {
            $label = is_string($f['label'] ?? null) ? trim($f['label']) : '';
            $type = FieldType::tryFrom((string) ($f['type'] ?? ''));
            if ($label === '' || mb_strlen($label) > 80) {
                $errors["fields.{$i}.label"] = 'Each field needs a label of at most 80 characters.';

                continue;
            }
            if ($type === null) {
                $errors["fields.{$i}.type"] = 'Choose a supported field type.';

                continue;
            }
            $key = $f['key'] ?? null;
            if ($key !== null && (! is_string($key) || ! preg_match('/^[a-z][a-z0-9_]{0,59}$/', $key))) {
                $errors["fields.{$i}.key"] = 'Keys use lower-case letters, digits and underscores, starting with a letter.';

                continue;
            }
            $key = self::uniqueKey($key ?? self::keyFromLabel($label), $used);
            $used[$key] = true;
            try {
                $config = $type->normaliseConfig(is_array($f['config'] ?? null) ? $f['config'] : []);
            } catch (FieldValueException $e) {
                $errors["fields.{$i}.config"] = $e->getMessage();

                continue;
            }
            $out[] = ['key' => $key, 'label' => $label, 'type' => $type->value, 'config' => $config, 'required' => (bool) ($f['required'] ?? false)];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    public static function keyFromLabel(string $label): string
    {
        $key = Str::of(Str::ascii($label))->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->limit(50, '')->toString();

        return preg_match('/^[a-z]/', $key) ? $key : 'field_'.$key;
    }

    /** @param  array<string, true>  $used */
    public static function uniqueKey(string $key, array $used): string
    {
        $candidate = $key;
        for ($n = 2; isset($used[$candidate]); $n++) {
            $candidate = mb_substr($key, 0, 55).'_'.$n;
        }

        return $candidate;
    }

    /** @param  Collection<string, string>  $types  key => type */
    private function validDedup(array $keys, $types): array
    {
        foreach ($keys as $key) {
            $type = FieldType::tryFrom((string) ($types[$key] ?? ''));
            if ($type === null || ! $type->dedupable()) {
                throw ValidationException::withMessages(['dedup_fields' => "The field {$key} cannot be used to match duplicates."]);
            }
        }

        return array_values($keys);
    }

    /** Titles and duplicate keys follow the tracker's settings. */
    private function recomputeDerived(RecordType $type): void
    {
        Record::where('record_type_id', $type->id)->select(['id', 'values'])->chunkById(500, function ($records) use ($type) {
            foreach ($records as $record) {
                $values = $record->values ?? [];
                Record::whereKey($record->id)->update([
                    'title' => $type->titleFor($values),
                    'dedup_key' => Dedup::key($type, $values),
                ]);
            }
        });
    }
}
