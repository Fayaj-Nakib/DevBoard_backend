<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A named table setup: columns, filters, sort and search. Private to its creator unless shared. */
class SavedView extends Model
{
    use HasUuid;

    public const MAX_PER_USER_AND_TYPE = 50;

    protected $fillable = [
        'record_type_id', 'user_id', 'name', 'layout', 'columns', 'filters', 'sort',
        'search', 'is_shared', 'template_key', 'position',
    ];

    protected $casts = [
        'columns' => 'array',
        'filters' => 'array',
        'sort' => 'array',
        'is_shared' => 'boolean',
        'position' => 'integer',
    ];

    public function recordType(): BelongsTo
    {
        return $this->belongsTo(RecordType::class);
    }
}
