<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Experience\Controllers\GretaAliasController;
use App\Modules\Identity\Experience\Controllers\GretaAndyReadController;
use App\Modules\Identity\Experience\Controllers\MailboxWorkspaceController;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Logistics\Application\TrackingProgress;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Application\SupportMailTicketPreview;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/** No native mailbox database, no sync, no mutation. Uses exact canonical controller and its existing gates. */
final class MailNativeReadProjection
{
    public function __construct(private readonly MailboxWorkspaceController $workspace, private readonly GretaAndyReadController $greta) {}

    /** Explicitly request-scoped: never persisted, never used across HTTP requests. */
    private ?array $directoryMemo = null;

    private ?array $accountMemo = null;

    private bool $supportArchiveBusy = false;

    public function directory(User $actor): array
    {
        $accounts = $this->accounts($actor, true, null, true);
        abort_if($this->supportArchiveBusy && ! $accounts, 503);

        return ['accounts' => $accounts, 'bylSupportArchiveBusy' => $this->supportArchiveBusy];
    }

    public function beginRequest(): void
    {
        $this->directoryMemo = [];
        $this->accountMemo = [];
        $this->supportArchiveBusy = false;
    }

    public function endRequest(): void
    {
        $this->directoryMemo = null;
        $this->accountMemo = null;
        $this->supportArchiveBusy = false;
    }

    public function accounts(User $actor, bool $includeSender = true, ?string $onlyMailbox = null, bool $allowBusyPartial = false): array
    {
        $actorKey = (string) $actor->getAuthIdentifier();
        $directoryKey = $actorKey.'|'.($onlyMailbox ?? '*').'|'.($allowBusyPartial ? 'busy-partial' : 'strict');
        $memoKey = $directoryKey.'|'.($includeSender ? 'sender' : 'read');
        if ($this->accountMemo !== null && array_key_exists($memoKey, $this->accountMemo)) {
            if ($allowBusyPartial) {
                $this->supportArchiveBusy = ($this->directoryMemo[$directoryKey][0] ?? null) === 'support_archive_busy';
            }

            return $this->accountMemo[$memoKey];
        }
        $directory = $this->directoryMemo[$directoryKey] ?? $this->workspace->nativeDirectoryRows($actor, $onlyMailbox, $allowBusyPartial);
        if ($this->directoryMemo !== null) {
            $this->directoryMemo[$directoryKey] = $directory;
        }
        [$state,$rows] = $directory;
        if ($allowBusyPartial) {
            $this->supportArchiveBusy = $state === 'support_archive_busy';
        }
        if (GretaAndyReadController::allows($actor)) {
            $id = (string) config('byl_mail_center.workspace_mailbox');
            if (($onlyMailbox === null || $onlyMailbox === $id) && preg_match('/\A[a-f0-9]{32}\z/D', $id)) {
                $rows[] = ['id' => $id, 'address' => 'andy@beyourlover.com', 'enabled' => true, 'greta' => true];
            }
        }
        abort_if($state === 'offline', 503);
        $items = [];
        foreach ($rows as $row) {
            if (($row['enabled'] ?? false) !== true || ! preg_match('/\A[a-f0-9]{32}\z/D', (string) ($row['id'] ?? ''))) {
                continue;
            }
            $sender = app(MailNativeCanonicalSender::class);
            $projection = $includeSender ? $sender->projectDirectory($actor, $row) : ['send' => false, 'generic' => null];
            $send = $projection['send'];
            $generic = $projection['generic'];
            // Existing authorized legacy composer remains available without
            // silently widening the frozen native sender role.
            $legacyUrl = ($row['legacy_send'] ?? false) === true
                ? MailNativeSession::ERP_ORIGIN.'/mail/workspace/'.$row['id'].'?view=legacy' : null;
            $alias = GretaAliasController::class;
            if (($row['greta'] ?? false) === true && class_exists($alias)
                && app($alias)->composeEnabled($this->request($actor, $row['id'], [], 'GET'))) {
                $legacyUrl = MailNativeSession::ERP_ORIGIN.'/exmail/greta';
            }

            $items[$row['id']] = ['id' => $row['id'], 'email' => $row['address'], 'provider' => 'byl', 'bylSenderAddress' => $send ? ($generic['address'] ?? VitaSupportOutbox::ADDRESS) : null,
                'bylComposeCapabilities' => ['attachments' => $generic !== null, 'inlineImages' => ($generic['inlineImages'] ?? false) === true, 'multipleRecipients' => $generic !== null], 'bylLegacyComposeUrl' => $legacyUrl, 'bylSearchScope' => ($row['greta'] ?? false) === true ? 'preview_folder' : 'full_text', 'status' => 'connected', 'unreadCount' => null, 'bylUnreadAvailable' => true, 'totalCount' => 0,
                'syncEnabled' => false, 'idleEnabled' => false, 'bylSyncFolders' => $row['sync_folders'] ?? [], 'access' => ['role' => 'shared', 'isShared' => true, 'canRead' => true, 'canWrite' => MailNativeBusiness::allowed($actor, $row['id']) && app(MailCenterStatus::class)->enabled($actor, $row['id']), 'canSend' => $send, 'canDelete' => false, 'canDownloadAttachments' => true, 'sources' => []]];
        }

        $aliasId = MailNativeGretaAliasScope::mailbox();
        $aliasProfile = $onlyMailbox === null || $onlyMailbox === $aliasId ? app(MailNativeGretaAliasScope::class)->profile($actor) : null;
        if ($aliasProfile !== null) {
            // Never merge this identity into the delegated Andy mailbox.
            abort_if(isset($items[$aliasId]), 503);
            $items[$aliasId] = ['id' => $aliasId, 'email' => MailNativeGretaAliasScope::ADDRESS, 'provider' => 'byl',
                'bylSenderAddress' => MailNativeGretaAliasScope::ADDRESS,
                'bylComposeCapabilities' => ['attachments' => false, 'inlineImages' => false, 'multipleRecipients' => false, 'multipleTo' => true, 'aliasOnly' => true],
                'bylLegacyComposeUrl' => MailNativeSession::ERP_ORIGIN.'/exmail/greta', 'bylSearchScope' => 'preview_inbox',
                'status' => 'connected', 'unreadCount' => null, 'bylUnreadAvailable' => false, 'totalCount' => 0, 'syncEnabled' => false, 'idleEnabled' => false,
                'bylSyncFolders' => [], 'access' => ['role' => 'shared', 'isShared' => true, 'canRead' => true, 'canWrite' => false, 'canSend' => true, 'canDelete' => false, 'canDownloadAttachments' => true, 'sources' => []]];
        }

        $result = array_values($items);
        if ($this->accountMemo !== null) {
            $this->accountMemo[$memoKey] = $result;
        }

        return $result;
    }

