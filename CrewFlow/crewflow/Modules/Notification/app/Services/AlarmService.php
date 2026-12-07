<?php

namespace Modules\Notification\Services;

use Illuminate\Support\Facades\Mail;
use Modules\Authentication\Models\User;
use Modules\Notification\Mail\AlarmMail;
use Modules\Notification\Models\Alarm;
use Modules\Shift\Models\Shift;

class AlarmService
{
    /**
     * Records the alarm. The worker already gets an email for every one of these events from the Shift
     * module (ShiftNotifier: assigned, changed, cancelled, reminders — with the meeting point and the
     * links), so this one does not send a second mail unless notification.alarm_emails is switched on.
     */
    public function notify(User $worker, string $type, string $message, ?Shift $shift = null): Alarm
    {
        $emailing = (bool) config('notification.alarm_emails', false);

        $alarm = Alarm::create([
            'worker_id' => $worker->id,
            'shift_id' => $shift?->id,
            'type' => $type,
            'channel' => $emailing ? 'email' : 'in_app',
            'message' => $message,
        ]);

        if ($emailing) {
            Mail::to($worker->email)->send(new AlarmMail($alarm));
        }

        $alarm->update(['sent_at' => now()]);

        return $alarm;
    }
}
