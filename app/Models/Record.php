<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One row of a tracker. `values` holds normalised values keyed by field key. */
class Record extends Model
{
    use HasUuid;

    public const MAX_VALUES_BYTES = 65536;

    protected $fillable = [
        'workspace_id', 'record_type_id', 'title', 'values', 'external_id', 'dedup_key',
        'import_batch_id', 'version', 'created_by', 'updated_by', 'archived_at',
    ];

    protected $casts = [
        'values' => 'array',
        'version' => 'integer',
        'archived_at' => 'datetime',
    ];

    // Dedup hashes and batch ids are internal.
    protected $hidden = ['dedup_key'];

    /** `values` is always a JSON object, also when empty. */
    public function toArray(): array
    {
        $array = parent::toArray();
        $array['values'] = (object) ($array['values'] ?? []);

        return $array;
    }

    public function recordType(): BelongsTo
    {
        return $this->belongsTo(RecordType::class);
    }

    public function changes(): HasMany
    {
        return $this->hasMany(RecordChange::class)->orderByDesc('created_at');
    }
}
