<?php

namespace App\Support;

use App\Models\{Customer, Invoice, Payment, Setting, User};

/** Assignment limits existing access. It never grants accounting or task permissions. */
final class SalesCustomerScope
{
    /** The default employee role is task-only. Assignment enables work on these
     * documents, never the whole Sales module or an explicit account denial. */
    public static function canWork(User $actor, string $action): bool
    {
        return in_array($action, ['list', 'details', 'create', 'edit'], true)
            && SalesCustomerAssignments::restricted($actor)
            && $actor->allows('sales', 'view')
            && data_get($actor->data, 'moduleOverrides.sales.'.$action) !== false
            && self::portfolio($actor) !== [];
    }

    private static function portfolio(User $actor): array
    {
        return Setting::memoizedRead('@customer-ids:'.$actor->id,
            fn () => array_fill_keys(SalesCustomerAssignments::ids($actor), true));
    }

    public static function assigned(User $actor, mixed $id): bool
    {
        if (!SalesCustomerAssignments::restricted($actor)) return true;
        return is_scalar($id) && isset(self::portfolio($actor)[(string) $id]);
    }

    private static function payment(User $actor, array $payment, bool $writing = false): bool
    {
        // A reversal can omit the party and invoice entirely. Its original
        // payment determines customer access, never the reversal's payload.
        if (($payment['kind'] ?? '') === 'reversal') {
            $id = $payment['reverses'] ?? null;
            if (!is_scalar($id) || blank($id)) return false;
            $payment = Setting::memoizedRead('@original-payment:'.$id, fn () => Payment::find($id)?->data);
            if (!$payment || ($payment['kind'] ?? '') === 'reversal') return false;
        }
        if (($payment['kind'] ?? '') === 'customer') return self::assigned($actor, $payment['partyId'] ?? null);
        if (($payment['kind'] ?? '') !== 'receipt') return true;
        // FinanceRules sets partyId from the invoice *after* write authorization.
        // Only persisted receipts can use that field without checking the invoice.
        if (!$writing && filled($payment['partyId'] ?? null)) return self::assigned($actor, $payment['partyId']);
        $doc = $payment['docId'] ?? null;
        if (!is_string($doc) || !str_starts_with($doc, 'INV:')) return false;
        $customer = Setting::memoizedRead('@receipt-customer:'.$doc, function () use ($doc) {
            $invoice = Invoice::find(substr($doc, 4));
            return $invoice?->data['finance21']['partyId'] ?? $invoice?->customer_id;
        });
        return self::assigned($actor, $customer);
    }

    public static function permits(User $actor, string $resource, array $document): bool
    {
        if ($resource === 'customers') return self::assigned($actor, $document['id'] ?? null);
        if (!in_array($resource, ['quotations', 'service-contracts', 'invoices', 'financial-documents', 'payments'], true)
            || !SalesCustomerAssignments::restricted($actor)) return true;

        if ($resource === 'payments') return self::payment($actor, $document);
        if ($resource === 'financial-documents') {
            return ($document['kind'] ?? '') !== 'customer' || self::assigned($actor, $document['partyId'] ?? null);
        }
        $id = $document['customerId'] ?? $document['finance21']['partyId'] ?? '';
        if (filled($id)) return self::assigned($actor, $id);

        // Historical documents can have only the customer name. Require one exact
        // match, never a partial match or the old free-text salesperson field.
        $name = $document['customer'] ?? '';
        if (!is_string($name) || trim($name) === '') return false;
        $index = Setting::memoizedRead('@sales-customer-names', function () {
            $byName = [];
            foreach (Customer::get(['id', 'data->name as label']) as $row) {
                if (!is_string($row->label)) continue;
                $byName[$row->label] = array_key_exists($row->label, $byName) ? null : $row->id;
            }
            return $byName;
        });
        return self::assigned($actor, $index[$name] ?? null);
    }

    public static function guardWrite(User $actor, string $resource, ?array $old, array $new): void
    {
        if ($old !== null) abort_unless(self::permits($actor, $resource, $old), 403, 'هذا العميل غير موكّل إليك.');
        if (!$new) return;
        if ($resource === 'payments' && SalesCustomerAssignments::restricted($actor)) {
            abort_unless(self::payment($actor, $new, true), 403, 'هذا العميل غير موكّل إليك.');
            return;
        }
        abort_unless(self::permits($actor, $resource, $new), 403, 'هذا العميل غير موكّل إليك.');
        if (!in_array($resource, ['quotations', 'service-contracts'], true)
            || !SalesCustomerAssignments::restricted($actor) || blank($new['customerId'] ?? null)
            || blank($new['customer'] ?? null) || ($old && ($old['customerId'] ?? null) === $new['customerId']
                && ($old['customer'] ?? null) === $new['customer'])) return;
        abort_unless(Customer::find((string) $new['customerId'])?->data['name'] === $new['customer'],
            422, 'اسم العميل لا يطابق العميل المحدد.');
    }
}
