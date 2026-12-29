<?php

namespace App\Records\Templates;

use App\Fields\FieldType;
use App\Models\RecordType;
use App\Models\SavedView;
use App\Models\User;
use App\Models\Workspace;
use App\Records\RecordQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The built-in tracker templates and installing them into a workspace. */
final class Templates
{
    /** @return array<string, TrackerTemplate> */
    public static function all(): array
    {
        $list = [new JobApplications, new GlobalScholarships, new UniversityApplications];

        return array_combine(array_map(fn ($t) => $t->key(), $list), $list);
    }

    public static function find(?string $key): ?TrackerTemplate
    {
        return $key === null ? null : (self::all()[$key] ?? null);
    }

    /**
     * Install a template. Idempotent: if the workspace already has a tracker from this template
     * (archived or not), that tracker is returned unchanged and $created is false.
     *
     * @return array{0: RecordType, 1: bool} [tracker, created]
     */
    public static function install(TrackerTemplate $template, Workspace $workspace, User $user, string $currency = FieldType::DEFAULT_CURRENCY): array
    {
        $existing = RecordType::where('workspace_id', $workspace->id)->where('template_key', $template->key())->first();
        if ($existing !== null) {
            return [$existing->load('fields'), false];
        }
        if (RecordType::where('workspace_id', $workspace->id)->count() >= RecordType::MAX_PER_WORKSPACE) {
            throw ValidationException::withMessages(['template' => 'A workspace can have at most '.RecordType::MAX_PER_WORKSPACE.' trackers.']);
        }

        $type = DB::transaction(function () use ($template, $workspace, $user, $currency) {
            $type = RecordType::create([
                'workspace_id' => $workspace->id,
                'name' => $template->name(),
                'slug' => RecordType::uniqueSlug($workspace->id, $template->name()),
                'icon' => $template->icon(),
                'title_field_key' => $template->titleField(),
                'title_fields' => $template->titleFields(),
                'dedup_fields' => $template->dedupFields(),
                'template_key' => $template->key(),
                'template_version' => $template->version(),
                'position' => (int) RecordType::where('workspace_id', $workspace->id)->max('position') + 1,
                'created_by' => $user->id,
            ]);
            foreach ($template->fields($currency) as $i => $f) {
                $type->fields()->create([
                    'key' => $f['key'],
                    'label' => $f['label'],
                    'type' => $f['type'],
                    'config' => FieldType::from($f['type'])->normaliseConfig($f['config'] ?? []),
                    'required' => $f['required'] ?? false,
                    'position' => $i,
                ]);
            }
            $type->load('fields');

            // Views go through the same validator as the API, so a template cannot ship a broken view.
            $query = new RecordQuery($type, CarbonImmutable::now('UTC')->startOfDay());
            foreach ($template->views() as $i => $v) {
                $spec = $query->validate(['filters' => $v['filters'], 'sort' => $v['sort']]);
                SavedView::create([
                    'record_type_id' => $type->id,
                    'user_id' => $user->id,
                    'name' => $v['name'],
                    'filters' => $spec['filters'],
                    'sort' => $spec['sort'],
                    'is_shared' => true,
                    'template_key' => $template->key(),
                    'position' => $i,
                ]);
            }

            return $type;
        });

        return [$type->refresh()->load('fields'), true];
    }
}
