<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A client bill now remembers the WorkLog it came from, so correcting approved hours can update it.
 * Bills created before this are matched once here (same shift, same amount, not taken yet).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('work_log_id')->nullable()->after('shift_id')->constrained('work_logs')->nullOnDelete();
        });

        $logs = DB::table('work_logs')
            ->join('shifts', 'shifts.id', '=', 'work_logs.shift_id')
            ->whereNotNull('shifts.client_billing_rate')
            ->select('work_logs.id', 'work_logs.shift_id', 'work_logs.hours_worked', 'shifts.client_billing_rate')
            ->orderBy('work_logs.id')
            ->get();

        foreach ($logs as $log) {
            $amount = round((float) $log->client_billing_rate * (float) $log->hours_worked, 2);

            $transaction = DB::table('transactions')
                ->where('shift_id', $log->shift_id)
                ->whereNull('work_log_id')
                ->where('amount', $amount)
                ->orderBy('id')
                ->first();

            if ($transaction) {
                DB::table('transactions')->where('id', $transaction->id)->update(['work_log_id' => $log->id]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('work_log_id');
        });
    }
};
