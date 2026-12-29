<?php

namespace App\Modules\Identity\Experience\Controllers;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Application\ExmailDirectory;
use App\Modules\Identity\Application\MailCenterSettingsGateway;
use App\Modules\Identity\Application\MailCenterReadState;
use App\Modules\Identity\Application\MailCenterHotCache;
use App\Modules\Identity\Application\MailCenterStatus;
use App\Modules\Identity\Application\SupportTriageAccess;
use App\Modules\Identity\Application\VitaSupportOutbox;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

final class MailboxWorkspaceController
{
    public function __construct(private readonly MailCenterSettingsGateway $gateway, private readonly VitaSupportOutbox $vitaOutbox) {}
    public function home(Request $request): Response
    {
        $user = $this->internalUser($request);
        if ($request->path() === 'mail' && !$request->has('view') && \App\Modules\Identity\Application\MailNativeSession::origin() && \App\Modules\Identity\Application\MailNativeSession::permits($user)) {
            return app(MailNativeGatewayController::class)->launch($request);
        }
        $canSwitch = SupportTriageAccess::canSwitch($user);
        $directory = $request->query('view') === 'mailboxes';
        abort_if($directory && ! $canSwitch, 403);
        if (! $directory && SupportTriageAccess::allows($user)) {
            if ($this->gateway->supportWorkspaceEnabled($user)) {
                [, $rows] = $this->directoryRows($user);
                $support = collect($rows)->first(fn ($row) => $row['id'] === SupportTriageAccess::mailbox()
                    && $row['enabled'] && strcasecmp($row['address'], 'support@beyourlover.com') === 0);
                if ($support) return redirect()->route('mail.workspace.show', ['mailbox' => $support['id']])
                    ->header('Cache-Control', 'no-store, private');
            }
            return redirect('/exmail/support-triage')->header('Cache-Control', 'no-store, private');
        }
        if (! $directory && GretaAndyReadController::allows($user)) {
            return redirect()->route('mail.greta.andy-read')->header('Cache-Control','no-store, private');
        }
        // The live alias overlay remains optional and must decide authorization itself.
        if (! $directory && Route::has('mail.exmail.andy-trial')
            && class_exists(GretaAliasController::class) && app(GretaAliasController::class)->canOpen($request)) {
            return redirect()->route('mail.exmail.andy-trial', ['entry'=>'greta'])->header('Cache-Control', 'no-store, private');
        }
        [$state, $rows] = $this->directoryRows($user);
        if (! $directory && ! $canSwitch && count($rows) === 1) {
            return redirect()->route('mail.workspace.show', ['mailbox'=>$rows[0]['id']])
                ->header('Cache-Control', 'no-store, private');
        }
        $support = $canSwitch && SupportTriageAccess::mailbox() !== null
            && ! collect($rows)->contains(fn ($row) => $row['id'] === SupportTriageAccess::mailbox());
        $mailboxes = array_map(fn ($row) => array_intersect_key($row, array_flip(['id','address'])), $rows);
        $entries = ExmailDirectory::project($rows, $canSwitch, $support);

        return \Inertia\Inertia::render('Identity/Account/MailWorkspaceHome', compact('state', 'mailboxes', 'canSwitch', 'support', 'entries'))
            ->toResponse($request)->header('Cache-Control', 'no-store, private');
    }

    public function entry(Request $request, string $entry): Response
    {
        $user = $this->internalUser($request);
        abort_unless(SupportTriageAccess::canSwitch($user), 403);
        [, $rows] = $this->directoryRows($user);
        $prefersIndex = SupportTriageAccess::mailbox() !== null
            && ! collect($rows)->contains(fn ($row) => $row['id'] === SupportTriageAccess::mailbox());
        $entries = ExmailDirectory::project($rows, true, $prefersIndex);
        $card = collect($entries)->firstWhere('key', $entry);
        abort_unless($card, 404);
        if ($card['status'] !== 'unavailable') {
            return redirect($card['url'])->header('Cache-Control', 'no-store, private');
        }
        $placeholder = array_intersect_key($card, array_flip(['key','name','address','description','sourceLabel','status']));
        return \Inertia\Inertia::render('Identity/Account/ExmailPlaceholder', ['placeholder'=>$placeholder, 'canSwitch'=>true])
            ->toResponse($request)->header('Cache-Control', 'no-store, private');
    }

    /** Native mail reader reuses the exact existing per-actor mailbox directory. */
    public function nativeDirectoryRows(User $user, ?string $onlyMailbox = null, bool $allowBusyPartial = false): array
    {
        return $this->directoryRows($user, true, $onlyMailbox, $allowBusyPartial);
    }

