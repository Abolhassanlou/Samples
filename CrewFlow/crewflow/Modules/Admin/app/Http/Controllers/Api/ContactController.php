<?php

namespace Modules\Admin\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Admin\Models\CompanyProfile;
use Modules\Core\Traits\ApiResponse;
use Modules\Employee\Models\CompanyWorker;

/**
 * Whom a worker calls: the phone and address of their own (home) branch. A branch without a phone / an address
 * falls back to the company's own (the company profile); staff and workers without a branch get the company's.
 * Each part says where it came from, so the app can show "Your branch: Berlin" or just "Company".
 */
class ContactController extends Controller
{
    use ApiResponse;

    public function show(Request $request)
    {
        $branch = CompanyWorker::whereHas('worker', fn ($q) => $q->where('user_id', $request->user()->id))
            ->with('homeBranch')
            ->first()
            ?->homeBranch;

        if ($branch && ! $branch->is_active) {
            $branch = null;
        }

        $company = CompanyProfile::current();

        $phone = $this->filled($branch?->phone);
        $address = $this->filled($branch?->address);

        return $this->success([
            'company_name' => $company->display_name,
            'branch_name' => $branch?->name,
            'phone' => $phone ?? $this->filled($company->phone),
            'phone_from' => $phone ? 'branch' : 'company',
            'address' => $address ?? $this->filled($company->address),
            'address_from' => $address ? 'branch' : 'company',
        ]);
    }

    private function filled(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
