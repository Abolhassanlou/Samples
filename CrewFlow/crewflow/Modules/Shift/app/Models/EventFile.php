<?php

namespace Modules\Shift\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/** A file (instructions, a photo, a plan) attached to an event. The bytes live on the private "local" disk. */
class EventFile extends Model
{
    protected $table = 'event_files';

    protected $fillable = ['event_id', 'name', 'path', 'mime', 'size', 'uploaded_by'];

    protected static function booted(): void
    {
        // The row and the file go together.
        static::deleted(fn (EventFile $file) => Storage::disk('local')->delete($file->path));
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
