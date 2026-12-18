<?php

namespace App\Modules\Support\Application\TicketOS;

use App\Modules\Identity\Infrastructure\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class TicketOperationsReport
{
    public const TIMEZONE = 'Asia/Shanghai';

    public static function currentMonth(): string
    {
        return CarbonImmutable::now(self::TIMEZONE)->format('Y-m');
    }

    public static function currentWeek(): string
    {
        return CarbonImmutable::now(self::TIMEZONE)->format('o-\WW');
    }

    public function monthly(User $actor, string $month): array
    {
        $from = CarbonImmutable::createFromFormat('!Y-m', $month, self::TIMEZONE);
        return $this->period($actor, 'month', $month, $from, $from->addMonth());
    }

    public static function weekStart(string $week): CarbonImmutable
    {
        return CarbonImmutable::create(2000, 1, 1, 0, 0, 0, self::TIMEZONE)
            ->setISODate((int) substr($week, 0, 4), (int) substr($week, 6, 2))->startOfDay();
    }

    public function weekly(User $actor, string $week): array
    {
        $from = self::weekStart($week);
        return $this->period($actor, 'week', $week, $from, $from->addWeek());
    }

    private function period(User $actor, string $period, string $value, CarbonImmutable $from, CarbonImmutable $next): array
    {
        $now = CarbonImmutable::now(self::TIMEZONE);
        $until = $next->min($now);
        $start = $from->utc()->toDateTimeString();
        $end = $until->utc()->toDateTimeString();

        return DB::transaction(function () use ($actor, $period, $value, $start, $end, $now, $from, $next, $until): array {
            $tickets = $this->tickets($actor);
            $diagnoses = DB::table('support_ticket_diagnoses as d')
                ->leftJoin('order_items as i', 'i.id', '=', 'd.order_item_id')
                ->whereIn('d.support_ticket_id', (clone $tickets)->select('t.id'))
                ->where(fn (Builder $q) => $q->whereNull('d.order_item_id')->orWhere(fn (Builder $q) =>
                    $this->allowedOrder($q, $actor, 'i.order_id', 'd.support_ticket_id')
                ));
            $diagnosisCounts = $this->between($diagnoses, 'd.created_at', $start, $end)
                ->selectRaw('d.category, count(*) as total')->groupBy('d.category')->pluck('total', 'category');
            $categories = collect(TicketDiagnosisService::CATEGORIES)
                ->map(fn (string $key) => ['key' => $key, 'count' => (int) $diagnosisCounts->get($key, 0)])->values()->all();

            $factory = null;
            if (Schema::hasTable('support_ticket_factory_cases')) {
                $factoryCases = $this->cases('support_ticket_factory_cases', $actor, $tickets);
                $periodFactory = $this->between($factoryCases, 'c.created_at', $start, $end);
                $factory = ['records' => (clone $periodFactory)->count(),
                    'registered_units' => (int) $periodFactory->sum('c.replacement_quantity')];
            }

            $loss = null;
            if ($actor->can('logistics.view') && Schema::hasTable('ticket_os_lost_parcels')) {
                $lossCases = $this->cases('ticket_os_lost_parcels', $actor, $tickets);
                $loss = [
                    'recorded' => $this->between(clone $lossCases, 'c.created_at', $start, $end)->count(),
                    'completed' => $this->between((clone $lossCases)->where('c.status', 'completed'), 'c.completed_at', $start, $end)->count(),
                    'remaining_at_cutoff' => $lossCases->where('c.created_at', '<', $end)
                        ->where(fn (Builder $q) => $q->whereNull('c.completed_at')->orWhere('c.completed_at', '>=', $end))->count(),
                ];
            }

            return [
                'period' => $period,
                'week' => $period === 'week' ? $value : null,
                'month' => $period === 'month' ? $value : null,
                'current_week' => $now->format('o-\WW'),
                'current_month' => $now->format('Y-m'),
                'timezone' => self::TIMEZONE,
                'partial_period' => $next->gt($now),
                'partial_month' => $period === 'month' && $next->gt($now),
                'local_start' => $from->toIso8601String(),
                'local_last_day' => $next->subDay()->toDateString(),
                'local_cutoff' => $until->toIso8601String(),
                'tickets_opened' => $this->between($tickets, 'COALESCE(t.opened_at, t.created_at)', $start, $end)->count(),
                'diagnoses_recorded' => (int) $diagnosisCounts->sum(),
                'diagnosis_categories' => $categories,
                'factory' => $factory,
                'loss' => $loss,
            ];
        }, 1);
    }

    private function tickets(User $actor): Builder
    {
        $query = DB::table('support_tickets as t');
        if (! $actor->can('system.permissions.manage')) {
            $query->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('customers as customer')
                ->whereColumn('customer.id', 't.customer_id')->whereNotNull('customer.archived_at'));
        }
        // An unbound ticket is still a support record. A ticket with links must
        // have at least one link that is visible in the core workbench.
        return $query->where(fn (Builder $q) => $q
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('support_ticket_order_links as l')
                ->whereColumn('l.support_ticket_id', 't.id'))
            ->orWhere(fn (Builder $q) => $this->allowedOrder($q, $actor, null, 't.id')));
    }

    private function cases(string $table, User $actor, Builder $tickets): Builder
    {
        return $this->allowedOrder(DB::table($table.' as c')
            ->whereIn('c.support_ticket_id', (clone $tickets)->select('t.id')), $actor, 'c.order_id', 'c.support_ticket_id');
    }

    private function allowedOrder(Builder $outer, User $actor, ?string $orderColumn, string $ticketColumn): Builder
    {
        return $outer->whereExists(function (Builder $q) use ($actor, $orderColumn, $ticketColumn): void {
            $q->selectRaw('1')->from('support_ticket_order_links as l')->join('orders as o', 'o.id', '=', 'l.order_id')
                ->leftJoin('orders as root', 'root.id', '=', 'o.fulfillment_parent_id')
                ->whereColumn('l.support_ticket_id', $ticketColumn)->whereNull('o.deleted_at')
                ->where(fn (Builder $q) => $q
                    ->where(fn (Builder $q) => $q->whereNull('o.fulfillment_parent_id')->where('o.order_kind', 'customer'))
                    ->orWhere(fn (Builder $q) => $q->whereNotNull('o.fulfillment_parent_id')->whereNull('root.deleted_at')->where('root.order_kind', 'customer')));
            if ($orderColumn !== null) $q->whereColumn('l.order_id', $orderColumn);
            if (! $actor->can('system.permissions.manage')) $q->whereNull('o.archived_at')->whereNull('root.archived_at');
        });
    }

    private function between(Builder $query, string $column, string $start, string $end): Builder
    {
        return $query->whereRaw($column.' >= ? AND '.$column.' < ?', [$start, $end]);
    }
}
