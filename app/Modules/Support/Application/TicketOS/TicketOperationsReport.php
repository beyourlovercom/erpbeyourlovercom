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

    public function monthly(User $actor, string $month, bool $details = false, bool $cohort = false): array
    {
        $from = CarbonImmutable::createFromFormat('!Y-m', $month, self::TIMEZONE);
        return $this->period($actor, 'month', $month, $from, $from->addMonth(), $details, $cohort);
    }

    public static function weekStart(string $week): CarbonImmutable
    {
        return CarbonImmutable::create(2000, 1, 1, 0, 0, 0, self::TIMEZONE)
            ->setISODate((int) substr($week, 0, 4), (int) substr($week, 6, 2))->startOfDay();
    }

    public function weekly(User $actor, string $week, bool $details = false, bool $cohort = false): array
    {
        $from = self::weekStart($week);
        return $this->period($actor, 'week', $week, $from, $from->addWeek(), $details, $cohort);
    }

    private function period(User $actor, string $period, string $value, CarbonImmutable $from, CarbonImmutable $next, bool $details, bool $cohort): array
    {
        $now = CarbonImmutable::now(self::TIMEZONE);
        $until = $next->min($now);
        $start = $from->utc()->toDateTimeString();
        $end = $until->utc()->toDateTimeString();

        return DB::transaction(function () use ($actor, $period, $value, $start, $end, $now, $from, $next, $until, $details, $cohort): array {
            $tickets = $this->tickets($actor);
            $flow = $this->ticketFlow($actor, clone $tickets, $from, $until, $details, $cohort);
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
                ...$flow,
                'diagnoses_recorded' => (int) $diagnosisCounts->sum(),
                'diagnosis_categories' => $categories,
                'factory' => $factory,
                'loss' => $loss,
            ];
        }, 1);
    }


    /** One ticket in CSV, movement counters count actual state transitions, not emails. */
    private function ticketFlow(User $actor, Builder $tickets, CarbonImmutable $from, CarbonImmutable $until, bool $details, bool $cohort): array
    {
        $start = $from->utc()->toDateTimeString();
        $end = $until->utc()->toDateTimeString();
        $counts = ['tickets_opened'=>0,'tickets_carried'=>0,'tickets_completed'=>0,'tickets_reopened'=>0,'tickets_remaining'=>0,'tickets_history_unknown'=>0];
        $rows = []; $cohortRows = [];
        $terminal = static fn ($status) => in_array($status, ['resolved','closed'], true);
        $valid = static fn ($status) => in_array($status, ['open','waiting_customer','waiting_internal','resolved','closed'], true);
        $statusLabels = ['open'=>'待处理','waiting_customer'=>'等待客户','waiting_internal'=>'内部处理中','resolved'=>'已解决','closed'=>'已关闭'];
        $date = static fn ($stamp) => $stamp ? CarbonImmutable::parse($stamp,'UTC')->setTimezone(self::TIMEZONE)->format('Y-m-d H:i:s') : '';
        $tickets->whereRaw('COALESCE(t.opened_at, t.created_at) < ?', [$end])->select(['t.id','t.public_ticket_number','t.subject','t.source_provider','t.status','t.assigned_user_id','t.opened_at','t.created_at','t.resolved_at','t.closed_at','t.status_updated_at','t.last_activity_at'])->orderBy('t.id')->chunkById(250, function ($batch) use ($actor,$start,$end,$until,$details,$cohort,$terminal,$valid,$statusLabels,$date,&$counts,&$rows,&$cohortRows): void {
            $ids = $batch->pluck('id')->map(fn ($id)=>(string)$id)->all();
            $events = DB::table('audit_records')->where('entity_type', \App\Modules\Support\Infrastructure\Models\SupportTicket::class)
                ->where('action','support_ticket.status_changed')->whereIn('entity_id',$ids)->orderBy('created_at')->orderBy('id')
                ->get(['entity_id','before','after','created_at'])->groupBy('entity_id');
            foreach ($batch as $t) {
                $opened = $t->opened_at ?? $t->created_at;
                $new = $opened >= $start;
                $history = $events->get((string)$t->id, collect());
                $changes = [];
                $unknown = false;
                foreach ($history as $e) {
                    $before = json_decode($e->before ?? '{}',true)['status'] ?? null;
                    $after = json_decode($e->after ?? '{}',true)['status'] ?? null;
                    if (!$valid($before) || !$valid($after) || $e->created_at < $opened) { $unknown = true; continue; }
                    $changes[] = [$e->created_at,$before,$after];
                }
                // Legacy rows without audited transitions have only current facts.
                // Never synthesize a reopening or a historical waiting state.
                $completion = $t->resolved_at ?? $t->closed_at;
                if (!$changes) {
                    if ($terminal($t->status) && $completion && $completion >= $opened) {
                        $changes[] = [$completion,'open',$t->resolved_at ? 'resolved':'closed'];
                        if ($t->resolved_at && $t->closed_at && $t->closed_at >= $t->resolved_at) $changes[] = [$t->closed_at,'resolved','closed'];
                    } elseif ($terminal($t->status) || (!$valid($t->status))) {
                        $unknown = true;
                    } elseif ($t->status_updated_at && $t->status_updated_at >= $end) {
                        $unknown = true;
                    }
                }
                $state = $changes[0][1] ?? ($terminal($t->status) ? 'open' : $t->status);
                $atStart = $state;
                $closedAt = null;
                $closes = 0; $reopens = 0;
                foreach ($changes as [$when,$before,$after]) {
                    if ($when >= $end) break;
                    if ($state !== $before) $unknown = true;
                    if ($terminal($after) && !$terminal($before)) {
                        $closedAt = $when;
                        if ($when >= $start) ++$closes;
                    } elseif (!$terminal($after) && $terminal($before)) {
                        $closedAt = null;
                        if ($when >= $start) ++$reopens;
                    }
                    $state = $after;
                    if ($when < $start) $atStart = $state;
                }
                $carried = !$new && !$terminal($atStart);
                $remaining = !$terminal($state);
                // Current status cannot contradict the full recorded chain.
                if ($changes && end($changes)[2] !== $t->status) $unknown = true;
                if (!$new && !$carried && !$reopens && !$unknown) continue;
                if ($unknown) ++$counts['tickets_history_unknown'];
                // Unknown history is separately disclosed, not forced into a false balanced ledger.
                if ($new) ++$counts['tickets_opened'];
                if (!$unknown) {
                    if ($carried) ++$counts['tickets_carried'];
                    if ($remaining) ++$counts['tickets_remaining'];
                    $counts['tickets_completed'] += $closes;
                    $counts['tickets_reopened'] += $reopens;
                }
                if ($cohort) $cohortRows[(int)$t->id] = ['status'=>$unknown?'unknown':$state,'completed_at'=>$unknown?null:$closedAt];
                if (!$details) continue;
                $row = $this->ticketFields($actor, $t, $end, $until);
                $rows[] = [
                    ...$row, 'origin'=>$unknown ? ($new?'本期新增（状态历史待核）':'历史待核') : ($new?'本期新增':($carried?'期初结转':'本期重开')),
                    'opened'=>$date($opened), 'completed'=>$unknown?'':$date($closedAt),
                    'status'=>$unknown?'':($statusLabels[$state] ?? ''), 'reopened'=>$unknown?'':$reopens,'completed_events'=>$unknown?'':$closes,
                    'last_activity'=>$t->last_activity_at && $t->last_activity_at < $end ? $date($t->last_activity_at) : '',
                ];
            }
        }, 't.id','id');
        // New unknown rows are counted as creations; totals cannot be reconciled until historical evidence is complete.
        return [...$counts,'ticket_rows'=>$rows,...($cohort?['ticket_cohort'=>$cohortRows]:[])];
    }

    private function ticketFields(User $actor, object $t, string $end, CarbonImmutable $until): array
    {
        $join = static fn ($values) => implode('；', collect($values)->filter(fn ($v)=>$v !== null && $v !== '')->unique()->values()->all());
        $links = $this->allowedOrder(DB::table('support_ticket_order_links as link')->join('orders as order_row','order_row.id','=','link.order_id')
            ->where('link.support_ticket_id',$t->id)->where(fn ($q)=>$q->whereNull('link.created_at')->orWhere('link.created_at','<',$end)),
            $actor,'link.order_id','link.support_ticket_id')->get(['order_row.id','order_row.external_order_number']);
        $orderIds = $links->pluck('id')->all();
        $diagnoses = DB::table('support_ticket_diagnoses as d')->leftJoin('order_items as i','i.id','=','d.order_item_id')
            ->where('d.support_ticket_id',$t->id)->where('d.created_at','<',$end)
            ->where(fn ($q)=>$q->whereNull('d.order_item_id')->orWhereIn('i.order_id',$orderIds))
            ->get(['d.symptom','d.root_cause','d.verified_defective_units','i.sku']);
        $fact = Schema::hasTable('support_ticket_factory_cases') ? DB::table('support_ticket_factory_cases')->where('support_ticket_id',$t->id)
            ->whereIn('order_id',$orderIds)->where('created_at','<',$end)->get(['sku','issue_reason','replacement_quantity']) : collect();
        $loss = $actor->can('logistics.view') && Schema::hasTable('ticket_os_lost_parcels') ? DB::table('ticket_os_lost_parcels as c')
            ->leftJoin('warehouses as w','w.id','=','c.warehouse_id')->where('c.support_ticket_id',$t->id)->whereIn('c.order_id',$orderIds)
            ->where('c.created_at','<',$end)->get(['c.tracking_number','c.completed_at','w.name']) : collect();
        $inbound = $outbound = '';
        $timeline = app(\App\Modules\Support\Application\SupportMailTimeline::class);
        if ($timeline->viewableTicketIds($actor, [(int)$t->id])) {
            $mailbox = \App\Modules\Identity\Application\SupportTriageAccess::mailbox();
            $mail = DB::table('mail_business_links as l')->join('support_mail_index as m','m.id','=','l.message')
                ->where('l.mailbox',$mailbox)->where('l.object_type','support_ticket')->where('l.object_id',$t->id)
                ->whereNull('l.removed_at')->where('l.linked_at','<',$end)->where('m.direction','inbox')->where('m.received_at','<',$until->timestamp);
            $inbound = (clone $mail)->distinct()->count('m.id');
            if (app(\App\Modules\Support\Application\SupportReplyReceipts::class)->enabledFor($actor,$mailbox)) {
                $outbound = $mail->join('support_reply_receipts as r',function($q){
                    $q->on('r.mailbox','=','l.mailbox')->on('r.source_message_id','=','m.id');
                })->where('r.actor_id',$actor->id)->where('r.accepted_at','<',$until->timestamp)
                    ->whereColumn('r.accepted_at','>=','m.received_at')->distinct()->count('r.job_id');
            }
        }
        return [
            'number'=>$t->public_ticket_number !== null ? '#'.$t->public_ticket_number : 'TKT-'.str_pad((string)$t->id,8,'0',STR_PAD_LEFT),
            'subject'=>$t->subject,'type'=>$orderIds?'订单工单':($t->source_provider === 'erp-internal-bootstrap'?'内部工单':'未关联订单'),'orders'=>$join($links->pluck('external_order_number')),
            'sku'=>$join($diagnoses->pluck('sku')->concat($fact->pluck('sku'))->concat(DB::table('order_items')->whereIn('order_id',$orderIds)->pluck('sku'))),
            'assignee'=>$t->assigned_user_id ? DB::table('users')->where('id',$t->assigned_user_id)->value('name') : '',
            'inbound'=>$inbound,'outbound'=>$outbound,'location'=>$join($loss->pluck('name')->concat($fact->isNotEmpty()?['工厂']:[])),
            'tracking'=>$join($loss->pluck('tracking_number')),
            'quantity'=>$diagnoses->contains(fn($d)=>$d->verified_defective_units !== null) ? (int)$diagnoses->sum('verified_defective_units') : '',
            'compensation'=>$join($loss->map(fn($l)=>$l->completed_at && $l->completed_at < $end ? '已完结':'未完结')),
            'reason'=>$join($diagnoses->map(fn($d)=>$d->root_cause ?: $d->symptom)->concat($fact->pluck('issue_reason'))),
            'next'=>'',
        ];
    }


    /** Current authorized, read-only overview; period membership comes from the same audited movement ledger. */
    public function overview(User $actor, array $filters, ?array $cohort = null, ?string $cutoff = null): array
    {
        $scope = $this->tickets($actor);
        $assignees = DB::table('users as u')->whereIn('u.id',(clone $scope)->whereNotNull('t.assigned_user_id')->select('t.assigned_user_id'))
            ->orderBy('u.name')->get(['u.id','u.name']);
        $query = clone $scope;
        if ($cohort !== null) $query->whereIntegerInRaw('t.id',array_keys($cohort));
        if (filled($filters['q'] ?? null)) {
            $search = trim($filters['q']);
            $query->where(fn (Builder $q)=>$q->where('t.subject','like','%'.$search.'%')
                ->orWhere('t.public_ticket_number','like','%'.ltrim($search,'#').'%')
                ->orWhere(fn(Builder $q)=>$this->allowedOrder($q,$actor,null,'t.id',$search))
                ->orWhere(fn(Builder $q)=>preg_match('/^TKT-(\d+)$/D',$search,$m)?$q->whereNull('t.public_ticket_number')->where('t.id',(int)$m[1]):$q->whereRaw('1=0')));
        }
        if (filled($filters['order_q'] ?? null)) $this->allowedOrder($query,$actor,null,'t.id',trim($filters['order_q']));
        if (filled($filters['assignee'] ?? null)) $query->where('t.assigned_user_id',$filters['assignee']);
        $type=$filters['type']??null;
        if ($type==='order') $this->allowedOrder($query,$actor,null,'t.id');
        elseif ($type==='internal') $query->where('t.source_provider','erp-internal-bootstrap')
            ->whereNotExists(fn(Builder $q)=>$q->selectRaw('1')->from('support_ticket_order_links as l')->whereColumn('l.support_ticket_id','t.id'));
        elseif ($type==='unbound') $query->where(fn(Builder $q)=>$q->whereNull('t.source_provider')->orWhere('t.source_provider','!=','erp-internal-bootstrap'))
            ->whereNotExists(fn(Builder $q)=>$q->selectRaw('1')->from('support_ticket_order_links as l')->whereColumn('l.support_ticket_id','t.id'));
        if (filled($filters['status']??null)) {
            $status=$filters['status'];
            if ($cohort!==null) $query->whereIntegerInRaw('t.id',array_keys(array_filter($cohort,fn($c)=>$c['status']===$status)));
            else $query->where('t.status',$status);
        }
        if ($cohort===null) $counts=(clone $query)->selectRaw('t.status, count(*) as total')->groupBy('t.status')->pluck('total','status')->all();
        else {
            $counts=[];
            foreach((clone $query)->pluck('t.id') as $id){$state=$cohort[$id]['status'];$counts[$state]=($counts[$state]??0)+1;}
        }
        $page=$query->orderByDesc('t.id')->paginate((int)($filters['per_page']??20),
            ['t.id','t.public_ticket_number','t.subject','t.source_provider','t.status','t.assigned_user_id','t.opened_at','t.created_at','t.last_activity_at'])->withQueryString();
        $ids=$page->getCollection()->pluck('id')->all();
        $link=$this->allowedOrder(DB::table('support_ticket_order_links as link')->join('orders as o','o.id','=','link.order_id')
            ->whereIn('link.support_ticket_id',$ids),$actor,'link.order_id','link.support_ticket_id');
        $orders=$link->get(['link.support_ticket_id','o.external_order_number'])->groupBy('support_ticket_id');
        $diagnosis=DB::table('support_ticket_diagnoses as d')->leftJoin('order_items as i','i.id','=','d.order_item_id')
            ->whereIn('d.support_ticket_id',$ids)->where(fn(Builder $q)=>$q->whereNull('d.order_item_id')
                ->orWhere(fn(Builder $q)=>$this->allowedOrder($q,$actor,'i.order_id','d.support_ticket_id')));
        if($cutoff) $diagnosis->where('d.created_at','<',$cutoff);
        $diagnoses=$diagnosis->orderByDesc('d.id')->get(['d.support_ticket_id','d.root_cause','d.symptom'])->groupBy('support_ticket_id');
        $names=$assignees->keyBy('id');
        $date=static fn($stamp)=>$stamp?CarbonImmutable::parse($stamp,'UTC')->setTimezone(self::TIMEZONE)->format('Y-m-d H:i:s'):null;
        $page->through(function($t)use($cohort,$cutoff,$orders,$diagnoses,$names,$date){
            $orderRows=$orders->get($t->id,collect());
            $reason=$diagnoses->get($t->id,collect())->map(fn($d)=>$d->root_cause?:$d->symptom)->filter()->unique()->take(3)->implode('；');
            return ['id'=>(int)$t->id,'number'=>$t->public_ticket_number!==null?'#'.$t->public_ticket_number:'TKT-'.str_pad((string)$t->id,8,'0',STR_PAD_LEFT),
                'subject'=>$t->subject,'order_number'=>$orderRows->pluck('external_order_number')->filter()->unique()->implode('；'),
                'type'=>$orderRows->isNotEmpty()?'order':($t->source_provider==='erp-internal-bootstrap'?'internal':'unbound'),
                'assignee'=>$names->get($t->assigned_user_id)?->name,'status'=>$cohort[$t->id]['status']??$t->status,
                'opened_at'=>$date($t->opened_at??$t->created_at),
                'last_activity_at'=>$t->last_activity_at && (!$cutoff || $t->last_activity_at<$cutoff)?$date($t->last_activity_at):null,
                'reason'=>$reason];
        });
        return ['tickets'=>$page,'counts'=>$counts,'assignees'=>$assignees,'filters'=>$filters];
    }

    public function visibleTicket(User $actor,int $id): bool
    {
        return $this->tickets($actor)->where('t.id',$id)->exists();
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

    private function allowedOrder(Builder $outer, User $actor, ?string $orderColumn, string $ticketColumn, ?string $search = null): Builder
    {
        return $outer->whereExists(function (Builder $q) use ($actor, $orderColumn, $ticketColumn, $search): void {
            $q->selectRaw('1')->from('support_ticket_order_links as l')->join('orders as o', 'o.id', '=', 'l.order_id')
                ->leftJoin('orders as root', 'root.id', '=', 'o.fulfillment_parent_id')
                ->whereColumn('l.support_ticket_id', $ticketColumn)->whereNull('o.deleted_at')
                ->where(fn (Builder $q) => $q
                    ->where(fn (Builder $q) => $q->whereNull('o.fulfillment_parent_id')->where('o.order_kind', 'customer'))
                    ->orWhere(fn (Builder $q) => $q->whereNotNull('o.fulfillment_parent_id')->whereNull('root.deleted_at')->where('root.order_kind', 'customer')));
            if ($search !== null) $q->where(fn(Builder $q)=>$q->where('o.external_order_number','like','%'.$search.'%')->orWhere('o.erp_order_id','like','%'.$search.'%'));
            if ($orderColumn !== null) $q->whereColumn('l.order_id', $orderColumn);
            if (! $actor->can('system.permissions.manage')) $q->whereNull('o.archived_at')->whereNull('root.archived_at');
        });
    }

    private function between(Builder $query, string $column, string $start, string $end): Builder
    {
        return $query->whereRaw($column.' >= ? AND '.$column.' < ?', [$start, $end]);
    }
}
