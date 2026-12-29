<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A tracker row linked to a task, or to another row in the same workspace. */
class RecordLink extends Model
{
    use HasUuid;

    public const UPDATED_AT = null;

    public const RELATIONS = ['related', 'follow_up', 'prep', 'applies_with', 'document'];

    public const MAX_PER_RECORD = 100;

    protected $fillable = ['workspace_id', 'record_id', 'task_id', 'target_record_id', 'relation', 'created_by'];

    public function record(): BelongsTo
    {
        return $this->belongsTo(Record::class);
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(Record::class, 'target_record_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
