<?php

namespace Modules\Shift\Models;

use Illuminate\Database\Eloquent\Model;

/** A reminder email already sent for an assignment — see SendShiftReminders. */
class ShiftReminder extends Model
{
    protected $table = 'shift_reminders';

    public $timestamps = false;

    protected $fillable = ['assignment_id', 'type', 'sent_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }
}
