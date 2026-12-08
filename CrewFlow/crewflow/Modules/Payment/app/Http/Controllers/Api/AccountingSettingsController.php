<?php

namespace Modules\Payment\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Modules\Core\Traits\ApiResponse;
use Modules\Payment\Models\AccountingSettings;

class AccountingSettingsController extends Controller
{
    use ApiResponse;

    /** Everyone who is logged in may read it (the currency is needed to show amounts). */
    public function show()
    {
        if ($missing = $this->missingTable()) {
            return $missing;
        }

        return $this->success($this->present(AccountingSettings::current()));
    }

    /** Needs settings.manage (see the routes). */
    public function update(Request $request)
    {
        $data = $request->validate([
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'export_columns' => ['nullable', 'array'],
            'export_columns.worker' => ['nullable', 'array'],
            'export_columns.event' => ['nullable', 'array'],
            'export_columns.*.*' => ['string', Rule::in(array_keys(AccountingSettings::EXPORT_COLUMNS))],
        ]);

        if ($missing = $this->missingTable()) {
            return $missing;
        }

        $settings = AccountingSettings::current();
        $settings->update([
            'currency' => $data['currency'],
            // One column list per report: {worker: [...], event: [...]}
            'export_columns' => collect(AccountingSettings::REPORTS)
                ->mapWithKeys(fn ($report) => [$report => array_values($data['export_columns'][$report] ?? [])])
                ->all(),
        ]);

        return $this->success($this->present($settings->fresh()), 'Accounting settings saved');
    }

    private function present(AccountingSettings $settings): array
    {
        return [
            'currency' => $settings->currency,
            'export_columns' => collect(AccountingSettings::REPORTS)->mapWithKeys(fn ($report) => [$report => $settings->columns($report)])->all(),
            'available_columns' => collect(AccountingSettings::EXPORT_COLUMNS)
                ->map(fn ($label, $key) => ['key' => $key, 'label' => $label, 'locked' => $key === 'date'])
                ->values(),
        ];
    }

    /** The table comes with a tenant migration: say so clearly when it has not been run yet. */
    private function missingTable()
    {
        if (Schema::hasTable('accounting_settings')) {
            return null;
        }

        return $this->error('The table “accounting_settings” is missing. Run “php artisan tenants:migrate” once.', 500);
    }
}
