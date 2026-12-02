<?php

namespace Modules\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Authentication\Models\User;
use Modules\Shift\Models\Assignment;
use Modules\Shift\Models\Shift;

/**
 * The hours a worker handed in for one shift, with the confirmation signed by the client.
 * "submitted" until someone with shifts.dispatch approves it (optionally correcting the
 * hours) — only then a WorkLog is written and the shift counts as worked.
 */
class WorkConfirmation extends Model
{
    protected $table = 'work_confirmations';

    protected $fillable = [
        'assignment_id', 'worker_id', 'shift_id',
        'started_at', 'ended_at', 'break_minutes',
        'submitted_started_at', 'submitted_ended_at', 'submitted_break_minutes',
        'file_path', 'status', 'reviewed_by', 'reviewed_at', 'admin_note',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'submitted_started_at' => 'datetime',
            'submitted_ended_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(Assignment::class);
    }

    public function worker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'worker_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /** Net hours: start to end, minus the break. */
    public static function hoursBetween($start, $end, int $breakMinutes): float
    {
        return round(max(0, $start->diffInMinutes($end) - $breakMinutes) / 60, 2);
    }

    public function hours(): float
    {
        return self::hoursBetween($this->started_at, $this->ended_at, (int) $this->break_minutes);
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }
}
