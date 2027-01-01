<?php
namespace App\Support;

/** Fixed discounts are currency amounts before tax. Keep the legacy percent for
 * old readers, but never use a rounded percentage to reconstruct a fixed sum. */
final class QuotationAmounts
{
    public static function currency(array $quote): string
    {
        $currency = $quote['quoteBuilder']['currency'] ?? $quote['currency'] ?? '';
        abort_unless(is_string($currency), 422, 'اختر عملة عرض السعر.');
        return $currency;
    }

    private static function amount(mixed $value, string $currency): int
    {
        abort_unless(!is_bool($value) && is_numeric($value), 422, 'أدخل مبلغاً صحيحاً.');
        return Money::minor($value, $currency);
    }

    /** @return array<int,array{gross:int,discount:int,net:int,tax:int}> */
    public static function normalize(array &$quote, bool $review = false): array
    {
        $mode = $quote['discountMode'] ?? null;
        $fixed = $mode !== null;
        $lines = $quote['lines'] ?? [];
        $currency = self::currency($quote);
        if ($review) {
            abort_if(!$currency, 422, 'اختر عملة العرض قبل إرساله للاعتماد.');
            abort_unless(collect($lines)->contains(fn ($line) => ($line['type'] ?? 'product') === 'product'),
                422, 'أضف خدمة واحدة على الأقل قبل الاعتماد.');
        }
        if ($currency !== '') Money::currency($currency);
        else $currency = 'USD'; // Incomplete drafts only. Never default an approved currency.
        abort_if($fixed && !in_array($mode, ['line', 'total'], true), 422, 'طريقة الحسم غير صالحة.');
        $total = self::amount($quote['discountTotal'] ?? 0, $currency);
        abort_if($mode !== 'total' && $total, 422, 'اختر الحسم على الإجمالي أو على الخدمات فقط.');
        if (!$fixed && !$review) {
            foreach ($lines as $item) abort_if(!empty($item['discountAmount']), 422, 'حدّد طريقة الحسم.');
            return [];
        }
        $parts = [];
        $gross = 0;
        foreach ($lines as $i => $line) {
            if (($line['type'] ?? 'product') !== 'product') continue;
            $qty = (string) ($line['qty'] ?? '');
            $rate = (string) ($line['tax'] ?? 0);
            abort_unless(preg_match('/^\d+(?:\.\d{1,4})?$/D', $qty) && $qty > 0 && $qty < 1e9
                && preg_match('/^\d+(?:\.\d{1,4})?$/D', $rate) && $rate <= 100, 422, 'تحقق من الكمية والضريبة ودقّتهما.');
            $raw = bcmul((string) self::amount($line['price'] ?? null, $currency), $qty, 4);
            abort_if(bccomp($raw, '90000000000000', 4) >= 0, 422, 'قيمة الخدمة أكبر من الحد المدعوم.');
            $base = Money::round($raw);
            $gross += $base;
            abort_if($gross >= 90000000000000, 422, 'قيمة العرض أكبر من الحد المدعوم.');
            if (!$fixed) continue;
            $amount = self::amount($line['discountAmount'] ?? 0, $currency);
            abort_if(($mode === 'total' && $amount) || $amount > $base, 422,
                'تحقّق من حسم الخدمة. لا يمكن جمع حسمين أو تجاوز سعر الخدمة.');
            $parts[$i] = ['gross' => $base, 'discount' => $amount];
        }
        abort_if($total > $gross, 422, 'الحسم أكبر من إجمالي العرض.');
        $cumulative = $used = 0;
        foreach ($parts as $i => &$part) {
            $cumulative += $part['gross'];
            // Round cumulative shares so that the last cent is never lost.
            if ($mode === 'total' && $total) {
                $next = Money::round(bcdiv(bcmul((string)$total, (string)$cumulative, 0), (string)$gross, 16));
                $part['discount'] = $next - $used;
                $used = $next;
            }
            $part['net'] = $part['gross'] - $part['discount'];
            $part['tax'] = Money::round(bcdiv(bcmul((string)$part['net'], (string)($lines[$i]['tax'] ?? 0), 4), '100', 8));
            $quote['lines'][$i]['discount'] = !$part['gross'] ? 0 :
                Money::round(bcdiv(bcmul((string)$part['discount'], '1000000', 0), (string)$part['gross'], 16)) / 10000;
        }
        unset($part);
        return $parts;
    }

    /** Convert a fixed amount only where a four-place invoice percentage is lossy. */
    public static function invoiceLines(array $quote, string $currency): array
    {
        $fixed = isset($quote['discountMode']);
        if ($fixed) abort_unless(self::currency($quote) === $currency, 422, 'عملة الفاتورة مختلفة عن العرض.');
        $parts = $fixed ? self::normalize($quote) : [];
        $result = [];
        $scale = $currency === 'JOD' ? 3 : 2;
        foreach ($quote['lines'] ?? [] as $i => $line) {
            if (($line['type'] ?? 'product') !== 'product') continue;
            $row = ['name' => ($line['product'] ?? '') ?: ($line['description'] ?? ''),
                'description' => $line['description'] ?? '', 'qty' => $line['qty'] ?? '',
                'price' => $line['price'] ?? '', 'discount' => $line['discount'] ?? 0, 'tax' => $line['tax'] ?? 0];
            if (isset($parts[$i])) {
                $part = $parts[$i];
                $raw = bcmul((string)Money::minor($row['price'], $currency), (string)$row['qty'], 4);
                $net = Money::round(bcdiv(bcmul($raw, bcsub('100', (string)$row['discount'], 4), 8), '100', 12));
                if ($net !== $part['net']) {
                    $amount = bcdiv((string)$part['discount'], (string)(10 ** $scale), $scale);
                    $row['description'] = trim($row['description'].' [الكمية '.$row['qty'].' × '.$row['price'].'، الحسم '.$amount.']');
                    $row['qty'] = 1;
                    $row['price'] = bcdiv((string)$part['net'], (string)(10 ** $scale), $scale);
                    $row['discount'] = 0;
                }
            }
            $result[] = $row;
        }
        return $result;
    }
}
