<?php

namespace Modules\Transaction\Observers;

use Modules\Payment\Models\WorkLog;
use Modules\Transaction\Models\Transaction;

/**
 * Mirrors the Notification module's pattern exactly: Payment has no idea
 * this module exists. When a WorkLog is created (a shift was completed),
 * if that shift has a Client, auto-create a pending Transaction billing
 * that client — amount based on the Shift's client_billing_rate, not the
 * worker's own pay rate. The Transaction remembers its WorkLog, so when the
 * company later corrects the hours the amount follows — as long as it is
 * still pending (a paid one is never touched).
 */
class WorkLogObserver
{
    public function created(WorkLog $workLog): void
    {
        $shift = $workLog->shift;

        if (! $shift->client_id || ! $shift->client_billing_rate) {
            return;
        }

        $transaction = Transaction::create([
            'client_id' => $shift->client_id,
            'shift_id' => $shift->id,
            'amount' => round((float) $shift->client_billing_rate * (float) $workLog->hours_worked, 2),
            'status' => 'pending',
            'description' => "Billing for shift \"{$shift->title}\" completed on {$workLog->work_date}.",
            'created_by' => $shift->created_by,
        ]);

        $transaction->forceFill(['work_log_id' => $workLog->id])->save();
    }

    public function updated(WorkLog $workLog): void
    {
        if (! $workLog->wasChanged('hours_worked')) {
            return;
        }

        $shift = $workLog->shift;

        if (! $shift || ! $shift->client_billing_rate) {
            return;
        }

        Transaction::where('work_log_id', $workLog->id)
            ->where('status', 'pending')
            ->update(['amount' => round((float) $shift->client_billing_rate * (float) $workLog->hours_worked, 2)]);
    }
}
