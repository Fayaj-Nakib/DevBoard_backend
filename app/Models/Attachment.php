<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;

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
        // A signed, expiring link to AttachmentController::file. Only the path is signed
        // (the API runs behind a proxy, so the scheme it sees may differ); the absolute
        // URL is on the API host because the frontend links to it from its own domain.
        $path = URL::temporarySignedRoute(
            'attachments.file',
            now()->addMinutes((int) config('devboard.attachments.link_minutes')),
            ['attachment' => $this->id],
            absolute: false,
        );

        return rtrim((string) config('app.url'), '/').$path;
    }
}