    public function account(User $actor, string $id, bool $includeSender = true): array
    {
        foreach ($this->accounts($actor, $includeSender, $id) as $account) {
            if ($account['id'] === $id) {
                return $account;
            }
        }
        abort(403);
    }

    public function request(User $actor, string $mailbox, array $params = [], string $method = 'POST'): Request
    {
        $req = Request::create('/native-mail-read', $method, $params);
        $req->setUserResolver(fn () => $actor);
        $route = new Route(['POST'], 'native-mail-read/{mailbox}', fn () => null);
        $route->bind(Request::create('/native-mail-read/'.$mailbox));
        $req->setRouteResolver(fn () => $route);

        return $req;
    }

    public function json(Response $res): array
    {
        $decoded = json_decode($res->getContent(), true);
        if ($res->getStatusCode() === 503 && ($decoded['code'] ?? null) === 'archive_busy') {
            throw new MailNativeArchiveBusy;
        }
        abort_unless($res->getStatusCode() === 200, in_array($res->getStatusCode(), [403, 404, 422], true) ? $res->getStatusCode() : 503);
        abort_unless(is_array($decoded), 503);

        return $decoded;
    }

    public function isGreta(User $actor, string $mailbox): bool
    {
        return GretaAndyReadController::allows($actor) && $mailbox === (string) config('byl_mail_center.workspace_mailbox');
    }

    private function map(array $row, array $account, string $folder): array
    {
        $id = (string) ($row['id'] ?? '');
        abort_unless(preg_match('/\A[a-f0-9]{32}\z/D', $id), 503);
        $address = (string) ($row['from'] ?? '');
        $name = '';
        if (preg_match('/^(.*?)<([^<>]+)>$/D', $address, $matches)) {
            $name = trim($matches[1]);
            $address = trim($matches[2]);
        }
        $date = null;
        if (is_numeric($row['sort_at'] ?? null) && (float) $row['sort_at'] > 0) {
            $date = gmdate('c', (int) $row['sort_at']);
        } elseif (is_string($row['date_header'] ?? null) && str_contains($row['date_header'], '+')) {
            try {
                $date = (new \DateTimeImmutable($row['date_header']))->format('c');
            } catch (\Throwable) {
            }
        }

        return ['id' => $account['id'].'~'.$id.'~'.$folder, 'accountId' => $account['id'], 'originalMailboxId' => $account['id'], 'originalMessageId' => $id,
            'messageId' => (string) ($row['message_id'] ?? ''), 'subject' => (string) ($row['subject'] ?? ''), 'fromName' => $name, 'fromAddress' => $address,
            'to' => (string) ($row['to'] ?? ''), 'date' => $date ?? '', 'isRead' => ($row['unread'] ?? true) !== true, 'isNew' => ($row['unread'] ?? true) === true,
            'isFlagged' => ($row['starred'] ?? false) === true, 'isDeleted' => false, 'folder' => $folder, 'labels' => [],
            'bylStatus' => array_key_exists('reply_unknown', $row) ? [
                'replyAcceptedAt' => is_int($row['reply_accepted_at'] ?? null) ? $row['reply_accepted_at'] : null,
                'forwardAcceptedAt' => is_int($row['forward_accepted_at'] ?? null) ? $row['forward_accepted_at'] : null,
                'sendPending' => ($row['send_pending'] ?? false) === true, 'sendFailed' => ($row['send_failed'] ?? false) === true,
                'ticketLinked' => ($row['ticket_linked'] ?? false) === true, 'replyUnknown' => $row['reply_unknown'] === true,
            ] : null,
            'hasAttachment' => (int) ($row['files'] ?? 0) > 0, 'snippet' => (string) ($row['snippet'] ?? ''),
            'account' => ['id' => $account['id'], 'email' => $account['email'], 'provider' => 'byl']];
    }

