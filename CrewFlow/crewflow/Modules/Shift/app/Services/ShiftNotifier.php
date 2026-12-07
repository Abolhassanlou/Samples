<?php

namespace Modules\Shift\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\Shift\Mail\ShiftNotificationMail;
use Modules\Shift\Models\Assignment;
use Modules\Shift\Models\CancellationRequest;
use Modules\Shift\Models\Shift;

/**
 * Every email a worker gets about a shift goes through here, so the
 * wording and the safety rules live in one place:
 *
 *  - assigned / confirmed / removed / changed / cancelled / deleted,
 *    cancellation request approved or rejected, and the two reminders
 *    (a day and an hour before the start);
 *  - a failed send (mail server down, bad address) is logged and swallowed —
 *    an email problem must never undo or block the dispatcher's action;
 *  - SHIFT_EMAILS=false switches all of it off (e.g. while testing).
 *
 * The time shown is the shift's own wall-clock time as stored (the app's
 * APP_TIMEZONE), the same one the admin panel and worker portal show.
 */
class ShiftNotifier
{
    public const REMINDER_DAY = 'day';
    public const REMINDER_HOUR = 'hour';

    public function assigned(Assignment $assignment): void
    {
        $this->send($assignment, 'assigned');
    }

    public function confirmed(Assignment $assignment): void
    {
        $this->send($assignment, 'confirmed');
    }

    public function removed(Assignment $assignment): void
    {
        $this->send($assignment, 'removed');
    }

    /** The shift's time or place changed; $note is the plain-language diff. */
    public function changed(Assignment $assignment, ?string $note): void
    {
        $this->send($assignment, 'changed', $note);
    }

    public function cancelled(Assignment $assignment): void
    {
        $this->send($assignment, 'cancelled');
    }

    public function deleted(Assignment $assignment): void
    {
        $this->send($assignment, 'deleted');
    }

    public function cancellationDecided(CancellationRequest $request, bool $approved): void
    {
        $assignment = $request->assignment;

        if ($assignment) {
            $this->send($assignment, $approved ? 'cancellation_approved' : 'cancellation_rejected');
        }
    }

    public function reminder(Assignment $assignment, string $type): void
    {
        $this->send($assignment, $type === self::REMINDER_HOUR ? 'reminder_hour' : 'reminder_day');
    }

    /** Active assignments of a shift — who has something to be told about it. */
    public function activeAssignments(Shift $shift)
    {
        return $shift->assignments()
            ->whereIn('status', ['pending_worker_confirmation', 'confirmed'])
            ->with('worker')
            ->get();
    }

    private function send(Assignment $assignment, string $kind, ?string $note = null): void
    {
        if (! config('shift.emails_enabled', true)) {
            return;
        }

        try {
            $worker = $assignment->worker;
            $shift = $assignment->shift;

            if (! $worker || ! $worker->email || ! $shift) {
                return;
            }

            Mail::to($worker->email)->send(new ShiftNotificationMail(
                $shift,
                $worker->name ?: 'there',
                (string) (tenant('name') ?? 'your company'),
                $this->copy($kind, $assignment, $note),
                $this->when($shift),
                $this->portalUrl($kind),
            ));
        } catch (\Throwable $e) {
            Log::warning("Shift email '{$kind}' for assignment {$assignment->id} could not be sent: ".$e->getMessage());
        }
    }

    /**
     * @return array{subject: string, headline: string, lines: array<int, string>, action: ?string}
     */
    private function copy(string $kind, Assignment $assignment, ?string $note): array
    {
        $shift = $assignment->shift;
        $title = $shift->title;
        $unconfirmed = $assignment->status === 'pending_worker_confirmation';
        // With a meeting point the reminder is about being there, not about the shift's start.
        $meets = $shift->location_type === 'meeting_point' && $shift->meeting_at !== null;
        $thing = $meets ? 'you meet' : 'your shift starts';

        return match ($kind) {
            'assigned' => [
                'subject' => "New shift for you: {$title}",
                'headline' => "You've been assigned to a shift. Please confirm that you can take it.",
                'lines' => [],
                'action' => 'Confirm or review it here',
            ],
            'confirmed' => [
                'subject' => "Confirmed: {$title}",
                'headline' => "Thanks — you're confirmed for this shift.",
                'lines' => ["You'll get a reminder a day and an hour before it starts."],
                'action' => 'See your shifts',
            ],
            'removed' => [
                'subject' => "You were removed from a shift: {$title}",
                'headline' => "You've been taken off this shift. You don't need to do anything.",
                'lines' => [],
                'action' => null,
            ],
            'changed' => [
                'subject' => "Shift changed: {$title}",
                'headline' => 'The details of a shift you are assigned to have changed.',
                'lines' => array_values(array_filter([
                    $note,
                    $unconfirmed ? 'Please check the new details and confirm again.' : null,
                ])),
                'action' => 'Review and confirm',
            ],
            'cancelled' => [
                'subject' => "Shift cancelled: {$title}",
                'headline' => 'This shift has been cancelled and will not take place.',
                'lines' => [],
                'action' => null,
            ],
            'deleted' => [
                'subject' => "Shift removed: {$title}",
                'headline' => 'This shift has been deleted and will not take place.',
                'lines' => [],
                'action' => null,
            ],
            'cancellation_approved' => [
                'subject' => "Cancellation approved: {$title}",
                'headline' => 'Your request to cancel was approved. You are no longer on this shift.',
                'lines' => [],
                'action' => null,
            ],
            'cancellation_rejected' => [
                'subject' => "Cancellation not approved: {$title}",
                'headline' => 'Your request to cancel was not approved. You are still expected at this shift.',
                'lines' => ['If you really cannot make it, please contact your dispatcher.'],
                'action' => 'See the shift',
            ],
            'reminder_day' => [
                'subject' => "Tomorrow: {$title}",
                'headline' => "Reminder: {$thing} in about a day.",
                'lines' => $unconfirmed ? ["You haven't confirmed this shift yet — please do."] : [],
                'action' => $unconfirmed ? 'Confirm it here' : 'See your shifts',
            ],
            'reminder_hour' => [
                'subject' => "Starting soon: {$title}",
                'headline' => "Reminder: {$thing} in about an hour.",
                'lines' => $unconfirmed ? ["You haven't confirmed this shift yet — please do."] : [],
                'action' => $unconfirmed ? 'Confirm it here' : 'See your shifts',
            ],
        };
    }

    private function when(Shift $shift): string
    {
        $start = $shift->starts_at;
        $end = $shift->ends_at;

        if ($start->isSameDay($end)) {
            return $start->format('D, j M Y').', '.$start->format('H:i').' – '.$end->format('H:i');
        }

        return $start->format('D, j M Y H:i').' – '.$end->format('D, j M Y H:i');
    }

    private function portalUrl(string $kind): string
    {
        return rtrim((string) config('shift.worker_portal_url'), '/').'/jobs';
    }
}