    private function directoryRows(User $user, bool $strict = false, ?string $onlyMailbox = null, bool $allowBusyPartial = false): array
    {
        $regular = $onlyMailbox === null ? $this->gateway->workspaceEnabled($user)
            : ($onlyMailbox === SupportTriageAccess::mailbox()
                ? $this->gateway->supportWorkspaceEnabled($user, $onlyMailbox)
                : $this->gateway->workspaceEnabled($user, $onlyMailbox));
        $support = $onlyMailbox === null ? $this->gateway->adminSupportWorkspaceEnabled($user)
            : $this->gateway->adminSupportWorkspaceEnabled($user, $onlyMailbox);
        if (! $regular && ! $support) return ['unavailable', []];

        $result = $regular ? $this->gateway->call($user, 'GET', '/v1/settings') : ['status'=>503, 'data'=>[]];
        $supportResult = $support
            ? $this->gateway->call($user, 'GET', '/v1/settings', [], SupportTriageAccess::mailbox())
            : ['status'=>503, 'data'=>[]];
        // Native must not silently project half a known configured directory as a
        // successful empty/partial mailbox set when one required service is offline.
        $busyPartial = $allowBusyPartial && $onlyMailbox === null && $regular && $support
            && $result['status'] === 200 && $supportResult['status'] === 503
            && ($supportResult['data']['error'] ?? null) === 'archive_busy';
        if ($strict && ! $busyPartial && (($regular && $result['status'] !== 200) || ($support && $supportResult['status'] !== 200))) return ['offline', []];
        if ($busyPartial) {
            // Only the independently verified generic rows remain authoritative.
            // An archive_busy response never supplies a readable Support account.
            $result['data']['mailboxes'] = array_values(array_filter($result['data']['mailboxes'] ?? [],
                fn ($row) => is_array($row) && ($row['id'] ?? null) !== SupportTriageAccess::mailbox()));
            $supportResult['data'] = [];
        }
        if ($result['status'] !== 200 && $supportResult['status'] !== 200) return ['offline', []];

        $supportRows = collect($supportResult['data']['mailboxes'] ?? [])->filter(fn ($row) => is_array($row)
            && ($row['id'] ?? null) === SupportTriageAccess::mailbox()
            && ($row['enabled'] ?? false) === true
            && strcasecmp((string) ($row['address'] ?? ''), 'support@beyourlover.com') === 0);
        $rows = collect($result['data']['mailboxes'] ?? [])->concat($supportRows)
            ->filter(fn ($row) => is_array($row) && ($row['read'] ?? false) === true
                && is_string($row['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $row['id'])
                && ($onlyMailbox === null || $row['id'] === $onlyMailbox)
                && $this->gateway->workspaceEnabled($user, $row['id']))
            ->unique('id')->map(fn ($row) => [
                'id'=>$row['id'], 'address'=>(string) ($row['address'] ?? ''),
                'enabled'=>($row['enabled'] ?? false) === true,
                'legacy_send'=>($row['send']??false)===true && $row['id']!==SupportTriageAccess::mailbox(),
                // Preserve the exact existing manual synchronization eligibility.
                'sync_folders'=> $row['id'] === SupportTriageAccess::mailbox()
                    ? ($this->gateway->supportWorkspaceEnabled($user,$row['id']) && ($result['data']['support_sync']??false)===true ? ['inbox'] : [])
                    : ($this->gateway->workspaceEnabled($user,$row['id']) ? ['inbox','sent'] : []),
                'authenticated'=>($row['auth_state'] ?? null) === 'passed'
                    && ($row['auth_imap'] ?? false) === true && ($row['auth_smtp'] ?? false) === true,
            ])->values()->all();
        return [$busyPartial ? 'support_archive_busy' : 'ready', $rows];
    }

    public function index(Request $request, string $mailbox): \Symfony\Component\HttpFoundation\Response
    {
        $this->actor($request);
        $result = $this->gateway->call($request->user(), 'GET', '/v1/settings', [], $mailbox);
        abort_unless($result['status'] === 200, 503);
        $row = collect($result['data']['mailboxes'] ?? [])->firstWhere('id', $mailbox);
        abort_unless(($row['read'] ?? false) === true, 403);
        if ($this->gateway->supportWorkspaceEnabled($request->user(), $mailbox)
            || $this->gateway->adminSupportWorkspaceEnabled($request->user(), $mailbox)) {
            abort_unless(($row['enabled'] ?? false) === true
                && strcasecmp((string) ($row['address'] ?? ''), 'support@beyourlover.com') === 0, 403);
            // Never send this assignee's mail as Support/Andy; Vita's validated sender path is a separate gate.
            $row['send'] = $this->vitaOutbox->live($request->user(), $mailbox);
            if ($row['send']) {
                $row['send_address'] = VitaSupportOutbox::ADDRESS;
            }
            $row['manage'] = false;
            $row['support_readonly'] = true;
            $row['support_sync'] = $this->gateway->supportWorkspaceEnabled($request->user(), $mailbox)
                && ($result['data']['support_sync'] ?? false) === true;
        }
        $source=$request->query('message');
        if(config('mail-native.business_enabled')===true&&$request->query('view')!=='legacy'&&is_string($source)
            &&preg_match('/^[a-f0-9]{32}$/D',$source)
            && \App\Modules\Identity\Application\MailNativeSession::origin()
            && \App\Modules\Identity\Application\MailNativeSession::permits($request->user())){
            return app(MailNativeGatewayController::class)->launch($request,$mailbox.'~'.$source.'~inbox');
        }
        return \Inertia\Inertia::render('Identity/Account/MailWorkspace', [
            'account' => array_intersect_key($row, array_flip(['id','address','manage','send','sync_days','enabled','support_readonly','support_sync','send_address'])),
            'canOrders' => $request->user()->can('orders.view'),
            'signatureEnabled' => true,
            'inlineImagesEnabled' => config('byl_mail_center.inline_images_enabled') === true && empty($row['send_address']),
            'conversationEnabled' => config('byl_mail_center.conversation_enabled') === true,
            'customerCommunicationEnabled' => config('byl_mail_center.customer_communication_enabled')===true && config('byl_mail_center.conversation_enabled')===true,
            'readOnlySupport' => $mailbox === SupportTriageAccess::mailbox() && !SupportTriageAccess::allows($request->user()),
            'statusIconsEnabled' => app(MailCenterStatus::class)->enabled($request->user(),$mailbox),
            'initialFolder' => $request->query('view') === 'unread' ? 'unread' : 'inbox',
            'initialMessage' => is_string($request->query('message')) && preg_match('/^[a-f0-9]{32}$/D', $request->query('message')) ? $request->query('message') : null,
            'canSwitch' => SupportTriageAccess::canSwitch($request->user()),
            'canLinkTickets' => $mailbox === SupportTriageAccess::mailbox()
                && SupportTriageAccess::allows($request->user())
                && $request->user()->hasPermission('customers.operate')
                && app(\App\Modules\Support\Application\SupportMailTimeline::class)->availableTo($request->user()),
            'canSuggestTickets' => $mailbox === SupportTriageAccess::mailbox()
                && app(\App\Modules\Support\Application\SupportMailThreadProjection::class)->enabled()
                && app(\App\Modules\Support\Application\SupportMailTimeline::class)->availableTo($request->user()),
            'canOpenSupportAllMail' => $mailbox === SupportTriageAccess::mailbox()
                && (SupportTriageAccess::allows($request->user()) || SupportTriageAccess::canSwitch($request->user())),
        ])->toResponse($request)->header('Cache-Control', 'no-store, private');
    }

    public function tags(Request $request, string $mailbox): JsonResponse
    {
        $data = $request->isMethod('POST') ? $request->only(['op','name','color','id','mid','ids','page','tag','limit','query','sort']) : [];
        if (($data['op'] ?? null) === 'view' && array_key_exists('query', $data)) $data['query'] ??= '';
        return $this->respond($this->call($request, $mailbox, $request->method(), 'tags', $data));
    }

    public function orders(Request $request, string $mailbox, string $message, \App\Modules\Orders\Application\MailOrderLinks $links): JsonResponse
    {
        $actor = $this->actor($request);
        abort_unless($actor->can('orders.view'), 403);
        $input = $request->validate([
            'op' => 'required|in:list,search,add,remove,recommend',
            'query' => 'required_if:op,search|string|max:100',
            'ids' => 'required_if:op,add,remove|array|min:1|max:20',
            'ids.*' => 'required|integer|distinct|min:1',
        ]);
        $read = $this->call($request, $mailbox, 'GET', 'messages/'.$message);
        if ($read['status'] !== 200) return $this->respond($read);
        return $this->respond(['status'=>200, 'data'=>['orders'=>$links->run($actor,$mailbox,$message,$input,false,($input['op']==='recommend' ? $read['data'] : null))]]);
    }


    private function internalUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->is_active && ! DealerAccountAccess::external($user), 403);
        return $user;
    }