    /**
     * Greta's existing signed archive is cursor-based (20 originals/page).
     * Only actor/mailbox/folder-bound opaque cursors are cached; no mail content.
     */
    private function gretaList(User $actor, array $account, string $folder, string $view, int $offset, mixed $query): array
    {
        abort_unless(is_string($query) && mb_strlen($query) <= 250 && $offset <= 1000, 422);
        $needle = mb_strtolower(trim($query));
        $plain = $needle === '' && ! in_array($view, ['new', 'starred'], true);
        $limit = 20;
        $cache = Cache::store(config('mail-native.cache_store'));
        $prefix = 'andy-mail:greta-cursor:'.hash('sha256', $actor->id.'|'.$account['id'].'|'.$folder).':';
        $cached = $plain && $offset > 0 ? $cache->get($prefix.$offset) : null;
        $cursor = is_string($cached) && preg_match('/^[a-f0-9]{32}$/D', $cached) ? $cached : null;
        $skip = $cursor === null ? $offset : 0;
        $seen = [];
        $seenCursors = [];
        $results = [];
        $more = false;
        $limited = false;
        if ($cursor !== null) {
            $seenCursors[$cursor] = true;
        }
        for ($page = 0; $page < 50; $page++) {
            // The canonical controller independently checks Greta/Andy/folder on every call.
            $data = $this->json($this->greta->folder($this->request($actor, $account['id']), $folder, $cursor));
            abort_unless(is_array($data['items'] ?? null) && array_is_list($data['items']) && count($data['items']) <= $limit, 503);
            $next = $data['next'] ?? null;
            abort_if($next !== null && (! is_string($next) || ! preg_match('/^[a-f0-9]{32}$/D', $next) || isset($seenCursors[$next]) || ! $data['items']), 503);
            foreach ($data['items'] as $row) {
                abort_unless(is_array($row) && is_string($row['id'] ?? null) && ! isset($seen[$row['id']]), 503);
                $seen[$row['id']] = true;
                $item = $this->map($row, $account, $folder);
                if ($view === 'new' && ! $item['isNew'] || $view === 'starred' && ! $item['isFlagged']) {
                    continue;
                }
                if ($needle !== '' && ! str_contains(mb_strtolower(implode(' ', [$item['subject'], $item['fromName'], $item['fromAddress'], $item['to'], $item['snippet']])), $needle)) {
                    continue;
                }
                if ($skip > 0) {
                    $skip--;

                    continue;
                }
                if (count($results) === $limit) {
                    $more = true;
                    break 2;
                }
                $results[] = $item;
            }
            if ($next === null) {
                break;
            }
            if ($plain && count($results) === $limit) {
                $cache->put($prefix.($offset + count($results)), $next, 300);
                $more = true;
                break;
            }
            $seenCursors[$next] = true;
            $cursor = $next;
            if ($page === 49) {
                $limited = true;
            }
        }

        $result = ['emails' => $results, 'hasMore' => $more, 'nextOffset' => $offset + count($results), 'limited' => $limited];
        // Greta's separate cursor gateway has no count. Only a complete, unfiltered
        // bounded traversal can establish an exact count; never count the first page.
        if ($view === 'new' && $offset === 0 && $needle === '' && ! $more && ! $limited && $next === null) {
            $result['unreadCount'] = count($results);
        }

        return $result;
    }

    /** Only opaque identities are retained for a frozen unread visit. Greta has
     * a separate signed cursor contract; capture its canonical unread membership
     * without granting any mark-read permission. */
    private function gretaUnread(User $actor, array $account, int $offset, string $query, string $session): array
    {
        $m = $account['id'];
        $cache = Cache::store(config('mail-native.cache_store'));
        $key = 'andy-mail:unread:'.hash('sha256', $actor->id.'|'.$m.'|'.$session);
        $ids = $cache->get($key);
        $initial = ! is_array($ids);
        if (! $initial && ! $ids) {
            return ['emails' => [], 'hasMore' => false, 'nextOffset' => $offset];
        }
        $rows = [];
        $seen = [];
        $seenCursor = [];
        $cursor = null;
        $complete = false;
        for ($page = 0; $page < 50; $page++) {
            $d = $this->json($this->greta->folder($this->request($actor, $m), 'inbox', $cursor));
            abort_unless(is_array($d['items'] ?? null) && array_is_list($d['items']) && count($d['items']) <= 20, 503);
            foreach ($d['items'] as $row) {
                abort_unless(is_array($row) && is_string($row['id'] ?? null) && ! isset($seen[$row['id']]), 503);
                $item = $this->map($row, $account, 'inbox');
                $seen[$row['id']] = true;
                if ($initial ? $item['isNew'] : in_array($row['id'], $ids, true)) {
                    $rows[$row['id']] = $item;
                }
            }
            $next = $d['next'] ?? null;
            if ($next === null) {
                $complete = true;
                break;
            }
            abort_unless(is_string($next) && preg_match('/\A[a-f0-9]{32}\z/D', $next) && ! isset($seenCursor[$next]) && $d['items'], 503);
            if (! $initial && ! array_diff($ids, array_keys($rows))) {
                $complete = true;
                break;
            }
            $seenCursor[$next] = true;
            $cursor = $next;
        }
        abort_unless($complete, 503);
        if ($initial) {
            $cache->add($key, array_keys($rows), 7200);
            $ids = $cache->get($key);
            abort_unless(is_array($ids), 503);
        }
        // If concurrent captures raced, do not silently use a different membership.
        abort_unless(! array_diff($ids, array_keys($rows)), 503);
        $rows = array_values(array_intersect_key($rows, array_fill_keys($ids, true)));
        $needle = mb_strtolower(trim($query));
        if ($needle !== '') {
            $rows = array_values(array_filter($rows, fn ($item) => str_contains(mb_strtolower(implode(' ', [$item['subject'], $item['fromName'], $item['fromAddress'], $item['to'], $item['snippet']])), $needle)));
        }

        $result = ['emails' => array_slice($rows, $offset, 50), 'hasMore' => count($rows) > $offset + 50, 'nextOffset' => $offset + 50];
        if ($initial && $offset === 0 && $needle === '') {
            $result['unreadCount'] = count($ids);
        }

        return $result;
    }

