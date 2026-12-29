<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/** A tracker in a workspace (e.g. Job Applications): its fields, records and saved views. */
class RecordType extends Model
{
    use HasUuid;

    public const MAX_PER_WORKSPACE = 30;

    protected $fillable = [
        'workspace_id', 'name', 'slug', 'icon', 'title_field_key', 'dedup_fields',
        'template_key', 'template_version', 'position', 'created_by', 'archived_at',
    ];

    protected $casts = [
        'dedup_fields' => 'array',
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

    /** @return Collection<string, RecordField> live fields keyed by key */
    public function liveFields()
    {
        return $this->fields->whereNull('archived_at')->keyBy('key');
    }
}
