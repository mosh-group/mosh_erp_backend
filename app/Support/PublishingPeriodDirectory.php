<?php

namespace App\Support;

use App\Models\{Setting, User};
use Illuminate\Database\Eloquent\Builder;

final class PublishingPeriodDirectory
{
    private const MONTHLY = [
        'calendar' => PublishingCalendar::PREFIX,
        'promotion' => PromotionReport::PREFIX,
        'publication' => DailyPublication::PREFIX,
        'clientPromotion' => ClientPromotionReport::PREFIX,
    ];
    private const ANNUAL = [
        'collections' => SponsoredCollections::PREFIX,
        'selaCollections' => SponsoredCollections::SELA_PREFIX,
    ];

    public static function list(User $actor): array
    {
        $clients = array_column(PublishingCalendar::clients($actor)['clients'], 'name', 'id');
        $tables = [];
        $monthly = self::settings(self::MONTHLY)->whereNull('value->_periodDeleted')->select(['id', 'version'])->cursor();
        foreach ($monthly as $setting) {
            foreach (self::MONTHLY as $kind => $prefix) {
                if (!str_starts_with($setting->id, $prefix)) continue;
                $clientScoped = in_array($kind, ['calendar', 'clientPromotion'], true);
                $suffix = substr($setting->id, strlen($prefix));
                $pattern = '/\A([0-9]{4})_(0[1-9]|1[0-2])'.($clientScoped ? '_([A-Za-z0-9_-]{1,64})' : '').'\z/';
                if (!preg_match($pattern, $suffix, $parts) || !(int) $parts[1]) break;
                $table = ['kind' => $kind, 'year' => (int) $parts[1], 'month' => (int) $parts[2], 'version' => $setting->version];
                if ($clientScoped) {
                    if (!isset($clients[$parts[3]])) break;
                    $table += ['clientId' => $parts[3], 'name' => $clients[$parts[3]]];
                }
                $tables[] = $table;
                break;
            }
        }

        foreach (self::settings(self::ANNUAL)->select(['id', 'value', 'version'])->cursor() as $setting) {
            foreach (self::ANNUAL as $kind => $prefix) {
                if (!str_starts_with($setting->id, $prefix)) continue;
                $suffix = substr($setting->id, strlen($prefix));
                if (!preg_match('/\A[0-9]{4}\z/', $suffix) || !(int) $suffix) break;
                foreach (self::ledgerMonths($setting->value ?? [], $suffix) as $month) {
                    $tables[] = ['kind' => $kind, 'year' => (int) $suffix, 'month' => $month, 'version' => $setting->version];
                }
                break;
            }
        }

        usort($tables, fn (array $a, array $b) => [$b['year'], $b['month']] <=> [$a['year'], $a['month']]
            ?: strnatcasecmp($a['name'] ?? '', $b['name'] ?? ''));
        return ['tables' => $tables];
    }

    private static function settings(array $prefixes): Builder
    {
        return Setting::query()->where(function (Builder $query) use ($prefixes) {
            foreach ($prefixes as $prefix) {
                $escaped = strtr($prefix, ['!' => '!!', '%' => '!%', '_' => '!_']);
                $query->orWhereRaw("id LIKE ? ESCAPE '!'", [$escaped.'%']);
            }
        });
    }

    private static function ledgerMonths(array $ledger, string $year): array
    {
        $months = [];
        foreach ($ledger['rows'] ?? [] as $row) {
            $date = (string) ($row['date'] ?? '');
            if (preg_match('/\A'.$year.'-(0[1-9]|1[0-2])-[0-9]{2}\z/', $date, $parts)) $months[(int) $parts[1]] = true;
        }
        foreach ($ledger['cards'] ?? [] as $card) {
            $month = (int) ($card['month'] ?? 0);
            if ($month >= 1 && $month <= 12) $months[$month] = true;
        }
        return array_keys($months);
    }
}
