<?php

namespace Modules\Payment\Http\Controllers\Api;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Core\Traits\ApiResponse;
use Modules\Payment\Models\AccountingSettings;
use Modules\Payment\Models\WorkLog;
use Modules\Payment\Models\WorkLogCost;
use Modules\Payment\Support\SimpleXlsx;

/**
 * The small accounting: what the approved shifts cost, per month — hourly cost, fixed cost, transport and any
 * extra costs the company added — so Accounting can show one month at a time instead of everything at once.
 */
class WorkCostController extends Controller
{
    use ApiResponse;

    /** ?month=YYYY-MM (default: this month if it has data, otherwise the latest month with data) */
    public function index(Request $request)
    {
        $request->validate(['month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);

        return $this->success($this->monthData($request->query('month')));
    }

    /**
     * An Excel file of one month: ?month=YYYY-MM&group=worker|event. Sorted by worker (or event), with a subtotal
     * after every group and the month's total at the end. The columns and the currency come from the company's
     * accounting settings.
     */
    public function export(Request $request)
    {
        $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'group' => ['nullable', 'in:worker,event'],
        ]);

        $byEvent = $request->query('group') === 'event';
        $data = $this->monthData($request->query('month'));
        $rows = collect($data['rows']);
        $settings = AccountingSettings::current();
        $currency = $settings->currency;

        // key => [header, width, numeric, value of a row]
        $money = " ($currency)";
        $definitions = [
            'date' => ['Date', 12, false, fn ($r) => $r['work_date']],
            'worker' => ['Worker', 24, false, fn ($r) => $r['worker_name']],
            'event' => ['Event', 28, false, fn ($r) => $r['event_title']],
            'shift' => ['Shift', 28, false, fn ($r) => $r['shift_title']],
            'role' => ['Role', 18, false, fn ($r) => $r['role']],
            'hours' => ['Hours', 9, true, fn ($r) => $r['hours']],
            'rate' => ['Rate'.$money.'/h', 14, false, fn ($r) => $r['rate']],
            'hourly_cost' => ['Hourly cost'.$money, 17, true, fn ($r) => $r['hourly_cost']],
            'fixed_cost' => ['Fixed cost'.$money, 16, true, fn ($r) => $r['fixed_cost']],
            'transport' => ['Transport'.$money, 16, true, fn ($r) => $r['transport']],
            'extra_total' => ['Other costs'.$money, 17, true, fn ($r) => $r['extra_total']],
            'extra_detail' => ['Other costs (detail)', 36, false, fn ($r) => collect($r['extras'])->map(fn ($e) => $e['label'].': '.number_format($e['amount'], 2, '.', ''))->implode('; ')],
            'total' => ['Total'.$money, 15, true, fn ($r) => $r['total']],
        ];

        $keys = $settings->columns($byEvent ? 'event' : 'worker');
        $sheet = (new SimpleXlsx('Costs '.$data['month']))->widths(array_map(fn ($k) => $definitions[$k][1], $keys));
        $sheet->add(array_map(fn ($k) => $definitions[$k][0], $keys), true);

        $totalRow = function (string $label, $items) use ($keys, $definitions) {
            return array_map(function ($k) use ($label, $items, $definitions) {
                if ($k === 'date') {
                    return $label;
                }

                return $definitions[$k][2] ? round((float) collect($items)->sum($this->sumKey($k)), 2) : null;
            }, $keys);
        };

        $groups = $rows
            ->groupBy(fn ($r) => ($byEvent ? $r['event_title'] : $r['worker_name']) ?: ($byEvent ? 'No event' : 'Unknown worker'))
            ->sortKeys(SORT_NATURAL | SORT_FLAG_CASE);

        foreach ($groups as $label => $items) {
            foreach ($items as $r) {
                $sheet->add(array_map(fn ($k) => $definitions[$k][3]($r), $keys));
            }
            $sheet->add($totalRow('Subtotal '.$label, $items), true);
            $sheet->add([]);
        }

        $sheet->add($totalRow('Total '.$data['month'], $rows), true);

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $sheet->save($path);

        return response()
            ->download($path, 'accounting-'.$data['month'].'-by-'.($byEvent ? 'event' : 'worker').'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
            ->deleteFileAfterSend(true);
    }

    /** The field of a month row that a numeric export column adds up. */
    private function sumKey(string $column): string
    {
        return $column;
    }

    private function monthData(?string $requested): array
    {
        $allowed = \Modules\Organization\Services\BranchAccessService::make()->allowedFor(request()->user());
        $inBranches = fn ($q) => $q->whereHas('shift', fn ($s) => $s->whereIn('branch_id', $allowed));

        $months = WorkLog::select('id', 'work_date', 'hours_worked', 'total_amount')
            ->when($allowed !== null, $inBranches)
            ->get()
            ->groupBy(fn ($l) => $l->work_date->format('Y-m'))
            ->map(fn ($g, $m) => [
                'month' => $m,
                'shifts' => $g->count(),
                'hours' => round((float) $g->sum('hours_worked'), 2),
                'total' => round((float) $g->sum('total_amount'), 2),
            ])
            ->sortKeysDesc()
            ->values();

        $month = $requested
            ?: ($months->contains('month', now()->format('Y-m')) ? now()->format('Y-m') : ($months->first()['month'] ?? now()->format('Y-m')));

        $from = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfMonth();

        $logs = WorkLog::whereBetween('work_date', [$from->toDateString(), $from->copy()->endOfMonth()->toDateString()])
            ->when($allowed !== null, $inBranches)
            ->with(['worker', 'shift.event', 'shift.role', 'assignment.position.role'])
            ->orderBy('work_date')
            ->orderBy('id')
            ->get();

        $extras = WorkLogCost::whereIn('work_log_id', $logs->pluck('id'))->orderBy('id')->get()->groupBy('work_log_id');

        $rows = $logs->map(function ($log) use ($extras) {
            $own = $extras->get($log->id, collect());
            $hours = (float) $log->hours_worked;
            [$fixed, $hourly] = $this->splitPay($log);

            return [
                'work_log_id' => $log->id,
                'role' => $log->assignment?->position?->role?->name ?? $log->shift?->role?->name,
                'rate_type' => $log->shift?->rate_type === 'fixed' ? 'fixed' : 'hourly',
                // the pay per hour, worked back from the hourly part
                'rate' => $hours > 0 ? round($hourly / $hours, 2) : 0.0,
                'missing_pay' => $hourly <= 0 && $fixed <= 0,
                'worker_id' => $log->worker_id,
                'worker_name' => $log->worker?->name,
                'event_title' => $log->shift?->event?->title,
                'shift_title' => $log->shift?->title,
                'work_date' => $log->work_date->toDateString(),
                'hours' => (float) $log->hours_worked,
                'hourly_cost' => round($hourly, 2),
                'fixed_cost' => round($fixed, 2),
                'transport' => (float) $log->transport_amount,
                'extras' => $own->map(fn ($c) => ['id' => $c->id, 'label' => $c->label, 'amount' => (float) $c->amount])->values()->all(),
                'extra_total' => round((float) $own->sum('amount'), 2),
                'total' => (float) $log->total_amount,
            ];
        })->values();

        return [
            'month' => $month,
            'months' => $months,
            'rows' => $rows->all(),
            'totals' => [
                'shifts' => $rows->count(),
                'hours' => round($rows->sum('hours'), 2),
                'hourly_cost' => round($rows->sum('hourly_cost'), 2),
                'fixed_cost' => round($rows->sum('fixed_cost'), 2),
                'transport' => round($rows->sum('transport'), 2),
                'extra_total' => round($rows->sum('extra_total'), 2),
                'total' => round($rows->sum('total'), 2),
            ],
        ];
    }

    /** Pay and costs of a branch that is not one of the user's: not there for them. */
    private function guardBranch(WorkLog $workLog): void
    {
        abort_unless(\Modules\Organization\Services\BranchAccessService::make()->canAccess(request()->user(), $workLog->shift?->branch_id), 404);
    }

    public function store(Request $request, WorkLog $workLog)
    {
        $this->guardBranch($workLog);

        $data = $request->validate([
            'label' => ['required', 'string', 'max:80'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:100000'],
        ]);

        $cost = WorkLogCost::create(['work_log_id' => $workLog->id, 'label' => trim($data['label']), 'amount' => $data['amount']]);
        $this->recalculate($workLog);

        return $this->success(['id' => $cost->id], 'Cost added', 201);
    }

    /**
     * Sets the pay of one approved shift by hand: `rate` is the pay per hour (× the hours worked), `fixed_amount` a
     * fixed cost on top, `transport_amount` the transport. Send only what changes — whatever is left out stays as
     * it is. Pay and total are recalculated; the extra costs stay.
     */
    public function setPay(Request $request, WorkLog $workLog)
    {
        $this->guardBranch($workLog);
        $data = $request->validate([
            'rate' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'fixed_amount' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'transport_amount' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);

        $this->applyPay($workLog, $data);

        return $this->success(['total' => (float) $workLog->total_amount], 'Pay updated');
    }

    /**
     * The same pay for many shifts at once — e.g. every worker of one role at a big event: `work_log_ids` plus any of
     * rate / fixed_amount / transport_amount (whatever is left out stays). With `only_missing`, shifts that already
     * have pay are skipped, so nothing set by hand is overwritten.
     */
    public function bulkPay(Request $request)
    {
        $data = $request->validate([
            'work_log_ids' => ['required', 'array', 'min:1', 'max:1000'],
            'work_log_ids.*' => ['integer'],
            'rate' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'fixed_amount' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'transport_amount' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'only_missing' => ['nullable', 'boolean'],
        ]);

        if (! isset($data['rate']) && ! isset($data['fixed_amount']) && ! isset($data['transport_amount'])) {
            return $this->error('Enter at least one amount.', 422);
        }

        $updated = 0;
        $skipped = 0;

        DB::transaction(function () use ($data, &$updated, &$skipped) {
            foreach (WorkLog::with('shift')->whereIn('id', $data['work_log_ids'])->get() as $log) {
                if (! \Modules\Organization\Services\BranchAccessService::make()->canAccess($request->user(), $log->shift?->branch_id)) {
                    continue;
                }

                if (! empty($data['only_missing']) && (float) $log->base_amount > 0) {
                    $skipped++;

                    continue;
                }
                $this->applyPay($log, $data);
                $updated++;
            }
        });

        return $this->success(['updated' => $updated, 'skipped' => $skipped], "Pay set for {$updated} shift(s)");
    }

    /** Applies rate / fixed_amount / transport_amount (any of them) to one work log and recalculates its total. */
    private function applyPay(WorkLog $workLog, array $data): void
    {
        [$fixed, $hourly] = $this->splitPay($workLog);

        if (isset($data['rate'])) {
            $hourly = round((float) $workLog->hours_worked * (float) $data['rate'], 2);
        }
        if (isset($data['fixed_amount'])) {
            $fixed = round((float) $data['fixed_amount'], 2);
        }
        $transport = isset($data['transport_amount']) ? round((float) $data['transport_amount'], 2) : (float) $workLog->transport_amount;

        $base = round($hourly + $fixed, 2);
        $extra = (float) WorkLogCost::where('work_log_id', $workLog->id)->sum('amount');

        $workLog->forceFill([
            'base_amount' => $base,
            'fixed_part' => $fixed,
            'transport_amount' => $transport,
            'total_amount' => $base + $transport + $extra,
        ])->save();
    }

    /** [fixed part, hourly part] of the pay: the fixed part is set by hand, else the whole amount of a fixed shift. */
    private function splitPay(WorkLog $log): array
    {
        $fixed = $log->fixed_part !== null
            ? (float) $log->fixed_part
            : ($log->shift?->rate_type === 'fixed' ? (float) $log->base_amount : 0.0);

        return [$fixed, max(0.0, (float) $log->base_amount - $fixed)];
    }

    public function destroy(WorkLogCost $cost)
    {
        $log = $cost->workLog;
        $this->guardBranch($log);
        $cost->delete();
        $this->recalculate($log);

        return $this->success(null, 'Cost removed');
    }

    /** total = hourly / fixed cost + transport + extra costs */
    private function recalculate(WorkLog $log): void
    {
        $extra = (float) WorkLogCost::where('work_log_id', $log->id)->sum('amount');
        $log->update(['total_amount' => (float) $log->base_amount + (float) $log->transport_amount + $extra]);
    }
}