    private function actor(Request $request): User
    {
        $user = $this->internalUser($request);
        abort_unless($this->gateway->workspaceEnabled($user, $request->route('mailbox')), 409, '邮件工作台尚未启用');
        return $user;
    }

    private function call(Request $request, string $mailbox, string $method, string $path, array $data = []): array
    {
        return $this->gateway->call($this->actor($request), $method, '/v1/mailboxes/'.$mailbox.'/'.$path, $data);
    }

    private function respond(array $result): JsonResponse
    {
        $status = $result['status'];
        $ok = in_array($status, [200, 201, 202], true);
        $status = $ok ? $status : (in_array($status, [400, 403, 404, 409, 413], true) ? $status : 503);
        $message = match ($status) {
            403 => '没有该邮箱或操作的授权。',
            404 => '该邮件或记录不存在，请刷新。',
            409 => '此操作尚未启用或当前状态不允许。',
            400 => '请求无效或分页已过期，请检查输入或刷新。',
            413 => '邮件或附件超过当前大小限制。',
            default => '邮件服务暂时不可用，请稍后刷新。',
        };
        $failure = ['ok'=>false,'message'=>$message];
        if ($status === 503 && ($result['data']['error'] ?? null) === 'archive_busy') $failure['code'] = 'archive_busy';
        return response()->json($ok ? $result['data'] : $failure, $status)
            ->header('Cache-Control', 'no-store, private')->header('X-Content-Type-Options', 'nosniff');
    }

    private function readProjection(array $result, string $mailbox, string $folder, User $actor): array
    {
        if ($result['status'] === 200 && is_array($result['data']['items'] ?? null)) {
            $result['data']['items'] = app(MailCenterReadState::class)->project($mailbox, $result['data']['items'], $folder);
            $map=app(MailCenterStatus::class)->project($actor,$mailbox,array_column($result['data']['items'],'id'));
            foreach($result['data']['items'] as &$item)if(isset($map[$item['id']]))$item=array_merge($item,$map[$item['id']]);
            unset($item);
        }
        return $result;
    }

    public function folder(Request $request, string $mailbox, string $folder): JsonResponse
    {
        $actor=$this->actor($request);
        $cursor=$request->validate([
            'epoch'=>['required_with:before','integer','min:1','max:4294967295'],
            'before'=>['required_with:epoch','integer','min:1','max:4294967295'],
        ]);
        $path='folders/'.$folder;
        if (isset($cursor['epoch'], $cursor['before'])) {
            $path.='/'.(int)$cursor['epoch'].'/'.(int)$cursor['before'];
        }
        return $this->respond($this->readProjection($this->call($request,$mailbox,'GET',$path),$mailbox,$folder,$actor));
    }

