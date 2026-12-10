<?php

namespace App\Modules\B2b\Experience\Controllers;

use App\Modules\B2b\Application\PriceBookService;
use App\Modules\B2b\Application\Wallet\DropshippingWallet;
use App\Modules\B2b\Application\Wallet\WalletStatement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

final class WalletController
{
    public function __construct(private readonly PriceBookService $prices, private readonly DropshippingWallet $wallet) {}

    private function access(Request $r): bool
    {
        $u = $r->user();
        $finance = $u->can('accounting.view') && $u->can('b2b.wallet.finance');
        abort_unless($u->is_active && ($u->can('b2b.view') || $finance), 403);
        abort_unless(config('b2b_wallet.enabled') && (app()->environment('testing') || config('b2b_wallet.dispatch_enabled')), 404);

        return $finance;
    }

    public function index(Request $r)
    {
        $finance = $this->access($r);
        $books = DB::table('b2b_price_books as b')->join('companies as c', 'c.id', '=', 'b.company_id')->where('b.kind', 'dealer')->whereNull('c.archived_at')
            ->whereNotNull('b.published_revision_id')->orderBy('c.name')->get(['b.*', 'c.name']);
        $visible = [];
        foreach ($books as $b) {
            if (! $finance && ! $this->prices->canView($r->user(), $b)) {
                continue;
            }
            $rev = $this->prices->revision($b);
            if (($rev?->payload['policy']['price_mode'] ?? null) !== 'dropshipping' && ! DB::table('b2b_wallet_accounts')->where('company_id', $b->company_id)->exists()) {
                continue;
            }
            $visible[] = ['id' => $b->id, 'title' => $b->name];
        }
        $d = $r->validate(['book' => 'nullable|integer|min:1']);
        $book = isset($d['book']) ? (int) $d['book'] : null;
        $summary = null;
        $products = [];
        $canOrder = false;
        if ($book !== null) {
            abort_unless(collect($visible)->contains(fn ($b) => (int) $b['id'] === $book), 404);
            $summary = $this->wallet->summary($r->user(), $book);
            $b = $this->prices->book($book);
            $canOrder = $this->prices->canEdit($r->user(), $b) && ($this->prices->revision($b)?->payload['policy']['price_mode'] ?? null) === 'dropshipping';
            if ($canOrder) {
                $rev = $this->prices->revision($b);
                $products = array_map(fn ($v) => array_intersect_key($v, array_flip(['product_id', 'sku', 'name', 'unit_price'])), $this->prices->effectivePayload($b, $rev)['rows']);
            }
        }

        return Inertia::render('B2b/Wallet', ['books' => $visible, 'book' => $book, 'summary' => $summary, 'canFinance' => $finance, 'canOrder' => $canOrder, 'products' => $products]);
    }

    public function statement(Request $r, int $book)
    {
        $this->access($r);

        return app(WalletStatement::class)->download($this->wallet->staffStatement($r->user(), $book));
    }

    public function open(Request $r, int $book)
    {
        abort_unless($this->access($r), 403);

        return response()->json(['account_id' => $this->wallet->open($r->user(), $book)], 201);
    }

    public function recharge(Request $r, int $book)
    {
        abort_unless($this->access($r), 403);
        $d = $r->validate(['amount' => ['required', 'string', 'regex:/^\d{1,8}(?:\.\d{1,2})?$/D'], 'bank_account_code' => 'required|string|max:60', 'bank_reference' => 'required|string|max:128', 'received_on' => 'required|date_format:Y-m-d', 'note' => 'required|string|max:500', 'confirmed' => 'accepted', 'receipt' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:8192']);
        $s = $this->wallet->summary($r->user(), $book);
        abort_unless($s['account'], 409, '请先开通预存账户。');
        $id = $this->wallet->recharge($r->user(), $s['account']['id'], $d['amount'], $d['bank_account_code'], $d['bank_reference'], $d['received_on'], $d['note'], $r->file('receipt'));

        return response()->json(['entry_id' => $id], 201);
    }

    public function createOrder(Request $r, int $book)
    {
        $this->access($r);
        $d = $r->validate([
            'reference' => 'required|string|max:64', 'address' => 'required|array:recipient_name,phone,email,country,province_state,city,address_line_1,address_line_2,postal_code,recipient_customs_id',
            'address.recipient_name' => 'required|string|max:255', 'address.phone' => 'required|string|max:64', 'address.email' => 'nullable|email|max:255', 'address.country' => 'required|string|max:128', 'address.province_state' => 'required|string|max:128', 'address.city' => 'required|string|max:128', 'address.address_line_1' => 'required|string|max:255', 'address.address_line_2' => 'nullable|string|max:255', 'address.postal_code' => 'required|string|max:32', 'address.recipient_customs_id' => 'nullable|string|max:128',
            'items' => 'required|array|min:1|max:50', 'items.*' => 'required|array:product_id,quantity', 'items.*.product_id' => 'required|integer|min:1|distinct', 'items.*.quantity' => 'required|integer|min:1|max:1000',
        ]);
        $order = $this->wallet->createOrder($r->user(), $book, $d['address'], $d['items'], $d['reference']);

        return response()->json(['id' => $order->id, 'state' => $order->state, 'order_id' => $order->order_id], 201);
    }

    public function orderAction(Request $r, int $book, int $order, string $action)
    {
        $finance = $this->access($r);
        $d = $r->validate(['reason' => 'required|string|min:3|max:500', 'confirmed' => 'accepted']);
        if ($action === 'refund') {
            abort_unless($finance, 403);
            $result = $this->wallet->refund($r->user(), $book, $order, $d['reason']);
        } else {
            $result = $this->wallet->cancel($r->user(), $book, $order, $d['reason']);
        }

        return response()->json($result);
    }

    public function reverse(Request $r, int $book, int $entry)
    {
        abort_unless($this->access($r), 403);
        $d = $r->validate(['reason' => 'required|string|min:3|max:500', 'confirmed' => 'accepted']);

        return response()->json($this->wallet->reverseRecharge($r->user(), $book, $entry, $d['reason']));
    }

    public function receipt(Request $r, int $book, int $entry)
    {
        abort_unless($this->access($r), 403);
        [$path,$name] = $this->wallet->receipt($r->user(), $book, $entry);

        return Storage::disk('local')->download($path, $name, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function portal(Request $r, int $book)
    {
        abort_unless($this->access($r), 403);
        $d = $r->validate(['revoke' => 'required|boolean', 'confirmed' => 'accepted']);

        return response()->json($this->wallet->issuePortal($r->user(), $book, $d['revoke']))->header('Cache-Control', 'private, no-store');
    }
}
