<?php

namespace App\Http\Controllers\Agent;

use App\Filament\Agent\Pages\CustomerFile;
use App\Http\Controllers\Api\Controller;
use App\Models\Customer;
use App\Services\Phone\PbxService;

/**
 * Old «ثبت کاربر» address, kept so existing links (incoming-call popup, call report, board cards) still work.
 * There is no separate page any more: an unknown number opens its «پرونده مشتری» by phone, where «ثبت کاربر»
 * is an action, and notes/reminders work without registering first.
 */
class RegisterCustomerController extends Controller
{
    public function show(string $phone)
    {
        $number = PbxService::fixNumber(urldecode($phone));

        if ($number === null || $number === '0') {
            return redirect('/agent');
        }

        $customer = Customer::findByCanonicalPhone($number);

        return redirect($customer !== null
            ? CustomerFile::getUrl(['user' => $customer->id], panel: 'agent')
            : CustomerFile::getUrl(['phone' => $number], panel: 'agent'));
    }
}
