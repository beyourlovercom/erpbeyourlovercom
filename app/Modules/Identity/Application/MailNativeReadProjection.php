<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Experience\Controllers\GretaAndyReadController;
use App\Modules\Identity\Experience\Controllers\MailboxWorkspaceController;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Logistics\Application\TrackingProgress;
use App\Modules\Orders\Application\KolOrderAccessScope;
use App\Modules\Orders\Infrastructure\Models\Order;
use App\Modules\Support\Application\SupportMailTicketPreview;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/** No native mailbox database, no sync, no mutation. Uses exact canonical controller and its existing gates. */
final class MailNativeReadProjection
{
    public function __construct(private readonly MailboxWorkspaceController $workspace, private readonly GretaAndyReadController $greta) {}

    public function accounts(User $actor): array
    {
        [$state,$rows] = $this->workspace->nativeDirectoryRows($actor);
        if (GretaAndyReadController::allows($actor)) {
            $id = (string) config('byl_mail_center.workspace_mailbox');
            if (preg_match('/\A[a-f0-9]{32}\z/D', $id)) {
                $rows[] = ['id' => $id, 'address' => 'andy@beyourlover.com', 'enabled' => true, 'greta' => true];
            }
        }
        abort_if($state === 'offline' && ! $rows, 503);
        $items = [];
        foreach ($rows as $row) {
            if (($row['enabled'] ?? false) !== true || ! preg_match('/\A[a-f0-9]{32}\z/D', (string) ($row['id'] ?? ''))) {
                continue;
            }
            $items[$row['id']] = ['id' => $row['id'], 'email' => $row['address'], 'provider' => 'byl', 'status' => 'connected', 'unreadCount' => 0, 'totalCount' => 0,
                'syncEnabled' => false, 'idleEnabled' => false, 'access' => ['role' => 'shared', 'isShared' => true, 'canRead' => true, 'canWrite' => false, 'canSend' => false, 'canDelete' => false, 'canDownloadAttachments' => true, 'sources' => []]];
        }

        return array_values($items);
    }

    private function account(User $actor, string $id): array
    {
        foreach ($this->accounts($actor) as $account) {
            if ($account['id'] === $id) {
                return $account;
            }
        }
        abort(403);
    }

    private function request(User $actor, string $mailbox, array $params = []): Request
    {
        $req = Request::create('/native-mail-read', 'POST', $params);
        $req->setUserResolver(fn () => $actor);
        $route = new Route(['POST'], 'native-mail-read/{mailbox}', fn () => null);
        $route->bind(Request::create('/native-mail-read/'.$mailbox));
        $req->setRouteResolver(fn () => $route);

        return $req;
    }

    private function json(Response $res): array
    {
        abort_unless($res->getStatusCode() === 200, in_array($res->getStatusCode(), [403, 404, 422], true) ? $res->getStatusCode() : 503);
        $decoded = json_decode($res->getContent(), true);
        abort_unless(is_array($decoded), 503);

        return $decoded;
    }

    private function isGreta(User $actor, string $mailbox): bool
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
            'hasAttachment' => (int) ($row['files'] ?? 0) > 0, 'snippet' => (string) ($row['snippet'] ?? ''),
            'account' => ['id' => $account['id'], 'email' => $account['email'], 'provider' => 'byl']];
    }

    public function list(User $actor, array $query): array
    {
        $accountId = (string) ($query['accountId'] ?? '');
        $accounts = $accountId !== '' ? [$this->account($actor, $accountId)] : $this->accounts($actor);
        $view = (string) ($query['view'] ?? 'history');
        $folder = ($view === 'sent' || ($query['folder'] ?? '') === 'sent') ? 'sent' : 'inbox';
        $offset = max(0, min(10000, (int) ($query['offset'] ?? 0)));
        $limit = 50;
        $rows = [];
        if ($view === 'archive') {
            return ['emails' => [], 'hasMore' => false, 'nextOffset' => 0];
        }
        foreach ($accounts as $account) {
            $m = $account['id'];
            if ($this->isGreta($actor, $m)) {
                // Existing read-only delegation only, never impersonate Andy.
                if ($offset !== 0 || ! empty($query['q'])) {
                    continue;
                }
                $data = $this->json($this->greta->folder($this->request($actor, $m), $folder));
            } else {
                $req = $this->request($actor, $m, ['query' => (string) ($query['q'] ?? ''), 'page' => intdiv($offset, $limit), 'limit' => $limit, 'sort' => 'desc']);
                $data = $this->json($this->workspace->folderSearch($req, $m, $folder));
            }
            foreach (($data['items'] ?? []) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $item = $this->map($row, $account, $folder);
                if ($view === 'new' && ! $item['isNew'] || $view === 'starred' && ! $item['isFlagged']) {
                    continue;
                }
                $rows[] = $item;
            }
        }
        usort($rows, fn ($a, $b) => strcmp($b['date'], $a['date']));

        return ['emails' => array_slice($rows, 0, $limit), 'hasMore' => count($accounts) === 1 && count($rows) === $limit, 'nextOffset' => $offset + $limit];
    }

    private function exact(User $actor, string $nativeId): array
    {
        abort_unless(preg_match('/\A([a-f0-9]{32})~([a-f0-9]{32})~(inbox|sent)\z/D', $nativeId, $parts), 404);
        $account = $this->account($actor, $parts[1]);

        return [$account, $parts[2], $parts[3]];
    }

    public function detail(User $actor, string $nativeId): array
    {
        [$account,$message,$folder] = $this->exact($actor, $nativeId);
        $m = $account['id'];
        $req = $this->request($actor, $m);
        $data = $this->json($this->isGreta($actor, $m) ? $this->greta->message($req, $folder, $message) : $this->workspace->message($req, $m, $message));
        abort_if(isset($data['id']) && $data['id'] !== $message, 503);
        // Canonical exact-message routes authenticate the requested key; raw detail itself omits the database ID.
        $data['id'] = $message;
        $email = $this->map($data, $account, $folder);
        // R2 safe text rendering. Rich HTML/cid and external images remain off until T11 sanitizer verification.
        $email['bodyText'] = (string) ($data['text'] ?? '');
        $email['bodyHtml'] = null;
        $email['remoteImages'] = [];
        $email['relatedEmails'] = [];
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

        return ['email' => $email];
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

        return $this->isGreta($actor, $m) ? $this->greta->attachment($req, $folder, $message, $part) : $this->workspace->attachment($req, $m, $message, $part);
    }
}
