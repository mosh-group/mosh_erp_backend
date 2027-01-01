<?php

namespace App\Models;

use App\Support\{CustomerContacts, MarketingSurveyHistory, MarketingSurveyLock, MarketingSurveys};

class Customer extends DataRecord
{
    protected $table = 'customers';

    protected static function booted(): void
    {
        static::updating(fn (self $customer) => CustomerContacts::guard($customer));
        static::deleting(fn (self $customer) => abort_if(CustomerContacts::isPrivate($customer), 409,
            'اطلب من مدير المبيعات إلغاء إخفاء معلومات العميل قبل حذفه.'));
        static::updating(fn (self $customer) => MarketingSurveyLock::guard($customer));
        static::deleting(fn (self $customer) => MarketingSurveyLock::ensureOpen($customer));
        static::updated(function (self $customer) {
            MarketingSurveyHistory::record($customer);
            MarketingSurveys::customerChanged($customer);
        });
        static::deleted(function (self $customer) {
            MarketingSurveyLock::forget($customer);
            MarketingSurveyHistory::forget($customer);
            CustomerContacts::forget($customer);
            \App\Support\SalesCustomerAssignments::forget($customer);
            MarketingSurveys::customerChanged($customer, true);
        });
    }
}
