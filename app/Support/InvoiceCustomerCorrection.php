<?php

namespace App\Support;

use App\Models\{CashAccount, Invoice, Payment, Setting, Task, User};
use App\Services\R34\{CommandContext, SalesTaskBilling};
use Illuminate\Support\{Arr, Str};
use Illuminate\Support\Facades\DB;

/** Both steps run under the same R19Store business lock, on either side of the task move. */
final class InvoiceCustomerCorrection
{
    public const RECEIPT_CONTEXT = 'invoice-customer-correction-receipt';
    private const CHANGED = 'تغيّرت الفاتورة أو سندات القبض. راجع بيانات التصحيح مرة أخرى.';
    private const INVALID = 'راجع ارتباط الفاتورة وسندات القبض بالعميل قبل التصحيح.';

    public static function preview(Invoice $invoice, string $customerId, string $customer): array
    {
        $doc = $invoice->data['finance21'] ?? [];
        $id = 'INV:'.$invoice->id;
        $link = Setting::valueOf('finance-links')[$id] ?? null;
        abort_unless(($doc['status'] ?? '') === 'posted' && !empty($doc['postedAt'])
            && ($doc['kind'] ?? '') === 'customer' && empty($doc['opening22']) && empty($doc['sourceId'])
            && !$invoice->quotation_id && empty($invoice->data['source'])
            && (string) $invoice->customer_id === $customerId && ($invoice->data['customer'] ?? '') === $customer
            && (string) ($doc['partyId'] ?? '') === $customerId && ($doc['party'] ?? '') === $customer
            && (!$link || $link === 'customer:'.$customerId), 409, self::INVALID);
        abort_if(Task::where('data->finance21InvoiceId', $id)->where('status', 'archived_invoiced')->exists(),
            409, 'الفاتورة مرتبطة بمهمة مؤرشفة.');
        FinanceRules::lockDate($doc['date']);
        FinanceRules::lockDate(today()->toDateString());
        $payments = [];
        $total = 0;
        foreach (Payment::where('data->docId', $id)->orderBy('id')->get() as $row) {
            $p = $row->data;
            if (!empty($p['reversedAt']) || $p['kind'] === 'reversal') continue;
            $account = CashAccount::find($p['accountId'] ?? '')?->data;
            abort_unless($p['kind'] === 'receipt' && $p['currency'] === $doc['currency']
                && (string) ($p['partyId'] ?? '') === $customerId && empty($p['advanceId']) && empty($p['sourceId'])
                && empty($p['toAccountId']) && $p['amount'] > 0 && $account && ($account['active'] ?? true)
                && $account['currency'] === $p['currency'] && $p['date'] >= $account['openingDate']
                && $p['date'] >= $doc['date'] && $p['date'] <= today()->toDateString(), 409, self::INVALID);
            FinanceRules::lockDate($p['date']);
            $payments[$row->id] = $row->version;
            $total += $p['amount'];
        }
        abort_if($total > $doc['total'], 409, self::INVALID);
        return ['version' => $invoice->version, 'customerId' => $customerId, 'customer' => $customer,
            'payments' => $payments, 'paidMinor' => $total];
    }

    private static function authorize(User $actor, string $reason): void
    {
        abort_unless(TaskQueueTransfer::canManageStore($actor), 403);
        abort_unless(DB::transactionLevel() > 0 && preg_match('/[^\s\p{C}]/u', $reason), 422, 'اكتب سبب تصحيح العميل.');
    }

    public static function cancel(User $actor, string $tx, array $invoices, string $reason): array
    {
        if (!$invoices) return [];
        self::authorize($actor, $reason);
        $cancelled = [];
        foreach ($invoices as $id => $expected) {
            $invoice = Invoice::lockForUpdate()->find((string) $id);
            abort_unless($invoice && self::preview($invoice, $expected['customerId'], $expected['customer']) === $expected,
                409, self::CHANGED);
            $receipts = [];
            foreach ($expected['payments'] as $key => $version) {
                $receipts[] = Records::change($actor, ['resource' => 'payments', 'action' => 'update',
                    'id' => (string) $key, 'version' => $version, 'data' => [
                        'reversedAt' => now()->toIso8601String(), 'reverseReason' => $reason,
                    ]], $tx);
            }
            $change = Records::change($actor, ['resource' => 'invoices', 'action' => 'update', 'id' => (string) $id,
                'version' => $expected['version'], 'data' => ['finance21' => ['status' => 'cancelled', 'cancelReason' => $reason]]], $tx);
            $cancelled[$id] = ['replacementId' => (string) Str::ulid(), 'invoice' => $change, 'receipts' => $receipts];
        }
        return $cancelled;
    }