    private function aliasPage(User $actor, array $account, string $folder, string $view, int $offset, string $query): array
    {
        // Original alias archive is inbox-only; outgoing is a separate receipt ledger.
        // Legacy alias list does not establish unread/flag/date metadata.
        if ($folder !== 'inbox' || in_array($view, ['new', 'starred'], true)) {
            return ['emails' => [], 'hasMore' => false, 'nextOffset' => $offset + 20];
        }
        abort_unless($offset <= 1000, 422);
        $alias = app(MailNativeGretaAliasScope::class);
        $rows = [];
        $cursor = null;
        $seen = [];
        $skipped = 0;
        $needle = mb_strtolower(trim($query));
        for ($page = 0; $page < 51; $page++) {
            $data = $alias->inbox($actor, $cursor);
            abort_unless(is_array($data['items'] ?? null) && array_is_list($data['items']) && count($data['items']) <= 20, 503);
            foreach ($data['items'] as $row) {
                abort_unless(is_array($row) && is_string($row['id'] ?? null) && ! isset($seen[$row['id']]), 503);
                $seen[$row['id']] = true;
                if ($needle !== '' && ! str_contains(mb_strtolower(implode(' ', [$row['subject'] ?? '', $row['from'] ?? '', $row['snippet'] ?? ''])), $needle)) {
                    continue;
                }
                if ($skipped++ < $offset) {
                    continue;
                }
                if (count($rows) >= 20) {
                    return ['emails' => $rows, 'hasMore' => true, 'nextOffset' => $offset + 20];
                }
                $row['unread'] = false;
                $rows[] = $this->map($row, $account, $folder);
            }
            $next = $data['next'] ?? null;
            if ($next === null) {
                return ['emails' => $rows, 'hasMore' => false, 'nextOffset' => $offset + 20];
            }
            abort_unless(is_string($next) && preg_match('/^[a-f0-9]{32}$/D', $next) && $next !== $cursor && $data['items'], 503);
            $cursor = $next;
        }

        return ['emails' => $rows, 'hasMore' => true, 'nextOffset' => $offset + 20];
    }

    private function accountPage(User $actor, array $account, string $folder, string $view, int $offset, string $query, ?string $session, bool $refresh = false): array
    {
        $m = $account['id'];
        $limit = 50;
        if ($m === MailNativeGretaAliasScope::mailbox()) {
            // The existing alias archive exposes received originals only.
            return $this->aliasPage($actor, $account, $folder === 'all_mail' ? 'inbox' : $folder, $view, $offset, $query);
        }
        if ($this->isGreta($actor, $m)) {
            // Its legacy delegated cursor API has no global full-text search.
            // Keep exact existing folder access; the client exposes this scope.
            return $view === 'new' && $session !== null
                ? $this->gretaUnread($actor, $account, $offset, $query, $session)
                : $this->gretaList($actor, $account, $folder === 'all_mail' ? 'inbox' : $folder, $view, $offset, $query);
        }
        $params = ['query' => $query, 'page' => intdiv($offset, $limit), 'limit' => $limit, 'sort' => 'desc'];
        if ($refresh) {
            $params['refresh'] = true;
        }
        $capturedCount = null;
        if ($view === 'new') {
            if ($session !== null) {
                $cache = Cache::store(config('mail-native.cache_store'));
                $key = 'andy-mail:unread:'.hash('sha256', $actor->id.'|'.$m.'|'.$session);
                $ids = $cache->get($key);
                if (! is_array($ids)) {
                    $capture = $this->json($this->workspace->folderSearch($this->request($actor, $m, ['query' => '', 'page' => 0, 'limit' => $limit, 'sort' => 'desc', 'unread_only' => true, 'capture_unread_session' => true]), $m, 'all_mail'));
                    $ids = $capture['unread_session_ids'] ?? null;
                    abort_unless(is_array($ids) && array_is_list($ids) && count($ids) <= 1000 && count(array_unique($ids)) === count($ids) && ! array_filter($ids, fn ($id) => ! is_string($id) || ! preg_match('/\A[a-f0-9]{32}\z/D', $id)), 503);
                    $cache->add($key, $ids, 7200);
                    $ids = $cache->get($key);
                    if (is_array($ids) && ($capture['total'] ?? null) === count($ids)) {
                        $capturedCount = count($ids);
                    }
                    abort_unless(is_array($ids), 503);
                }
                if ($m === SupportTriageAccess::mailbox() && $ids === ['omitted_support_v1' => true]) {
                    throw new MailNativeArchiveBusy;
                }
                $params['unread_session_ids'] = $ids;
            } else {
                $params['unread_only'] = true;
            }
            $data = $this->json($this->workspace->folderSearch($this->request($actor, $m, $params), $m, 'all_mail'));
        } else {
            $data = $this->json($this->workspace->folderSearch($this->request($actor, $m, $params), $m, $folder));
        }
        $rows = [];
        $seen = [];
        foreach (($data['items'] ?? []) as $row) {
            if ($folder === 'all_mail') {
                // The canonical mixed-folder result must name an original direction.
                // Never manufacture an inbox/sent identity or show a receipt as mail.
                abort_unless(is_array($row) && in_array($row['folder'] ?? null, ['inbox', 'sent'], true)
                    && is_string($row['id'] ?? null) && ! isset($seen[$row['id']]), 503);
                $seen[$row['id']] = true;
            } elseif (! is_array($row)) {
                continue;
            }
            $item = $this->map($row, $account, $folder === 'all_mail' ? $row['folder'] : $folder);
            if ($view === 'new' && ! $item['isNew'] && $session === null || $view === 'starred' && ! $item['isFlagged']) {
                continue;
            }
            $rows[] = $item;
        }

        $result = ['emails' => $rows, 'hasMore' => array_key_exists('next', $data) ? $data['next'] !== null : count($rows) === $limit, 'nextOffset' => $offset + $limit];
        if ($view === 'new' && $query === '' && $offset === 0) {
            if ($capturedCount !== null) {
                $result['unreadCount'] = $capturedCount;
            } elseif ($session === null && is_int($data['total'] ?? null) && $data['total'] >= 0
                && count($rows) === min($limit, $data['total']) && array_key_exists('next', $data)
                && $data['next'] === ($data['total'] > $limit ? 1 : null)) {
                $result['unreadCount'] = $data['total'];
            }
        }

        return $result;
    }

