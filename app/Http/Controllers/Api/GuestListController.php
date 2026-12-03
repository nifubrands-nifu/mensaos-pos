<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Customer;
use App\Services\AuditLogger;
use App\Support\AuditEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The guest list (customers, with their discount cards) and the list of companies they may belong to. */
class GuestListController extends Controller
{
    public function guests(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $rows = Customer::query()->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', "%$q%")->orWhere('phone', 'like', "%$q%")->orWhere('card_number', 'like', "%$q%")))
            ->orderBy('name')->limit(200)->get();
        $companies = Company::whereIn('id', $rows->pluck('company_id')->filter())->pluck('name', 'id');

        return response()->json(['ok' => true, 'guests' => $rows->map(fn (Customer $c) => $this->guest($c, $companies))->values(), 'companies' => Company::where('is_active', true)->orderBy('name')->get(['id', 'name'])]);
    }

    public function saveGuest(Request $request, ?Customer $customer = null): JsonResponse
    {
        $in = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:120'],
            'card_number' => ['nullable', 'string', 'max:40', Rule::unique('customers', 'card_number')->ignore($customer?->id)],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'], 'notes' => ['nullable', 'string', 'max:500'], 'is_active' => ['nullable', 'boolean'],
            'data_consent' => ['nullable', 'boolean'], 'notify_order_status' => ['nullable', 'boolean'],
        ]);
        // Discount terms change what guests pay, so only someone who may set card discounts can touch them.
        $terms = $request->only(['discount_percent', 'price_category_id', 'stackable', 'allow_manual_entry']);
        if ($terms && ! $request->user()->hasPermission('F_IDGC') && ! $request->user()->isManager()) {
            throw new ApiException('Changing a guest\'s discount needs the guest-card permission (F_IDGC).', 'FORBIDDEN', 403);
        }
        $request->validate(['discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100']]);
        $customer ??= new Customer;
        $new = ! $customer->exists;
        $customer->fill(array_filter($in, fn ($v) => $v !== null) + [])->fill($terms);
        foreach (['phone', 'email', 'card_number', 'notes', 'company_id'] as $k) {
            if (array_key_exists($k, $in)) {
                $customer->{$k} = ($in[$k] === '' ? null : $in[$k]);
            }
        }
        if (array_key_exists('data_consent', $in) && $in['data_consent'] !== null) {
            $customer->data_consent = (bool) $in['data_consent'];
            $customer->data_consent_at = now();
            if (! $customer->data_consent) {   // no consent (or withdrawn): keep the name and card for the till, drop the contact details
                $customer->email = null;
                $customer->notes = null;
            }
        }
        isset($in['notify_order_status']) && $customer->notify_order_status = (bool) $in['notify_order_status'];
        $customer->save();
        AuditLogger::log(AuditEvents::CUSTOMER_SAVED, null, ['customer_id' => $customer->id, 'new' => $new], null, $request->user()->id, ['entity_type' => 'customer', 'entity_id' => $customer->id]);

        return response()->json(['ok' => true, 'guest' => $this->guest($customer->refresh(), collect())], $new ? 201 : 200);
    }

    public function companies(): JsonResponse
    {
        $counts = Customer::whereNotNull('company_id')->selectRaw('company_id, count(*) n')->groupBy('company_id')->pluck('n', 'company_id');

        return response()->json(['ok' => true, 'companies' => Company::orderBy('name')->get()->map(fn (Company $c) => $c->only(['id', 'name', 'contact_name', 'phone', 'email', 'address', 'tax_pin', 'is_active']) + ['guests' => (int) ($counts[$c->id] ?? 0)])->values()]);
    }

    public function saveCompany(Request $request, ?Company $company = null): JsonResponse
    {
        $in = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('companies', 'name')->ignore($company?->id)],
            'contact_name' => ['nullable', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:120'],
            'address' => ['nullable', 'string', 'max:250'], 'tax_pin' => ['nullable', 'string', 'max:40'], 'is_active' => ['nullable', 'boolean'],
        ]);
        $company ??= new Company;
        $new = ! $company->exists;
        $company->fill($in)->save();
        AuditLogger::log(AuditEvents::COMPANY_SAVED, null, ['company_id' => $company->id, 'new' => $new], null, $request->user()->id, ['entity_type' => 'company', 'entity_id' => $company->id]);

        return response()->json(['ok' => true, 'company' => $company->refresh()->only(['id', 'name'])], $new ? 201 : 200);
    }

    /** @return array<string, mixed> */
    private function guest(Customer $c, $companies): array
    {
        return ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'email' => $c->email, 'card_number' => $c->card_number, 'company_id' => $c->company_id,
            'company' => $companies[$c->company_id] ?? null, 'discount_percent' => $c->discount_percent, 'notes' => $c->notes, 'is_active' => (bool) $c->is_active, 'data_consent' => $c->data_consent, 'notify_order_status' => (bool) $c->notify_order_status];
    }
}
