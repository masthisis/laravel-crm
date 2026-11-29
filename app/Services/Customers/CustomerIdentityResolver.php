<?php

namespace App\Services\Customers;

use App\Models\Customer;
use App\Models\CustomerAdminLog;
use App\Models\LeadContact;
use App\Support\PhoneNormalizer;
use Illuminate\Support\Facades\Log;

/**
 * The one place that answers "which CRM customer is this?".
 *
 * Invariant: a CRM customer's id IS the legacy rayan_users.id (the
 * customers table mirrors legacy accounts 1:1).
 */
class CustomerIdentityResolver
{
    /**
     * The customer row for a phone that has no account yet (an unknown caller or a fresh lead): found, or
     * created on first use so a note or reminder never has to wait for a separate «ثبت» step.
     */
    public function ensureForPhone(string $rawPhone, ?int $operatorId = null): ?Customer
    {
        $canonical = PhoneNormalizer::canonical($rawPhone);
        if ($canonical === null) {
            return null;
        }

        $existingId = $this->idForPhone($canonical);
        $existing = $existingId !== null ? Customer::query()->find($existingId) : null;
        if ($existing !== null) {
            return $existing;
        }

        $customer = Customer::create([
            'name' => $canonical, // the table requires a name; «ثبت کاربر» replaces it
            'phone' => $canonical,
            'account_status' => 'pending',
            'is_crm_created' => true,
            'created_by_operator_id' => $operatorId,
        ]);
        CustomerAdminLog::create(['admin_id' => $operatorId, 'customer_id' => $customer->id, 'action' => 'register', 'details' => ['phone' => $canonical], 'ip' => request()->ip()]);

        return $customer;
    }

    /** Customer id for a phone in any notation: the lead contact's link first, then phone/phone2/phone3. */
    public function idForPhone(?string $raw): ?int
    {
        $canonical = PhoneNormalizer::canonical($raw);
        if ($canonical === null) {
            return null;
        }

        return LeadContact::query()->where('phone', $canonical)->whereNotNull('customer_id')->value('customer_id')
            ?? Customer::findByCanonicalPhone($canonical)?->id;
    }

    /**
     * The CRM customer for a legacy user id, creating a stub so the link
     * is never lost. A phone already owned by a different id is logged
     * as an identity conflict and that existing customer is returned.
     */
    public function forLegacyUser(int $legacyUserId, ?string $phone = null): Customer
    {
        $customer = Customer::query()->find($legacyUserId);
        if ($customer !== null) {
            return $customer;
        }

        $canonical = PhoneNormalizer::canonical($phone);
        $byPhone = $canonical !== null ? Customer::findByCanonicalPhone($canonical) : null;
        if ($byPhone !== null) {
            Log::warning('crm.identity_conflict', ['legacy_user_id' => $legacyUserId, 'customer_id' => $byPhone->id, 'phone' => $canonical]);

            return $byPhone;
        }

        $customer = new Customer;
        $customer->id = $legacyUserId;
        $customer->name = '';
        $customer->phone = $canonical ?? $phone;
        $customer->save();

        return $customer;
    }
}
