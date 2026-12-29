<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** A tracker in a workspace (e.g. Job Applications): its fields, records and saved views. */
class RecordType extends Model
{
    use HasUuid;

    public const MAX_PER_WORKSPACE = 30;

    protected $fillable = [
        'workspace_id', 'name', 'slug', 'icon', 'title_field_key', 'dedup_fields',
        'template_key', 'template_version', 'position', 'created_by', 'archived_at',
        'title_fields', 'default_project_id', 'import_mapping',
    ];

    /** Joins the parts of a composite row title ("Acme · Data Analyst"). */
    public const TITLE_SEPARATOR = ' · ';

    /** Learnt import mapping: used server-side only. */
    protected $hidden = ['import_mapping'];

    protected $casts = [
        'dedup_fields' => 'array',
        'title_fields' => 'array',
        'import_mapping' => 'array',
        'archived_at' => 'datetime',
        'template_version' => 'integer',
        'position' => 'integer',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function fields(): HasMany
    {
        return $this->hasMany(RecordField::class)->orderBy('position')->orderBy('created_at');
    }

    public function records(): HasMany
    {
        return $this->hasMany(Record::class);
    }

    public function views(): HasMany
    {
        return $this->hasMany(SavedView::class);
    }

    /**
     * The row title: the title field, or the non-empty parts of title_fields joined
     * ("Acme · Data Analyst"). Stored on the record for search, links and lists.
     */
    public function titleFor(array $values): string
    {
        $keys = $this->title_fields ?: [$this->title_field_key];
        $parts = [];
        foreach ($keys as $key) {
            $v = $values[$key] ?? null;
            if (is_string($v) && trim($v) !== '') {
                $parts[] = trim($v);
            }
        }

        return mb_substr(implode(self::TITLE_SEPARATOR, $parts), 0, 255);
    }

    /** A URL slug for a new tracker that is free in the workspace ("jobs", "jobs-2", …). */
    public static function uniqueSlug(string $workspaceId, string $name): string
    {
        $base = Str::slug($name) ?: 'tracker';
        $slug = $base;
        for ($n = 2; self::where('workspace_id', $workspaceId)->where('slug', $slug)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }

    public function defaultProject(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'default_project_id');
    }

    /** @return Collection<string, RecordField> live fields keyed by key */
    public function liveFields()
    {
        return $this->fields->whereNull('archived_at')->keyBy('key');
    }
}