    public function list(User $actor, array $query): array
    {
        $accountId = (string) ($query['accountId'] ?? '');
        $accounts = $accountId !== '' ? [$this->account($actor, $accountId, false)] : $this->accounts($actor, false, null, true);
        $partial = $accountId === '' && $this->supportArchiveBusy;
        $view = (string) ($query['view'] ?? 'history');
        abort_unless(in_array($view, ['new', 'all', 'history', 'starred', 'sent', 'archive'], true), 422);
        $requestedFolder = $query['folder'] ?? '';
        $folder = 'inbox';
        if ($view !== 'new') {
            if ($view === 'sent' || $requestedFolder === 'sent') {
                $folder = 'sent';
            } elseif ($view === 'all' && $requestedFolder !== 'inbox') {
                $folder = 'all_mail';
            }
        }
        $offset = max(0, min(10000, (int) ($query['offset'] ?? 0)));
        $refresh = ($query['refresh'] ?? null) === 'true';
        $needle = $query['q'] ?? '';
        abort_unless(is_string($needle) && mb_strlen($needle) <= 200, 422);
        $session = $view === 'new' ? ($query['unreadSession'] ?? null) : null;
        abort_unless($session === null || is_string($session) && preg_match('/\A[a-f0-9]{32}\z/D', $session), 422);
        // A missing first capture is a terminal sentinel in the SAME atomic
        // per-source membership key, not an independent competing cache flag.
        $supportMembershipKey = $accountId === '' && $view === 'new' && $session !== null
            ? 'andy-mail:unread:'.hash('sha256', $actor->id.'|'.SupportTriageAccess::mailbox().'|'.$session) : null;
        $omitUncaptured = function () use ($supportMembershipKey): void {
            if ($supportMembershipKey === null) {
                return;
            }
            $cache = Cache::store(config('mail-native.cache_store'));
            $cache->add($supportMembershipKey, ['omitted_support_v1' => true], 7200);
            abort_unless(is_array($cache->get($supportMembershipKey)), 503);
        };
        if ($partial) {
            $omitUncaptured();
        }
        $omitted = $supportMembershipKey !== null
            && Cache::store(config('mail-native.cache_store'))->get($supportMembershipKey) === ['omitted_support_v1' => true];
        if ($omitted) {
            $accounts = array_values(array_filter($accounts, fn ($a) => $a['id'] !== SupportTriageAccess::mailbox()));
            $partial = true;
        }
        // An incomplete aggregate has no trustworthy cross-mailbox page offset.
        abort_if($partial && ($offset !== 0 || ! $accounts), 503);
        if ($view === 'archive' || ! $accounts) {
            return ['emails' => [], 'hasMore' => false, 'nextOffset' => 0] + ($partial ? ['bylPartialSupport' => true, 'bylPartialSupportAccountId' => SupportTriageAccess::mailbox()] : []);
        }
        if (count($accounts) === 1) {
            $result = $this->accountPage($actor, $accounts[0], $folder, $view, $offset, $needle, $session, $refresh);
            if (array_key_exists('unreadCount', $result)) {
                $result['bylUnreadCounts'] = [$accounts[0]['id'] => $result['unreadCount']];
                unset($result['unreadCount']);
            }

            if ($partial) {
                $result['bylPartialSupport'] = true;
                $result['bylPartialSupportAccountId'] = SupportTriageAccess::mailbox();
                $result['hasMore'] = false;
            }

            return $result;
        }
        // Merge mailbox pages by canonical date and identity. Fetch only the
        // bounded prefix needed for the requested global page, never drop later
        // mailboxes or falsely declare that the first 50 are all available.
        abort_unless($offset < 600, 422);
        $rows = [];
        $hasMore = false;
        $unreadCounts = [];
        foreach ($accounts as $account) {
            $accountOffset = 0;
            $i = 0;
            $mailboxRows = [];
            $mailboxCount = null;
            try {
                do {
                    $page = $this->accountPage($actor, $account, $folder, $view, $accountOffset, $needle, $session, $refresh);
                    if ($accountOffset === 0 && array_key_exists('unreadCount', $page)) {
                        $mailboxCount = $page['unreadCount'];
                    }
                    foreach ($page['emails'] as $item) {
                        $mailboxRows[$item['id']] = $item;
                    }
                    $next = $page['nextOffset'];
                    abort_unless($next > $accountOffset, 503);
                    $accountOffset = $next;
                    $i++;
                } while ($page['hasMore'] && $accountOffset < $offset + 50 && $i < 30);
            } catch (MailNativeArchiveBusy $error) {
                if ($accountId !== '' || $account['id'] !== SupportTriageAccess::mailbox() || $offset !== 0) {
                    throw $error;
                }
                $partial = true;
                $omitUncaptured();

                continue;
            }
            $rows += $mailboxRows;
            if ($mailboxCount !== null) {
                $unreadCounts[$account['id']] = $mailboxCount;
            }
            $hasMore = $hasMore || $page['hasMore'];
        }
        $rows = array_values($rows);
        usort($rows, fn ($a, $b) => strcmp($b['date'], $a['date']) ?: strcmp($a['id'], $b['id']));

        $result = ['emails' => array_slice($rows, $offset, 50), 'hasMore' => $hasMore || count($rows) > $offset + 50, 'nextOffset' => $offset + 50];
        if ($unreadCounts) {
            $result['bylUnreadCounts'] = $unreadCounts;
        }
        if ($partial) {
            $result['bylPartialSupport'] = true;
            $result['bylPartialSupportAccountId'] = SupportTriageAccess::mailbox();
            $result['hasMore'] = false;
        }

        return $result;
    }