    public function folderSearch(Request $request, string $mailbox, string $folder): JsonResponse
    {
        $data = $request->validate([
            'query'=>['present','nullable','string','max:200'],
            'page'=>['required','integer','min:0','max:100000'],
            'limit'=>['required','integer','in:20,50,100,200'],
            'sort'=>['required','in:asc,desc'],
            'unread_only'=>['sometimes','boolean'],
            'capture_unread_session'=>['sometimes','boolean'],
            'unread_session_ids'=>['sometimes','array','max:1000'],
            'unread_session_ids.*'=>['required','string','distinct','regex:/^[a-f0-9]{32}$/D'],
            'refresh'=>['sometimes','boolean'],
            'status_filter'=>['sometimes','in:replied,forwarded,pending,failed,attachments,star,ticket'],
        ]);
        $actor=$this->actor($request);
        $payload=['query'=>$data['query'] ?? '', 'page'=>(int)$data['page'], 'limit'=>(int)$data['limit'], 'sort'=>$data['sort']];
        $capture=(bool)($data['capture_unread_session']??false);
        $fixed=array_key_exists('unread_session_ids',$data);
        $unread=(bool)($data['unread_only']??false);
        abort_if(($capture&&(!$unread||$fixed||$payload['query']!==''||$payload['page']!==0||isset($data['status_filter'])))
            ||($fixed&&$unread),422);
        if ($unread || $fixed) {
            abort_unless($folder === 'all_mail', 422);
            // Authenticate the mailbox before reading any of its local state.
            $actor=$this->actor($request);
            $settings=$this->gateway->call($actor,'GET','/v1/settings',[],$mailbox);
            if ($settings['status'] !== 200) return $this->respond($settings);
            $row=collect($settings['data']['mailboxes'] ?? [])->firstWhere('id',$mailbox);
            abort_unless(($row['read'] ?? false) === true,403);
            // The signed downstream request still enforces the existing mailbox read ACL.
            // For the frozen identity set, only inbox direction is filtered;
            // current read marks are projected independently below.
            $payload['read_ids']=$fixed?[]:app(MailCenterReadState::class)->readIds($mailbox);
            if($fixed)$payload['include_ids']=$data['unread_session_ids'];
        }
        if($capture)return $this->captureUnreadSession($request,$mailbox,$payload,$actor);
        if(isset($data['status_filter'])){
            $status=app(MailCenterStatus::class);abort_unless($status->enabled($actor,$mailbox),403);
            if($data['status_filter']==='attachments')$payload['has_attachments']=true;
            else { if(in_array($data['status_filter'],['replied','forwarded','pending','failed'],true))$this->vitaOutbox->call($actor,$mailbox,'GET'); $ids=$status->filterIds($actor,$mailbox,$data['status_filter']);abort_if(count($ids)>100000,503);$payload['include_ids']=$fixed?array_values(array_intersect($payload['include_ids'],$ids)):$ids; }
        }
        $hot=app(MailCenterHotCache::class);
        $cached=($fixed||($data['refresh'] ?? false)) ? null : $hot->getList($actor,$mailbox,$folder,$payload);
        if($cached!==null)$result=['status'=>200,'data'=>$cached];
        else {$result=$this->call($request,$mailbox,'POST','folders/'.$folder.'/search',$payload);if(!$fixed)$hot->rememberList($actor,$mailbox,$folder,$payload,$result);}
        if($fixed&&$result['status']===200){
            $response=$result['data']??[];
            $allowed=array_fill_keys($payload['include_ids'],true);$seen=[];
            if(!is_int($response['total']??null)||$response['total']<0||$response['total']>count($allowed)
                ||!is_array($response['items']??null)||!array_is_list($response['items']))return $this->respond(['status'=>503,'data'=>[]]);
            $expected=max(0,min($payload['limit'],$response['total']-$payload['page']*$payload['limit']));
            $expectedNext=($payload['page']+1)*$payload['limit']<$response['total']?$payload['page']+1:null;
            if(count($response['items'])!==$expected||!array_key_exists('next',$response)||$response['next']!==$expectedNext)
                return $this->respond(['status'=>503,'data'=>[]]);
            foreach($response['items'] as $row){
                if(!is_array($row)||!is_string($row['id']??null)||!isset($allowed[$row['id']])
                    ||isset($seen[$row['id']])||($row['folder']??null)!=='inbox')
                    return $this->respond(['status'=>503,'data'=>[]]);
                $seen[$row['id']]=true;
            }
        }
        return $this->respond($this->readProjection($result,$mailbox,$folder,$actor));
    }

