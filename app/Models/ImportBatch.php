<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One applied import into a tracker. The file is not kept; only its hash and the mapping. */
class ImportBatch extends Model
{
    use HasUuid;

    /** Undo is offered for this many days. */
    public const UNDO_DAYS = 30;

    protected $fillable = [
        'workspace_id', 'record_type_id', 'format', 'file_name', 'file_hash', 'mapping', 'summary',
        'created_count', 'updated_count', 'restored_count', 'created_by', 'undone_at',
    ];

    protected function casts(): array
    {
        return [
            'mapping' => 'array',
            'summary' => 'array',
            'undone_at' => 'datetime',
        ];
    }

    public function recordType(): BelongsTo
    {
        return $this->belongsTo(RecordType::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function canUndo(): bool
    {
        return $this->undone_at === null && $this->created_count > 0 && $this->created_at->gt(now()->subDays(self::UNDO_DAYS));
    }
}
