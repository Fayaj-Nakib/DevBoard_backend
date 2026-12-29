<?php

namespace App\Models;

use App\Support\AttachmentFiles;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Attachment extends Model
{
    use HasUuid;

    protected $fillable = [
        'attachable_type', 'attachable_id',
        'uploaded_by', 'original_name', 'stored_path', 'mime_type', 'size',
    ];

    protected $appends = ['url'];

    public function attachable()
    {
        return $this->morphTo();
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function getUrlAttribute(): string
    {
        // Files live on the public disk; Storage::url() would use the default (private)
        // disk and return a relative /storage/... path, which the browser resolves against
        // the frontend's domain instead of the API's.
        return Storage::disk(AttachmentFiles::DISK)->url($this->stored_path);
    }
}
