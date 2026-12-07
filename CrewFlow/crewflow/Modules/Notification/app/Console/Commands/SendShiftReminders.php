<?php

namespace Modules\Notification\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Modules\Notification\Models\Alarm;
use Modules\Notification\Services\AlarmService;
use Modules\Shift\Models\Assignment;
use Modules\Tenancy\Models\Company;

/**
 * Meant to run frequently (every 5 minutes — see NotificationServiceProvider)
 * via Laravel's scheduler. Since shifts/assignments live inside each
 * company's own database, this walks every tenant and runs the check
 * inside that tenant's context, one at a time.
 *
 * Idempotency: rather than adding "reminder sent" columns to Shift's own
 * Assignment table (which would mean Notification editing Shift's schema —
 * against this project's rule that Shift never even knows Notification
 * exists), we just check whether a matching Alarm row already exists.
 */
class SendShiftReminders extends Command
{
    protected $signature = 'notification:send-shift-reminders';

    protected $description = 'Send 24-hour and 1-hour reminder alarms to workers with confirmed shift assignments, across every company.';

    public function handle(AlarmService $alarms): int
    {
        Company::all()->each(function (Company $company) use ($alarms) {
            $company->run(function () use ($alarms) {
                $this->sendRemindersFor('reminder_24h', now()->addHours(24), '24 hours', $alarms);
                $this->sendRemindersFor('reminder_1h', now()->addHour(), '1 hour', $alarms);
            });
        });

        return self::SUCCESS;
    }

    /**
     * A +/- 5 minute window around the target time — matches the
     * scheduler's own 5-minute frequency, so no shift is missed or
     * double-caught between two runs.
     */
    private function sendRemindersFor(string $type, Carbon $targetTime, string $label, AlarmService $alarms): void
    {
        $windowStart = $targetTime->copy()->subMinutes(5);
        $windowEnd = $targetTime->copy()->addMinutes(5);

        $assignments = Assignment::where('status', 'confirmed')
            ->whereHas('shift', function ($query) use ($windowStart, $windowEnd) {
                // The gather time: the meeting time when the shift has a meeting point, else its start.
                $query->whereRaw('COALESCE(shifts.meeting_at, shifts.starts_at) BETWEEN ? AND ?', [$windowStart, $windowEnd]);
            })
            ->with(['shift', 'worker'])
            ->get();

        foreach ($assignments as $assignment) {
            $alreadySent = Alarm::where('worker_id', $assignment->worker_id)
                ->where('shift_id', $assignment->shift_id)
                ->where('type', $type)
                ->exists();

            if ($alreadySent) {
                continue;
            }

            $shift = $assignment->shift;
            $text = $shift->location_type === 'meeting_point' && $shift->meeting_at
                ? "Reminder: meet for your shift \"{$shift->title}\" in {$label}, at ".Carbon::parse($shift->meeting_at)->format('H:i').($shift->meeting_address ? " — {$shift->meeting_address}" : '').'.'
                : "Reminder: your shift \"{$shift->title}\" starts in {$label}, at {$shift->starts_at}.";

            $alarms->notify($assignment->worker, $type, $text, $shift);
        }
    }
}
