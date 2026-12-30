<?php
namespace App\Modules\Identity\Experience\Controllers;

use App\Modules\Identity\Application\SupportTriageAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Orders\Application\MailOrderLinks;
use App\Modules\Support\Application\SupportMailTicketLinks;
use App\Modules\Support\Application\SupportMailManualTicket;
use App\Modules\Support\Experience\Controllers\CustomerSupportTicketController;
use Illuminate\Validation\Rule;
use App\Modules\Support\Application\SupportMailTimeline;
use App\Modules\Support\Application\SupportMailThreadProjection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SupportMailTriageController
{
    private function mailbox(): string
    {
        $id = SupportTriageAccess::mailbox();
        abort_if($id === null, 404);
        return $id;
    }

    public function ingest(Request $request)
    {
        $this->mailbox();
        $key = (string) config('support_triage.push_key');
        abort_unless(strlen($key) >= 32 && hash_equals($key, (string) $request->bearerToken()), 403);
        abort_if(strlen($request->getContent()) > 65000, 413);
        $payload = $request->validate([
            'rows' => 'required|array|min:1|max:50',
            'rows.*' => 'required|array:id,received_at,direction,subject',
            'rows.*.id' => ['required','string','distinct','regex:/^[a-f0-9]{32}$/D'],
            'rows.*.received_at' => 'required|integer|min:0|max:253402300799',
            'rows.*.direction' => 'required|in:inbox,sent',
            'rows.*.subject' => 'present|nullable|string|max:240',
        ]);
        $rows = array_map(fn ($row) => [
            'id' => $row['id'], 'received_at' => (int) $row['received_at'],
            'direction' => $row['direction'], 'subject' => $row['subject'] ?? '',
        ], $payload['rows']);
        // Support ERP closure projects incoming mail only. Sent mail stays in Exmail.
        abort_unless(collect($rows)->every(fn (array $row): bool => $row['direction'] === 'inbox'), 403);
        $pilot = (string) config('support_triage.pilot_subject');
        if ($pilot !== '') {
            abort_unless(count($rows) === 1 && $rows[0]['direction'] === 'inbox'
                && hash_equals($pilot, $rows[0]['subject']), 403);
        }
        // Replays never rewrite projected fields, revisions, or links.
        DB::transaction(fn () => DB::table('support_mail_index')->insertOrIgnore($rows));
        return response()->json(['accepted' => array_column($rows, 'id')])->header('Cache-Control', 'private, no-store');
    }

    public function threads(Request $request, SupportMailThreadProjection $projection)
    {
        $this->mailbox();
        abort_unless($projection->enabled(), 404);
        $key = (string)config('support_triage.push_key');
        abort_unless(strlen($key) >= 32 && hash_equals($key,(string)$request->bearerToken()), 403);
        abort_unless((string)config('support_triage.pilot_subject') === '', 403);
        abort_if(strlen($request->getContent()) > 18000, 413);
        abort_unless($request->isJson() && array_diff(array_keys($request->all()),['version','rows']) === [], 422);
        $payload=$request->validate([
            'version'=>'required|integer|in:2',
            'rows'=>'required|array|min:1|max:50',
            'rows.*'=>'required|array:id,parent_id,sender_verified',
            'rows.*.id'=>['required','string','distinct','regex:/^[a-f0-9]{32}$/D'],
            'rows.*.parent_id'=>['present','nullable','string','regex:/^[a-f0-9]{32}$/D'],
            'rows.*.sender_verified'=>'required|boolean',
        ]);
        foreach ($payload['rows'] as $row) {
            abort_unless($row['sender_verified'] === false && $row['parent_id'] !== $row['id'], 422);
        }
        return response()->json($projection->accept($payload['rows']))->header('Cache-Control','private, no-store');
    }

    private function vita(Request $request): User
    {
        $this->mailbox();
        $user = $request->user();
        abort_unless($user instanceof User && SupportTriageAccess::allows($user), 403);
        return $user;
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $canSwitch = SupportTriageAccess::canSwitch($user);
        $canLink = SupportTriageAccess::allows($user);
        abort_unless($canLink || $canSwitch, 403);
        $unread = $request->query('view') === 'unread';
        $all = $unread || $request->query('view') === 'all';
        $mailbox = $this->mailbox();
        $ticketLinksEnabled = app(SupportMailTimeline::class)->availableTo($user);
        $suggestionsEnabled = $ticketLinksEnabled && app(SupportMailThreadProjection::class)->enabled();
        $query = DB::table('support_mail_index');
        if ($unread) {
            $query->where('direction','inbox')->whereNotExists(fn ($marks) => $marks->selectRaw('1')->from('mail_center_read_marks')->where('mailbox',$mailbox)->whereColumn('message','support_mail_index.id'));
        }
        if (!$all) {
            $query->whereNotExists(fn ($links) => $links->selectRaw('1')->from('mail_business_links')
                ->whereColumn('message', 'support_mail_index.id')->where('mailbox', $mailbox)
                ->whereIn('object_type', $ticketLinksEnabled ? ['support_ticket'] : ['order', 'support_ticket'])->whereNull('removed_at'));
        }
        $index = $query->orderByDesc('received_at')->orderByDesc('id')->paginate(30)->withQueryString();
        $stages = $ticketLinksEnabled
            ? DB::table('mail_business_links')->where('mailbox', $mailbox)->whereNull('removed_at')
                ->whereIn('message', $index->getCollection()->pluck('id'))->whereIn('object_type', ['order', 'support_ticket'])
                ->distinct()->get(['message', 'object_type'])->groupBy('message')
            : collect();
        $readMap = app(\App\Modules\Identity\Application\MailCenterReadState::class)->readMap($mailbox,$index->getCollection()->pluck('id')->all());
        $unreadUrl = app(\App\Modules\Identity\Application\MailCenterSettingsGateway::class)->workspaceEnabled($user,$mailbox) ? '/mail/workspace/'.$mailbox.'?view=unread' : '/exmail/support-triage?view=unread';
        $messages = $index->through(static function ($row) use ($ticketLinksEnabled, $stages, $readMap) {
            $mail = ['id' => $row->id, 'subject' => $row->subject, 'receivedAt' => (int) $row->received_at, 'direction' => $row->direction, 'unread' => $row->direction === 'inbox' && !isset($readMap[$row->id])];
            if ($ticketLinksEnabled) {
                $types = $stages->get($row->id, collect())->pluck('object_type');
                $mail['associationStage'] = $types->contains('support_ticket') ? 'ticket_linked' : ($types->contains('order') ? 'order_only' : 'unassigned');
            }
            return $mail;
        });
        return \Inertia\Inertia::render('Identity/Account/SupportTriage', compact(
            'messages', 'all', 'unread', 'unreadUrl', 'canSwitch', 'canLink', 'ticketLinksEnabled', 'suggestionsEnabled',
        ))->toResponse($request)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'same-origin');
    }

    public function order(Request $request, string $message, MailOrderLinks $orders)
    {
        return $this->associate($request, $message, 'orders',
            fn ($actor, $mailbox, $input) => $orders->run($actor, $mailbox, $message, $input, true));
    }

    public function ticket(Request $request, string $message, SupportMailTicketLinks $tickets)
    {
        if ($request->input('op') === 'preview') {
            $actor=$this->vita($request);
            $input=$request->validate(['ticket_id'=>'required|integer|min:1']);
            $data=app(\App\Modules\Support\Application\SupportMailTicketPreview::class)->detail($actor,$this->mailbox(),$message,(int)$input['ticket_id']);
            return response()->json($data)->header('Cache-Control','private, no-store');
        }
        if (in_array($request->input('op'), ['search_orders','create_ticket'], true)) {
            $actor=$this->vita($request);
            $service=app(SupportMailManualTicket::class);
            $mailbox=$this->mailbox();
            if ($request->input('op')==='search_orders') {
                $input=$request->validate(['query'=>'required|string|max:100']);
                $data=$service->search($actor,$mailbox,$message,$input['query']);
            } else {
                $input=$request->validate([
                    'revision'=>'required|integer|min:0','order_id'=>'nullable|integer|min:1',
                    'order_number'=>'nullable|string|max:100','without_order'=>'sometimes|boolean',
                    'subject'=>'required|string|max:120',
                    'issue'=>['required',Rule::in(array_keys(SupportMailManualTicket::ISSUES))],
                    'priority'=>['required',Rule::in(CustomerSupportTicketController::PRIORITIES)],
                    'note'=>'nullable|string|max:4000','allow_existing'=>'required|boolean',
                    'customer_id'=>'prohibited',
                ]);
                $without = (bool)($input['without_order'] ?? false);
                abort_if($without ? (!empty($input['order_id']) || !empty($input['order_number'])) : (empty($input['order_id']) || empty($input['order_number'])),422,'请确认所选订单或明确选择暂不关联。');
                $data=$service->create($actor,$mailbox,$message,$input);
            }
            return response()->json($data)->header('Cache-Control','private, no-store');
        }
        return $this->associate($request, $message, 'tickets',
            fn ($actor, $mailbox, $input) => $tickets->run($actor, $mailbox, $message, $input));
    }

    private function associate(Request $request, string $message, string $field, callable $link)
    {
        $actor = $this->vita($request);
        $input = $request->validate([
            'op' => 'required|in:list,search,add,remove'.($field === 'tickets' ? ',replace,confirm_candidate' : ''),
            'query' => 'required_if:op,search,replace,confirm_candidate|string|max:100',
            'ids' => 'required_if:op,add,remove,replace,confirm_candidate|array|min:1|max:20',
            'ids.*' => 'required|integer|distinct|min:1',
            'revision' => 'required_if:op,add,remove,replace,confirm_candidate|integer|min:0',
        ]);
        $result = DB::transaction(function () use ($actor, $input, $message, $field, $link) {
            $query = DB::table('support_mail_index')->where('id', $message);
            $change = in_array($input['op'], ['add', 'remove', 'replace', 'confirm_candidate'], true);
            // List/search have no writes. Keep the same transactional snapshot,
            // but do not demand a write lock (MySQL read-only rejects FOR UPDATE).
            // Mutations retain the exact original lock and revision fence.
            $row = $change ? (clone $query)->lockForUpdate()->first() : (clone $query)->first();
            abort_unless($row, 404);
            $rev = (int) $row->revision;
            abort_if($change && (int) $input['revision'] !== $rev, 409, '邮件关联已变更，请刷新。');
            $mailbox = $this->mailbox();
            if ($input['op'] === 'confirm_candidate') {
                abort_unless($field === 'tickets' && $actor->hasPermission('customers.operate'), 403);
                $suggestion=app(SupportMailThreadProjection::class)->suggestionsFor($actor,$mailbox,$message,true);
                abort_unless($suggestion && count($input['ids']) === 1 && $suggestion['orderNumber'] === $input['query']
                    && in_array((int)$input['ids'][0],array_column($suggestion['candidates'],'id'),true),
                    409,'候选工单已变化，请刷新核对。');
                $input['op']='add';
                $input['candidate_only']=true;
            }
            $result = $link($actor, $mailbox, $input);
            if ($change) {
                $query->update(['revision' => ++$rev]);
            }
            $payload=[$field=>$result,'revision'=>$rev];
            if ($field === 'tickets') {
                $manualEnabled=app(SupportMailTimeline::class)->availableTo($actor) && $actor->hasPermission('customers.operate');
                $payload['manualLinksEnabled']=$manualEnabled;
                $payload['manualCreateEnabled']=SupportMailManualTicket::allowed($actor,$mailbox);
                if ($input['op'] === 'list') $payload['boundOrders']=app(SupportMailManualTicket::class)->boundOrders($actor,$mailbox,$message);
                $enabled=app(SupportMailThreadProjection::class)->enabled() && app(SupportMailTimeline::class)->availableTo($actor);
                $payload['suggestionsEnabled']=$enabled;
                $payload['canManageTickets']=$enabled && $actor->hasPermission('customers.operate');
                if ($input['op'] === 'list' && $enabled) {
                    $payload['suggestion']=app(SupportMailThreadProjection::class)->suggestionsFor($actor,$mailbox,$message);
                }
            }
            return $payload;
        });
        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}