    public function exact(User $actor, string $nativeId): array
    {
        abort_unless(preg_match('/\A([a-f0-9]{32})~([a-f0-9]{32})~(inbox|sent)\z/D', $nativeId, $parts), 404);
        $account = $this->account($actor, $parts[1], false);

        return [$account, $parts[2], $parts[3]];
    }

    public function detail(User $actor, string $nativeId, ?array &$timings = null): array
    {
        $started = hrtime(true);
        [$account,$message,$folder] = $this->exact($actor, $nativeId);
        $authorizedAt = hrtime(true);
        $m = $account['id'];
        $req = $this->request($actor, $m);
        $alias = $m === MailNativeGretaAliasScope::mailbox();
        if ($alias) {
            abort_unless($folder === 'inbox', 403);
            $scope = app(MailNativeGretaAliasScope::class);
            $data = $scope->detail($actor, $message);
            $target = $scope->replyTarget($actor, $message);
            $data['reply_target'] = $target['reply_target'] ?? null;
            $data['reply_target_error'] = $target === null ? 'unverified' : null;
            unset($data['reply_all_addresses'], $data['linked_orders'], $data['ticket_association']);
            $data['unread'] = false;
        } else {
            $greta = $this->isGreta($actor, $m);
            if ($folder === 'sent' && ! $greta) {
                $this->workspace->assertNativeSentMembership($req, $m, $message);
            }
            $response = $greta ? $this->greta->message($req, $folder, $message) : $this->workspace->message($req, $m, $message);
            $data = $this->json($response);
            // The raw body endpoint has no folder/read bit; the exact Sent proof above
            // (or delegated folder-specific endpoint) makes Sent permanently read-only.
            if ($folder === 'sent') {
                $data['unread'] = false;
            }
            if ($timings !== null) {
                $timings = MailNativeDetailTiming::canonical($response->headers->get('Server-Timing'));
            }
        }
        $originalAt = hrtime(true);
        abort_if(isset($data['id']) && $data['id'] !== $message, 503);
        // Canonical exact-message routes authenticate the requested key; raw detail itself omits the database ID.
        $data['id'] = $message;
        $email = $this->map($data, $account, $folder);
        // Use only the authoritative inert HTML projection; raw source never reaches this renderer.
        $email['bodyText'] = (string) ($data['text'] ?? '');
        $email['bodyHtml'] = ($data['html_not_rendered'] ?? null) === false && is_string($data['body_html'] ?? null) && strlen($data['body_html']) <= 500000 ? $data['body_html'] : null;
        $email['remoteImages'] = [];
        $email['relatedEmails'] = [];
        // Only the canonical parser may choose a reply address. Missing or conflicting
        // header evidence is not a license to use From as a fallback.
        $target = $data['reply_target'] ?? null;
        $self = mb_strtolower($account['email']);
        $sender = $account['id'] === SupportTriageAccess::mailbox() ? mb_strtolower(VitaSupportOutbox::ADDRESS) : $self;
        $verified = is_string($target) && filter_var($target, FILTER_VALIDATE_EMAIL)
            && array_key_exists('reply_target_error', $data) && $data['reply_target_error'] === null;
        $selfTarget = $verified && in_array(mb_strtolower($target), [$self, $sender], true);
        $email['bylReplyTarget'] = $verified && ! $selfTarget ? $target : null;
        $email['bylReplyError'] = $email['bylReplyTarget'] === null
            ? ($selfTarget ? 'reply_target_self' : 'reply_target_unverified') : null;
        $addresses = $data['reply_all_addresses'] ?? null;
        $email['bylReplyAll'] = [];
        if ($email['bylReplyTarget'] !== null && is_array($addresses) && array_is_list($addresses) && count($addresses) <= 20) {
            foreach (array_merge([$email['bylReplyTarget']], $addresses) as $address) {
                if (! is_string($address) || ! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                    $email['bylReplyAll'] = [];
                    break;
                }
                $key = mb_strtolower($address);
                if ($key !== $self && $key !== $sender) {
                    $email['bylReplyAll'][$key] = $address;
                }
            }
            $email['bylReplyAll'] = array_values($email['bylReplyAll']);
        }
        $email['bylCustomerAvailable'] = config('byl_mail_center.customer_communication_enabled') === true && ! $alias && ! $this->isGreta($actor, $m);
        $email['bylConversationAvailable'] = config('byl_mail_center.conversation_enabled') === true && ! $alias && ! $this->isGreta($actor, $m);

        $email['bylCanManageBusiness'] = MailNativeBusiness::allowed($actor, $m) && $folder === 'inbox' && $actor->can('orders.view') && $actor->hasPermission('customers.operate');
        // The same freshly authorized inbox detail already proves source identity.
        // Bundle only read-only business data; all independent actions still
        // use their existing fresh source and authorization/revision checks.
        if ($email['bylCanManageBusiness']) {
            try {
                $email['bylBusinessOverview'] = app(MailNativeBusiness::class)->overviewFromVerifiedSource($actor, $m, $message, $data);
            } catch (\Throwable) {
                $email['bylBusinessOverview'] = [
                    'orders' => ['state' => 'unavailable', 'canLink' => false],
                    'recommend' => ['state' => 'unavailable'],
                    'tickets' => ['state' => 'unavailable'],
                ];
            }
        }
        $email['bylOrders'] = [];
        // Same canonical order scope already enforced by MailOrderLinks. Re-check each bound root,
        // and reuse the order detail's existing cached-only TrackingProgress projection.
        if ($actor->can('orders.view')) {
            foreach ((array) ($data['linked_orders'] ?? []) as $linked) {
                if (! is_array($linked) || ! is_numeric($linked['id'] ?? null)) {
                    continue;
                }
                try {
                    $order = Order::query()
                        ->whereNull('archived_at')->whereNull('fulfillment_parent_id')->find((int) $linked['id']);
                    if (! $order) {
                        continue;
                    }
                    KolOrderAccessScope::authorize($actor, $order);
                    $order->load(['shipment.billingEvidence', 'shipment.warehouse', 'fulfillmentChildren.shipment.billingEvidence', 'fulfillmentChildren.shipment.warehouse']);
                    $linked['url'] = MailNativeSession::ERP_ORIGIN.route('orders.show', $order, false);
                    $linked['shipping'] = TrackingProgress::detail($order);
                    $email['bylOrders'][] = $linked;
                } catch (\Throwable) {
                    // A failed business projection cannot hide an otherwise authorized mail.
                    $email['bylBusinessUnavailable'] = true;
                }
            }
        }
        $ticket = $data['ticket_association'] ?? null;
        $email['bylTicket'] = is_array($ticket) ? ['tickets' => array_values((array) ($ticket['tickets'] ?? []))] : null;
        if (isset($email['bylTicket']['tickets'])) {
            foreach ($email['bylTicket']['tickets'] as &$linkedTicket) {
                if (is_array($linkedTicket) && is_numeric($linkedTicket['id'] ?? null)) {
                    $linkedTicket['url'] = MailNativeSession::ERP_ORIGIN.route('ticket-os.show', ['ticket' => (int) $linkedTicket['id']], false);
                }
            }
        }
        unset($linkedTicket);
        $email['attachments'] = array_values(array_map(fn ($a) => ['id' => $nativeId.'~'.(string) ($a['part'] ?? ''), 'filename' => (string) ($a['name'] ?? 'attachment'), 'contentType' => 'application/octet-stream', 'size' => null, 'downloadable' => true], array_filter((array) ($data['attachments'] ?? []), fn ($a) => is_array($a) && preg_match('/\A[1-9][0-9]{0,5}\z/D', (string) ($a['part'] ?? '')))));

        if ($timings !== null) {
            $timings += [
                'mail_native_acl' => ($authorizedAt - $started) / 1e6,
                'mail_native_original' => ($originalAt - $authorizedAt) / 1e6,
                'mail_native_projection' => (hrtime(true) - $originalAt) / 1e6,
            ];
        }

        return ['email' => $email];
    }