    /**
     * Capture the canonical inbox's unread membership at entry, using the same
     * read-state exclusion set for every bounded provider page. No mail content
     * or snapshot is written to storage. A changing/incomplete provider result
     * is rejected, never silently treated as a complete snapshot.
     */
    private function captureUnreadSession(Request $request,string $mailbox,array $payload,User $actor):JsonResponse
    {
        $limit=$payload['limit'];$ids=[];$first=[];$total=null;$page=0;
        do {
            $result=$this->call($request,$mailbox,'POST','folders/all_mail/search',
                array_replace($payload,['page'=>$page,'limit'=>200]));
            if($result['status']!==200)return $this->respond($result);
            $data=$result['data']??[];
            if(!is_int($data['total']??null)||$data['total']<0||$data['total']>1000
                ||!is_array($data['items']??null)||!array_is_list($data['items'])
                ||($total!==null&&$total!==$data['total']))return $this->respond(['status'=>503,'data'=>[]]);
            $total=$data['total'];
            $expected=max(0,min(200,$total-$page*200));
            $expectedNext=($page+1)*200<$total?$page+1:null;
            if(count($data['items'])!==$expected||!array_key_exists('next',$data)||$data['next']!==$expectedNext)
                return $this->respond(['status'=>503,'data'=>[]]);
            foreach($data['items'] as $row){
                if(!is_array($row)||!is_string($row['id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$row['id'])
                    ||($row['folder']??null)!=='inbox'||isset($ids[$row['id']]))
                    return $this->respond(['status'=>503,'data'=>[]]);
                $ids[$row['id']]=true;
            }
            if($page===0)$first=array_slice($data['items'],0,$limit);
            $page++;
        }while($expectedNext!==null);
        if(count($ids)!==$total)return $this->respond(['status'=>503,'data'=>[]]);
        return $this->respond($this->readProjection(['status'=>200,'data'=>['items'=>$first,'total'=>$total,
            'next'=>$limit<$total?1:null,'unread_session_ids'=>array_keys($ids)]],$mailbox,'all_mail',$actor));
    }

    public function sync(Request $request, string $mailbox, string $folder): JsonResponse
    {
        $actor = $this->actor($request);
        if ($this->gateway->supportWorkspaceEnabled($actor, $mailbox)) {
            abort_unless($folder === 'inbox', 403);
            abort_unless($request->all() === [], 422);
        }
        return $this->respond($this->gateway->call($actor,$request->isMethod('POST') ? 'POST' : 'GET',
            '/v1/mailboxes/'.$mailbox.'/sync/'.$folder));
    }

    public function customerCommunication(Request $request,string $mailbox,string $message):JsonResponse
    {
        $actor=$this->actor($request);
        abort_unless(config('byl_mail_center.conversation_enabled')===true&&config('byl_mail_center.customer_communication_enabled')===true,409);
        $data=$request->validate(['kind'=>['required','in:archive,receipt'],'address'=>['nullable','string','max:254'],
            'page'=>['required','integer','min:0','max:50'],'order_id'=>['nullable','integer','min:1']]);
        $result=app(\App\Modules\Identity\Application\MailCustomerCommunication::class)->query($actor,$mailbox,$message,$data);
        return $this->respond($this->readProjection($result,$mailbox,'all_mail',$actor));
    }

    /** Read-only, exact RFC-header conversation. Existing mail and sending ACLs remain separate. */
    public function conversation(Request $request,string $mailbox,string $message):JsonResponse
    {
        $actor=$this->actor($request);
        abort_unless(config('byl_mail_center.conversation_enabled')===true,409);
        $query=$request->validate(['page'=>['required','integer','min:0','max:50']]);
        $receiptRows=collect();
        if(app(MailCenterStatus::class)->enabled($actor,$mailbox)){
            $receiptRows=\Illuminate\Support\Facades\DB::table('mail_center_action_receipts')
                ->where(['mailbox'=>$mailbox,'actor_id'=>$actor->id,'kind'=>'reply','state'=>'accepted'])
                ->whereNotNull('accepted_at')->orderByDesc('accepted_at')->orderByDesc('job_id')->limit(201)
                ->get(['job_id','source_message_id','accepted_at']);
        }
        $receiptIncomplete=$receiptRows->count()>200;
        $receiptRows=$receiptRows->take(200)->filter(fn($row)=>is_string($row->job_id)&&preg_match('/^[a-f0-9]{32}$/D',$row->job_id)
            &&is_string($row->source_message_id)&&preg_match('/^[a-f0-9]{32}$/D',$row->source_message_id)
            &&(int)$row->accepted_at>0&&(int)$row->accepted_at<=4102444800)->values();
        $replyJobs=$receiptRows->map(fn($row)=>['job'=>$row->job_id,'source'=>$row->source_message_id])->all();
        $result=$this->call($request,$mailbox,'POST','folders/all_mail/search',[
            'query'=>'','page'=>(int)$query['page'],'limit'=>20,'sort'=>'desc',
            'conversation_anchor'=>$message,'reply_jobs'=>$replyJobs,
        ]);
        if($result['status']!==200)return $this->respond($result);
        $d=$result['data']??[];
        // An old sidecar or malformed response cannot be mistaken for a thread.
        if(!is_bool($d['conversation_complete']??null)||!is_array($d['items']??null)||!array_is_list($d['items'])
            ||!is_array($d['member_ids']??null)||!array_is_list($d['member_ids'])||!is_int($d['total']??null)
            ||$d['total']<1||$d['total']>1000||count($d['member_ids'])!==$d['total']
            ||!in_array($message,$d['member_ids'],true)
            ||!is_array($d['archived_receipt_jobs']??null)||!array_is_list($d['archived_receipt_jobs']))
            return $this->respond(['status'=>503,'data'=>[]]);
        $memberSet=[];
        foreach($d['member_ids'] as $id){if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||isset($memberSet[$id]))return $this->respond(['status'=>503,'data'=>[]]);$memberSet[$id]=true;}
        $page=(int)$query['page'];
        $next=($page+1)*20<$d['total']?$page+1:null;
        if(count($d['items'])!==max(0,min(20,$d['total']-$page*20))||!array_key_exists('next',$d)||$d['next']!==$next)
            return $this->respond(['status'=>503,'data'=>[]]);
        $seen=[];
        foreach($d['items'] as $row){
            if(!is_array($row)||!is_string($row['id']??null)||!isset($memberSet[$row['id']])||isset($seen[$row['id']])
                ||!in_array($row['folder']??null,['inbox','sent'],true))return $this->respond(['status'=>503,'data'=>[]]);
            $seen[$row['id']]=true;
        }
        $accepted=$receiptRows->keyBy('job_id');
        $duplicates=[];
        foreach($d['archived_receipt_jobs'] as $id){
            if(!is_string($id)||!isset($accepted[$id])||!isset($memberSet[$accepted[$id]->source_message_id]))
                return $this->respond(['status'=>503,'data'=>[]]);
            $duplicates[$id]=true;
        }
        // The read-only provider has independently scoped every member. Only
        // accepted replies with a genuine source ID in that set are projected.
        // Forwarded/failed/pending jobs never become a successful reply card.
        $outgoing=$receiptRows->filter(fn($r)=>isset($memberSet[$r->source_message_id])&&!isset($duplicates[$r->job_id]))
            ->map(fn($r)=>['id'=>'reply:'.$r->job_id,'job_id'=>$r->job_id,'source_id'=>$r->source_message_id,
                'folder'=>'sent','state'=>'accepted','accepted_at'=>(int)$r->accepted_at,'sort_at'=>(int)$r->accepted_at,
                'subject'=>'已发回复','date_header'=>gmdate(DATE_RFC2822,(int)$r->accepted_at)])->values()->all();
        $result=$this->readProjection(['status'=>200,'data'=>['items'=>$d['items']]],$mailbox,'all_mail',$actor);
        $related=$page===0?$this->conversationBusinessRelated($request,$actor,$mailbox,$message,$d['member_ids']):[];
        return $this->respond(['status'=>200,'data'=>['items'=>$result['data']['items'],'member_ids'=>$d['member_ids'],'total'=>$d['total'],'next'=>$next,
            'related'=>$related,
            'outgoing'=>$outgoing,'complete'=>$d['conversation_complete']&&!$receiptIncomplete,
            'reason'=>$receiptIncomplete?'receipt_limit':($d['conversation_reason']??null)]]);
    }

    /** Optional, exact business-link context. Never adds members to a conversation. */
    private function conversationBusinessRelated(Request $request,User $actor,string $mailbox,string $anchor,array $members):array
    {
        // The older generic archive search does not expose include_ids yet.
        if($mailbox!==SupportTriageAccess::mailbox())return [];
        try{
            $db=\Illuminate\Support\Facades\DB::table('mail_business_links')->where('mailbox',$mailbox)->whereNull('removed_at');
            $orderIds=$actor->can('orders.view')?array_column(app(\App\Modules\Orders\Application\MailOrderLinks::class)
                ->run($actor,$mailbox,$anchor,['op'=>'list']),'id'):[];
            $timeline=app(\App\Modules\Support\Application\SupportMailTimeline::class);
            $ticketIds=$timeline->availableTo($actor)?$timeline->viewableTicketIds($actor,(clone $db)
                ->where('message',$anchor)->where('object_type','support_ticket')->pluck('object_id')->map(fn($id)=>(int)$id)->all()):[];
            if(!$orderIds&&!$ticketIds)return [];
            $links=(clone $db)->whereNotIn('message',$members)->where(fn($q)=>$q
                ->where(fn($x)=>$x->where('object_type','order')->whereIn('object_id',$orderIds))
                ->orWhere(fn($x)=>$x->where('object_type','support_ticket')->whereIn('object_id',$ticketIds)))
                ->orderByDesc('linked_at')->limit(101)->get(['message','object_type']);
            $linked=$links->groupBy('message');$ids=$linked->keys()->filter(fn($id)=>is_string($id)&&preg_match('/^[a-f0-9]{32}$/D',$id))->take(100)->values()->all();
            if(!$ids)return [];
            $result=$this->call($request,$mailbox,'POST','folders/all_mail/search',['query'=>'','page'=>0,'limit'=>20,'sort'=>'desc','include_ids'=>$ids]);
            if($result['status']!==200||!is_array($result['data']['items']??null))return [];
            $allowed=array_fill_keys($ids,true);$out=[];
            foreach($result['data']['items'] as $row){
                if(!is_array($row)||!is_string($row['id']??null)||!isset($allowed[$row['id']])
                    ||!in_array($row['folder']??null,['inbox','sent'],true))continue;
                $out[$row['id']]=['id'=>$row['id'],'subject'=>(string)($row['subject']??''),'from'=>(string)($row['from']??''),
                    'to'=>(string)($row['to']??''),'date_header'=>(string)($row['date_header']??''),'folder'=>$row['folder'],
                    'files'=>(int)($row['files']??0),'snippet'=>'','relation'=>$linked[$row['id']]->pluck('object_type')->unique()->values()->all()];
            }
            return array_values($out);
        }catch(\Throwable){return [];}
    }

    /** Native-only direction proof: the original body endpoint does not identify a folder.
     * Verify exact current Sent membership before treating a detail as already read.
     * No route, marker, cache or permission change is introduced here.
     */
    public function assertNativeSentMembership(Request $request, string $mailbox, string $message): void
    {
        abort_unless(preg_match('/^[a-f0-9]{32}$/D', $message), 404);
        $result = $this->call($request, $mailbox, 'POST', 'folders/sent/search', [
            'query' => '', 'page' => 0, 'limit' => 20, 'sort' => 'desc', 'include_ids' => [$message],
        ]);
        abort_unless($result['status'] === 200, in_array($result['status'], [403, 404], true) ? $result['status'] : 503);
        $data = $result['data'] ?? [];
        $items = $data['items'] ?? null;
        abort_unless(is_array($items) && array_is_list($items) && is_int($data['total'] ?? null)
            && array_key_exists('next', $data) && $data['next'] === null, 503);
        abort_if($data['total'] === 0 && $items === [], 404);
        abort_unless($data['total'] === 1 && count($items) === 1 && ($items[0]['id'] ?? null) === $message
            && ($items[0]['folder'] ?? null) === 'sent', 503);
    }

    public function message(Request $request, string $mailbox, string $message): JsonResponse
    {
        $started=hrtime(true);
        $actor=$this->actor($request);
        $hot=app(MailCenterHotCache::class);
        $cached=$hot->get($actor,$mailbox,$message);
        if($cached!==null){$result=['status'=>200,'data'=>$cached];}
        else{$result=$this->call($request,$mailbox,'GET','messages/'.$message);$hot->remember($actor,$mailbox,$message,$result);}
        $readFinished=hrtime(true);
        $timing='mail_gateway;dur='.number_format(($readFinished-$started)/1e6, 2, '.', '');
        $timing.=$cached!==null?', mail_hot_cache;dur=0':'';
        if (isset($result['mail_service_ms'])) {
            $timing.=', mail_service;dur='.number_format($result['mail_service_ms'], 2, '.', '');
        }
        if ($result['status'] === 200 && $actor->can('orders.view')) {
            // The same message has already been authorized by the signed service.
            // Read-only order projection retains MailOrderLinks' own order ACL.
            // Interactive add/remove/search keep their existing independent checks.
            try {
                $result['data']['linked_orders']=app(\App\Modules\Orders\Application\MailOrderLinks::class)
                    ->run($actor,$mailbox,$message,['op'=>'list']);
            } catch (\Throwable) {
                // An optional order projection failure must not hide an authorized email.
                $result['data']['orders_unavailable']=true;
            }
        }
        $timing.=', mail_order_projection;dur='.number_format((hrtime(true)-$readFinished)/1e6, 2, '.', '');
        if ($result['status'] === 200 && $mailbox===SupportTriageAccess::mailbox() && SupportTriageAccess::allows($actor)) {
            $ticketStarted=hrtime(true);
            try {
                $result['data']['ticket_association']=app(\App\Modules\Support\Application\SupportMailTicketPreview::class)->snapshot($actor,$mailbox,$message);
            } catch (\Throwable) {
                $result['data']['ticket_association']=null;
            }
            $timing.=', mail_ticket_projection;dur='.number_format((hrtime(true)-$ticketStarted)/1e6,2,'.','');
        }
        if($result['status']===200){$map=app(MailCenterStatus::class)->project($actor,$mailbox,[$message]);if(isset($map[$message]))$result['data']=array_merge($result['data'],$map[$message]);}
        if ($result['status'] === 200) $result['data']['unread'] = !isset(app(MailCenterReadState::class)->readMap($mailbox,[$message])[$message]);
        return $this->respond($result)->header('Server-Timing', $timing);
    }

    public function markRead(Request $request, string $mailbox, string $message): JsonResponse
    {
        $actor=$this->actor($request);
        abort_if($mailbox===SupportTriageAccess::mailbox() && !SupportTriageAccess::allows($actor),403);
        $data=$request->validate(['read'=>'required|boolean']);
        $hot=app(MailCenterHotCache::class);
        $cached=$hot->get($actor,$mailbox,$message);
        $check=$cached!==null?['status'=>200,'data'=>$cached]:$this->call($request,$mailbox,'GET','messages/'.$message);
        if($cached===null)$hot->remember($actor,$mailbox,$message,$check);
        if ($check['status'] !== 200) return $this->respond($check);
        $unread=app(MailCenterReadState::class)->mark($mailbox,$message,(int)$actor->getAuthIdentifier(),(bool)$data['read']);
        return $this->respond(['status'=>200,'data'=>['id'=>$message,'unread'=>$unread]]);
    }

    public function bulkRead(Request $request,string $mailbox):JsonResponse
    {
        $actor=$this->actor($request);abort_unless(app(MailCenterStatus::class)->enabled($actor,$mailbox),403);
        $data=$request->validate(['ids'=>'required|array|min:1|max:200','ids.*'=>'required|string|distinct|regex:/^[a-f0-9]{32}$/D','read'=>'required|boolean']);
        $result=$this->call($request,$mailbox,'POST','folders/all_mail/search',['query'=>'','page'=>0,'limit'=>200,'sort'=>'desc','include_ids'=>$data['ids']]);
        if($result['status']!==200)return $this->respond($result);
        $authorized=array_column(array_filter($result['data']['items']??[],fn($r)=>($r['folder']??null)==='inbox'),'id');
        $ids=array_values(array_intersect($data['ids'],$authorized));$marks=app(MailCenterReadState::class);
        $out=[];foreach($ids as $id)$out[$id]=$marks->mark($mailbox,$id,(int)$actor->id,(bool)$data['read']);
        return $this->respond(['status'=>200,'data'=>['items'=>$out,'skipped'=>count($data['ids'])-count($ids)]]);
    }

    public function statuses(Request $request,string $mailbox):JsonResponse
    {
        $actor=$this->actor($request);$svc=app(MailCenterStatus::class);abort_unless($svc->enabled($actor,$mailbox),403);
        $data=$request->validate(['ids'=>'present|array|max:200','ids.*'=>'required|string|regex:/^[a-f0-9]{32}$/D']);
        $out=$this->vitaOutbox->call($actor,$mailbox,'GET');
        $items=$svc->project($actor,$mailbox,$data['ids']);
        $read=app(MailCenterReadState::class)->readMap($mailbox,array_keys($items));
        $inbox=\Illuminate\Support\Facades\DB::table('support_mail_index')->where('direction','inbox')->whereIn('id',array_keys($items))->pluck('id')->all();
        foreach($items as $id=>&$item) if(in_array($id,$inbox,true)) $item['unread']=!isset($read[$id]);
        unset($item);
        return $this->respond(['status'=>200,'data'=>['items'=>$items,'receipt_available'=>$out['status']===200]]);
    }

    public function star(Request $request,string $mailbox,string $message):JsonResponse
    {
        $actor=$this->actor($request);$svc=app(MailCenterStatus::class);abort_unless($svc->enabled($actor,$mailbox),403);
        $data=$request->validate(['starred'=>'required|boolean']);
        $read=$this->call($request,$mailbox,'GET','messages/'.$message);if($read['status']!==200)return $this->respond($read);
        return $this->respond(['status'=>200,'data'=>['id'=>$message,'starred'=>$svc->star($actor,$mailbox,$message,(bool)$data['starred'])]]);
    }

    public function attachment(Request $request, string $mailbox, string $message, string $part): Response
    {
        $result=$this->call($request,$mailbox,'GET','messages/'.$message.'/attachments/'.$part);
        if ($result['status']!==200) return $this->respond($result);
        $encoded=$result['data']['data']??null;
        $bytes=is_string($encoded) && strlen($encoded)<=6990512 ? base64_decode($encoded,true) : false;
        abort_if($bytes===false || strlen($bytes)>5242880,502);
        return response($bytes,200,[
            'Content-Type'=>'application/octet-stream',
            'Content-Disposition'=>\Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition('attachment', preg_replace('~[[:cntrl:]/\\\\]~u', '_', (string)($result['data']['name']??'attachment.bin')) ?: 'attachment.bin', 'attachment.bin'),
            'Cache-Control'=>'no-store, private',
            'X-Content-Type-Options'=>'nosniff',
        ]);
    }

    public function outbox(Request $request, string $mailbox, ?string $job=null): JsonResponse
    {
        $actor = $this->actor($request);
        if ($this->vitaOutbox->applies($actor, $mailbox)) {
            return $this->respond($this->vitaOutbox->call($actor, $mailbox, 'GET', $job));
        }
        return $this->respond($this->call($request,$mailbox,'GET','outbox'.($job===null?'':'/'.$job)));
    }

    /** Exact receipt lookup, or explicit local fence of an unclaimed operation; never sends. */
    public function recoverSend(Request $request,string $mailbox):JsonResponse
    {
        $actor=$this->actor($request);
        abort_unless($this->vitaOutbox->applies($actor,$mailbox),403);
        $data=$request->validate([
            'idempotency_key'=>['required','string','regex:/^[A-Za-z0-9_-]{1,128}$/D'],
            'kind'=>['required','in:compose,reply,forward'],
            'cancel_unclaimed'=>['sometimes','boolean'],
            'source_message_id'=>['nullable','required_unless:kind,compose','string','regex:/^[a-f0-9]{32}$/D'],
        ]);
        abort_if($data['kind']==='compose'&&isset($data['source_message_id']),422);
        return $this->respond($this->vitaOutbox->call($actor,$mailbox,'GET',null,[],null,$data));
    }

    public function send(Request $request, string $mailbox): JsonResponse
    {
        $actor = $this->actor($request);
        $vita = $this->vitaOutbox->applies($actor, $mailbox);
        if ($vita) {
            $request->validate(['from' => 'prohibited', 'from_address' => 'prohibited', 'sender' => 'prohibited',
                'reply_to_address' => 'prohibited', 'actor' => 'prohibited', 'mailbox' => 'prohibited',
                'message.attachments' => 'prohibited', 'message.cc' => 'prohibited', 'message.bcc' => 'prohibited']);
        }
        $data=$request->validate([
            'idempotency_key'=>['required','string','regex:/^[A-Za-z0-9_-]{1,128}$/D'],
            'reply_to'=>['sometimes','string','regex:/^[a-f0-9]{32}$/D'],
            'forward_source'=>['sometimes','string','regex:/^[a-f0-9]{32}$/D'],
            'quote_source'=>['sometimes','string','regex:/^[a-f0-9]{32}$/D'],
            'message'=>['required','array:to,cc,bcc,subject,body,body_html,attachments'],
            'message.to'=>['required','array','min:1','max:20'],
            'message.to.*'=>['required','string','max:254','email:rfc'],
            'message.cc'=>['sometimes','array','max:20'],
            'message.cc.*'=>['required','string','max:254','email:rfc'],
            'message.bcc'=>['sometimes','array','max:20'],
            'message.bcc.*'=>['required','string','max:254','email:rfc'],
            'message.subject'=>['required','string','max:250'],
            'message.body'=>['present','nullable','string','max:250000'],
            'message.body_html'=>['sometimes','required','string','max:250000'],
            'message.attachments'=>['sometimes','array','max:8'],
            'message.attachments.*'=>['required','array:name,data,cid,mime'],
            'message.attachments.*.name'=>['required','string','max:200'],
            'message.attachments.*.data'=>['present','nullable','string','max:6990512'],
            'message.attachments.*.cid'=>['sometimes','required','string','regex:/^byl-[a-f0-9]{32}@inline\\.local$/D'],
            'message.attachments.*.mime'=>['sometimes','required','in:image/png,image/jpeg,image/gif'],
        ]);
        $forwardSource=$data['forward_source']??null;unset($data['forward_source']);
        abort_if($forwardSource!==null&&isset($data['reply_to']),422);
        abort_if($forwardSource!==null&&!$vita,403);
        if (array_key_exists('quote_source',$data)) {
            abort_unless($vita && config('mail-native.vita_source_quote_images_enabled')===true
                && $data['quote_source']===($data['reply_to']??$forwardSource),422,\App\Modules\Identity\Application\VitaQuoteCompatibility::message());
        }
        $data['message']['body']??='';
        foreach ($data['message']['attachments']??[] as $i=>$item) {
            if (array_key_exists('cid', $item) || array_key_exists('mime', $item)) {
                abort_unless(config('byl_mail_center.inline_images_enabled') === true && isset($item['cid'], $item['mime']), 422);
            }
            $data['message']['attachments'][$i]['data']??='';
        }
        // Canonical recipient, MIME, reply identity and aggregate-size checks
        // remain in the independent Mail Center. Never accept From or actor.
        if ($vita) {
            unset($data['message']['attachments']);
            return $this->respond($this->vitaOutbox->call($actor, $mailbox, 'POST', null, $data,$forwardSource));
        }
        return $this->respond($this->call($request,$mailbox,'POST','outbox',$data));
    }
}
