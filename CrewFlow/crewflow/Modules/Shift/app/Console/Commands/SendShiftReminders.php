<?php

namespace Modules\Shift\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Modules\Shift\Models\Assignment;
use Modules\Shift\Models\ShiftReminder;
use Modules\Shift\Services\ShiftNotifier;

/**
 * Emails every assigned worker a reminder a day and an hour before their
 * shift starts, across every tenant. Registered to run every five minutes
 * (see ShiftServiceProvider::registerSchedule()), so it needs the usual
 * `php artisan schedule:run` cron entry on the server.
 *
 * A reminder is due once `gather time - offset` has passed and the gather time has
 * not come yet; it goes out at most once per assignment (shift_reminders). The gather
 * time is when the worker has to be there: the meeting time of a shift with a meeting
 * point (meeting_at), otherwise the start of the shift.
 * It is skipped when the worker was assigned after that moment — the
 * assignment email they got then already carried the time.
 *
 * Pending (not yet confirmed) assignments are reminded too, with a nudge to
 * confirm. Cancelled assignments and cancelled shifts get nothing.
 */
class SendShiftReminders extends Command
{
    protected $signature = 'shifts:send-reminders';

    protected $description = 'Email workers a reminder 24 hours and 1 hour before their shifts start, across every tenant';

    public function handle(ShiftNotifier $notifier): void
    {
        $offsets = [
            ShiftNotifier::REMINDER_DAY => (int) config('shift.reminder_day_minutes', 1440),
            ShiftNotifier::REMINDER_HOUR => (int) config('shift.reminder_hour_minutes', 60),
        ];

        tenancy()->runForMultiple(null, function ($tenant) use ($notifier, $offsets) {
            $sent = 0;
            $now = now();

            foreach ($offsets as $type => $minutes) {
                // The day reminder is pointless once the hour one is nearly
                // due (a shift moved to start soon, say) — leave that to it.
                $notBefore = $type === ShiftNotifier::REMINDER_DAY ? $offsets[ShiftNotifier::REMINDER_HOUR] : 0;

                $assignments = Assignment::whereIn('status', ['pending_worker_confirmation', 'confirmed'])
                    ->whereDoesntHave('reminders', fn ($q) => $q->where('type', $type))
                    ->whereHas('shift', fn ($q) => $q
                        ->whereNotIn('status', ['cancelled', 'completed'])
                        ->whereRaw('COALESCE(shifts.meeting_at, shifts.starts_at) > ?', [$now->copy()->addMinutes($notBefore)])
                        ->whereRaw('COALESCE(shifts.meeting_at, shifts.starts_at) <= ?', [$now->copy()->addMinutes($minutes)]))
                    ->with(['shift', 'worker'])
                    ->get();

                foreach ($assignments as $assignment) {
                    $dueAt = Carbon::parse($assignment->shift->meeting_at ?? $assignment->shift->starts_at)->subMinutes($minutes);

                    // Assigned inside the window already: the assignment mail
                    // was the notice. Record it so we don't re-evaluate it.
                    if (! $assignment->assigned_at->greaterThan($dueAt)) {
                        $notifier->reminder($assignment, $type);
                        $sent++;
                    }

                    ShiftReminder::create([
                        'assignment_id' => $assignment->id,
                        'type' => $type,
                        'sent_at' => $now,
                    ]);
                }
            }

            if ($sent > 0) {
                $this->info("Tenant {$tenant->getTenantKey()}: sent {$sent} reminder(s).");
            }
        });
    }
}