    /** Exact RFC members, authorised by the existing original-message route.
     * Business-related and customer-history rows never become RFC members.
     */
    public function conversation(User $actor, string $nativeId, int $page): array
    {
        [$account,$message,$folder] = $this->exact($actor, $nativeId);
        $m = $account['id'];
        abort_unless($m !== MailNativeGretaAliasScope::mailbox() && ! $this->isGreta($actor, $m) && $page >= 0 && $page <= 50, 403);
        $this->detail($actor, $nativeId);
        $data = $this->json($this->workspace->conversation($this->request($actor, $m, ['page' => $page]), $m, $message));
        $items = [];
        foreach ($data['items'] as $row) {
            $items[] = $this->map($row, $account, $row['folder']);
        }
        usort($items, fn ($a, $b) => strcmp($a['date'], $b['date']) ?: strcmp($a['id'], $b['id']));

        return ['items' => $items, 'memberIds' => $data['member_ids'], 'total' => $data['total'], 'next' => $data['next'], 'complete' => $data['complete'],
            'outgoing' => array_map(fn ($x) => ['jobId' => $x['job_id'], 'sourceMessageId' => $x['source_id'], 'date' => gmdate('c', $x['accepted_at']), 'state' => 'accepted'], $data['outgoing'])];
    }

    public function customer(User $actor, string $nativeId, array $query): array
    {
        [$account,$message] = $this->exact($actor, $nativeId);
        $m = $account['id'];
        abort_unless($m !== MailNativeGretaAliasScope::mailbox() && ! $this->isGreta($actor, $m), 403);
        $this->detail($actor, $nativeId);
        $data = $this->json($this->workspace->customerCommunication($this->request($actor, $m, [
            'kind' => 'archive', 'page' => $query['page'] ?? 0, 'address' => $query['address'] ?? null,
        ]), $m, $message));
        $items = [];
        foreach ($data['items'] as $row) {
            $items[] = $this->map($row, $account, $row['folder']);
        }

        return ['items' => $items, 'choices' => $data['choices'], 'address' => $data['address'], 'next' => $data['next'],
            'complete' => $data['complete'], 'total' => $data['total'],
            'outgoing' => array_map(fn ($x) => ['jobId' => $x['job_id'], 'sourceMessageId' => $x['source_id'], 'date' => gmdate('c', $x['accepted_at']), 'subject' => $x['subject'], 'state' => 'accepted'], $data['outgoing'])];
    }