    public static function replace(User $actor, string $tx, array $cancelled, array $after, string $reason): void
    {
        if (!$cancelled) return;
        self::authorize($actor, $reason);
        $changes = [];
        foreach ($cancelled as $item) {
            $changes = [...$changes, ...$item['receipts'], $item['invoice']];
            $old = $item['invoice']['before'];
            $doc = $old['finance21'];
            $id = $item['replacementId'];
            $date = today()->toDateString();
            $finance = Arr::only($doc, ['lines', 'currency', 'taskIds', 'pricedTaskId', 'customerPackageId',
                'sourceLabel', 'reference', 'notes', 'files']) + [
                'status' => 'draft', 'partyId' => $after['customerId'], 'date' => $date,
                'dueDate' => max($date, $doc['dueDate']), 'createdBy' => $actor->name, 'createdAt' => now()->toIso8601String(),
                'correction' => ['invoiceId' => $old['id'], 'number' => $old['number'] ?? '', 'reason' => $reason],
            ];
            $context = isset($doc['customerPackageId']) ? CustomerPackages::DRAFT_CONTEXT : SalesTaskBilling::DRAFT_CONTEXT;
            $draft = CommandContext::run($context, $id, fn () => Records::change($actor, [
                'resource' => 'invoices', 'action' => 'create', 'id' => $id,
                'data' => ['customer' => $after['customer'], 'number' => 'INV/C-'.$id, 'status' => 'مسودة', 'finance21' => $finance],
            ], $tx));
            $changes[] = $draft;
            $posted = Records::change($actor, ['resource' => 'invoices', 'action' => 'update', 'id' => $id,
                'version' => $draft['after']['_version'], 'data' => ['status' => 'معتمدة',
                    'finance21' => ['status' => 'posted'] + $draft['after']['finance21']]], $tx);
            $changes[] = $posted;
            foreach (['currency', 'lines', 'net', 'tax', 'total'] as $key) {
                abort_unless($posted['after']['finance21'][$key] === $doc[$key], 409, self::INVALID);
            }
            foreach ($item['receipts'] as $change) {
                self::replaceReceipt($actor, $tx, $id, $change['before'], $reason, $changes);
            }
        }
        // Validate all balances and materialize the original entries, reversals and replacements together.
        BusinessRules::afterTransaction($actor, $changes, $tx);
    }

    private static function replaceReceipt(User $actor, string $tx, string $invoiceId, array $old, string $reason, array &$changes): void
    {
        $id = (string) Str::ulid();
        $date = today()->toDateString();
        $receipt = Arr::only($old, ['amount', 'currency', 'accountId', 'reference', 'files']) + [
            'number' => 'RCPT/C-'.$id, 'date' => $date, 'kind' => 'receipt', 'docId' => 'INV:'.$invoiceId,
            'note' => trim(($old['note'] ?? '')."\nبديل السند ".($old['number'] ?? $old['id']).' — '.$reason),
        ];
        // Credit the account immediately before the offset, so an already spent receipt
        // never causes a transient negative balance in either ledger implementation.
        $changes[] = CommandContext::run(self::RECEIPT_CONTEXT, $id, fn () => Records::change($actor, [
            'resource' => 'payments', 'action' => 'create', 'id' => $id, 'data' => $receipt,
        ], $tx));
        $reverseId = (string) Str::ulid();
        $changes[] = Records::change($actor, ['resource' => 'payments', 'action' => 'create', 'id' => $reverseId,
            'data' => ['number' => 'REV/C-'.$reverseId, 'date' => $date, 'kind' => 'reversal',
                'currency' => $old['currency'], 'amount' => $old['amount'], 'reverses' => $old['id'],
                'reference' => $reason, 'at' => now()->addMicrosecond()->format('Y-m-d\TH:i:s.uP'), 'by' => $actor->name]], $tx);
    }
}
