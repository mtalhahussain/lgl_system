<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\WhatsappCost;
use App\Models\WhatsappMessage;
use App\Support\WhatsAppProfile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Copies Meta's approximate daily WhatsApp spend into whatsapp_costs (one set of rows per account: branch_id
 * null = institute account, else the branch owning the account) and summarises delivery and spend per month.
 */
class WhatsAppCostService
{
    public function __construct(private WhatsAppService $whatsApp) {}

    /**
     * Re-reads the last $days days (Meta keeps one year) and replaces those days' rows.
     *
     * @return array{days: int, rows: int, currency: ?string}
     *
     * @throws \RuntimeException when Meta cannot be read
     */
    public function sync(int $days = 35, ?WhatsAppProfile $profile = null): array
    {
        $profile ??= WhatsAppProfile::institute();
        $days = max(1, min(365, $days));
        $from = today()->subDays($days - 1)->startOfDay();
        $to = now();
        $result = $this->whatsApp->pricingAnalytics($from->getTimestamp(), $to->getTimestamp(), $profile);
        $rows = [];
        foreach ($result['points'] as $point) {
            if (! is_numeric($point['start'] ?? null)) {
                continue;
            }
            $day = Carbon::createFromTimestamp((int) $point['start'], config('app.timezone'))->toDateString();
            $key = implode('|', [$day, $this->label($point['pricing_category'] ?? null), $this->label($point['pricing_type'] ?? null),
                strtoupper(substr((string) ($point['country'] ?? ''), 0, 2))]);
            // Several points can share a key (e.g. per tier); add them up.
            $rows[$key] ??= ['volume' => 0, 'cost' => 0.0];
            $rows[$key]['volume'] += max(0, (int) ($point['volume'] ?? 0));
            $rows[$key]['cost'] += max(0, (float) ($point['cost'] ?? 0));
        }
        $account = $profile->accountBranchId;
        DB::transaction(function () use ($rows, $from, $result, $account, $profile) {
            self::forAccount(WhatsappCost::query(), $account)->where('day', '>=', $from->toDateString())->delete();
            $now = now();
            foreach ($rows as $key => $values) {
                [$day, $category, $type, $country] = explode('|', $key);
                WhatsappCost::create(['branch_id' => $account, 'day' => $day, 'pricing_category' => $category, 'pricing_type' => $type, 'country' => $country,
                    'volume' => $values['volume'], 'cost' => number_format($values['cost'], 4, '.', ''), 'currency' => $result['currency'],
                    'created_at' => $now, 'updated_at' => $now]);
            }
            Setting::updateOrCreate(['key' => $profile->costsSyncKey()], ['value' => $now->toIso8601String(), 'type' => 'text',
                'group' => 'whatsapp', 'label' => 'WhatsApp spend last read from Meta', 'is_public' => false]);
        });

        return ['days' => $days, 'rows' => count($rows), 'currency' => $result['currency']];
    }

    /**
     * Delivery counts from our own log (already limited to the working branch) plus Meta's approximate spend
     * for one calendar month: of one account when $profile is given, else of every account.
     */
    public function monthSummary(Carbon $month, ?WhatsAppProfile $profile = null): array
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $messages = WhatsappMessage::where('kind', '!=', 'test')->whereBetween('created_at', [$start, $end]);
        $count = fn (callable $scope) => $scope((clone $messages))->count();
        $costs = WhatsappCost::whereBetween('day', [$start->toDateString(), $end->toDateString()])
            ->when($profile, fn ($query) => self::forAccount($query, $profile->accountBranchId))->get();

        return [
            'label' => $start->format('F Y'),
            'sent' => $count(fn ($q) => $q->whereIn('status', ['sent', 'delivered', 'read'])),
            'delivered' => $count(fn ($q) => $q->whereIn('status', ['delivered', 'read'])),
            'read' => $count(fn ($q) => $q->where('status', 'read')),
            'failed' => $count(fn ($q) => $q->where('status', 'failed')),
            'paid' => $count(fn ($q) => $q->where('pricing_type', 'regular')),
            'free' => $count(fn ($q) => $q->where('pricing_type', 'like', 'free%')),
            'cost' => round((float) $costs->sum(fn ($row) => (float) $row->cost), 4),
            'currency' => $costs->pluck('currency')->filter()->first(),
            'has_costs' => $costs->isNotEmpty(),
            'by_category' => $costs->groupBy('pricing_category')->map(fn ($rows) => ['volume' => $rows->sum('volume'),
                'cost' => round((float) $rows->sum(fn ($row) => (float) $row->cost), 4)])->sortByDesc('cost')->all(),
        ];
    }

    public function lastSyncedAt(?WhatsAppProfile $profile = null): ?Carbon
    {
        $value = Setting::get(($profile ?? WhatsAppProfile::institute())->costsSyncKey());

        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }

    private static function forAccount($query, ?int $accountBranchId)
    {
        return $accountBranchId === null ? $query->whereNull('branch_id') : $query->where('branch_id', $accountBranchId);
    }

    private function label(mixed $value): string
    {
        return is_string($value) && $value !== '' ? mb_substr(strtolower($value), 0, 40) : 'unknown';
    }
}