    public function sync(User $actor, string $mailbox, string $folder, string $method): array
    {
        $account = $this->account($actor, $mailbox, false);
        abort_unless(in_array($folder, $account['bylSyncFolders'] ?? [], true) && in_array($method, ['GET', 'POST'], true), 403);
        $result = $this->workspace->sync($this->request($actor, $mailbox, [], $method), $mailbox, $folder);
        $status = $result->getStatusCode();
        abort_unless($status === ($method === 'POST' ? 202 : 200), in_array($status, [400, 403, 404, 409, 422], true) ? $status : 503);
        $data = json_decode($result->getContent(), true);
        abort_unless(is_array($data) && in_array($data['state'] ?? null, ['not_started', 'queued', 'running', 'idle', 'failed', 'interrupted'], true), 503);

        // Return timing/state evidence only, never raw provider error strings.
        return ['state' => $data['state'], 'requested' => is_int($data['requested'] ?? null) ? $data['requested'] : null,
            'completed' => is_int($data['completed'] ?? null) ? $data['completed'] : null,
            'pendingCount' => is_int($data['pending_count'] ?? null) ? $data['pending_count'] : null,
            'messageCount' => is_int($data['message_count'] ?? null) ? $data['message_count'] : null];
    }

    public function state(User $actor, string $nativeId, array $patch): array
    {
        [$account,$message,$folder] = $this->exact($actor, $nativeId);
        abort_unless(($account['access']['canWrite'] ?? false) && $folder === 'inbox', 403);
        abort_unless($patch && array_diff(array_keys($patch), ['isRead', 'isNew', 'isFlagged']) === [], 403);
        $m = $account['id'];
        $this->detail($actor, $nativeId);
        if (array_key_exists('isRead', $patch)) {
            abort_unless(is_bool($patch['isRead']), 422);
            $this->json($this->workspace->markRead($this->request($actor, $m, ['read' => $patch['isRead']]), $m, $message));
        }
        if (array_key_exists('isFlagged', $patch)) {
            abort_unless(is_bool($patch['isFlagged']), 422);
            $this->json($this->workspace->star($this->request($actor, $m, ['starred' => $patch['isFlagged']]), $m, $message));
        }

        return $this->detail($actor, $nativeId);
    }

    public function ticketDetail(User $actor, string $nativeId, int $ticket): array
    {
        abort_unless(SupportTriageAccess::allows($actor), 403);
        [$account,$message,$folder] = $this->exact($actor, $nativeId);
        abort_unless($folder === 'inbox' && SupportTriageAccess::allows($actor) && $account['id'] === SupportTriageAccess::mailbox(), 403);
        // First prove the original mail is still available through the canonical read service.
        $this->detail($actor, $nativeId);

        return app(SupportMailTicketPreview::class)->detail($actor, $account['id'], $message, $ticket);
    }

    public function attachment(User $actor, string $nativeId, string $part): Response
    {
        abort_unless(preg_match('/\A[1-9][0-9]{0,5}\z/D', $part), 404);
        [$account,$message,$folder] = $this->exact($actor, $nativeId);
        $m = $account['id'];
        $req = $this->request($actor, $m);

        if ($m === MailNativeGretaAliasScope::mailbox()) {
            abort_unless($folder === 'inbox' && app(MailNativeGretaAliasScope::class)->profile($actor) !== null && class_exists(GretaAliasController::class), 403);

            return app(GretaAliasController::class)->attachment($req, $message, $part);
        }

        return $this->isGreta($actor, $m) ? $this->greta->attachment($req, $folder, $message, $part) : $this->workspace->attachment($req, $m, $message, $part);
    }
}
