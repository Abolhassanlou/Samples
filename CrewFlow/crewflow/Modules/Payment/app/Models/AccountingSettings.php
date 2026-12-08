<?php

namespace Modules\Payment\Models;

use Illuminate\Database\Eloquent\Model;

/** The company's accounting settings (one row per company): currency and the columns of the Excel export. */
class AccountingSettings extends Model
{
    protected $table = 'accounting_settings';

    protected $fillable = ['currency', 'export_columns'];

    /** Every column the Excel export can have, in order. "date" is always included (the subtotal labels sit there). */
    public const EXPORT_COLUMNS = [
        'date' => 'Date',
        'worker' => 'Worker',
        'event' => 'Event',
        'shift' => 'Shift',
        'role' => 'Role',
        'hours' => 'Hours',
        'rate' => 'Rate',
        'hourly_cost' => 'Hourly cost',
        'fixed_cost' => 'Fixed cost',
        'transport' => 'Transport',
        'extra_total' => 'Other costs',
        'extra_detail' => 'Other costs (detail)',
        'total' => 'Total',
    ];

    protected function casts(): array
    {
        return ['export_columns' => 'array'];
    }

    public static function current(): self
    {
        return static::firstOrCreate([], ['currency' => 'EUR']);
    }

    /** The two Excel reports: the month grouped by worker, or grouped by event. Each has its own columns. */
    public const REPORTS = ['worker', 'event'];

    /**
     * The selected export columns of one report, in the fixed order, always with "date" first.
     * Stored either as one list (older versions: the same columns for both reports) or as {worker: [...], event: [...]}.
     */
    public function columns(string $report = 'worker'): array
    {
        $chosen = $this->export_columns;

        if (is_array($chosen) && ! array_is_list($chosen)) {
            $chosen = $chosen[$report] ?? null;
        }

        $keys = is_array($chosen) && $chosen ? $chosen : array_keys(self::EXPORT_COLUMNS);

        return array_values(array_filter(array_keys(self::EXPORT_COLUMNS), fn ($k) => $k === 'date' || in_array($k, $keys, true)));
    }
}
