<?php

namespace App\Models;

use App\Fields\FieldType;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One column of a tracker. `key` is stable for the life of the tracker; `label` can change. */
class RecordField extends Model
{
    use HasUuid;

    public const MAX_PER_TYPE = 60;

    protected $fillable = ['record_type_id', 'key', 'label', 'type', 'config', 'required', 'position', 'archived_at'];

    protected $casts = [
        'config' => 'array',
        'required' => 'boolean',
        'position' => 'integer',
        'archived_at' => 'datetime',
    ];

    public function recordType(): BelongsTo
    {
        return $this->belongsTo(RecordType::class);
    }

    public function fieldType(): FieldType
    {
        return FieldType::from($this->type);
    }
}
