<?php

namespace App\Modules\B2b\Experience\Controllers;

use App\Modules\B2b\Application\PriceBookService;
use App\Modules\B2b\Application\Wallet\DropshippingWallet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            if (($rev?->payload['policy']['price_mode'] ?? null) !== 'dropshipping') {
                continue;
            }
            $visible[] = ['id' => $b->id, 'title' => $b->name];
        }
        $d = $r->validate(['book' => 'nullable|integer|min:1']);
        $book = isset($d['book']) ? (int) $d['book'] : null;
        $summary = null;
        if ($book !== null) {
            abort_unless(collect($visible)->contains(fn ($b) => (int) $b['id'] === $book), 404);
            $summary = $this->wallet->summary($r->user(), $book);
        }

        return Inertia::render('B2b/Wallet', ['books' => $visible, 'book' => $book, 'summary' => $summary, 'canFinance' => $finance]);
    }

    public function open(Request $r, int $book)
    {
        abort_unless($this->access($r), 403);

        return response()->json(['account_id' => $this->wallet->open($r->user(), $book)], 201);
    }

    public function recharge(Request $r, int $book)
    {
        abort_unless($this->access($r), 403);
        $d = $r->validate(['amount' => ['required', 'string', 'regex:/^\d{1,8}(?:\.\d{1,2})?$/D'], 'bank_account_code' => 'required|string|max:60', 'bank_reference' => 'required|string|max:128', 'received_on' => 'required|date_format:Y-m-d', 'note' => 'required|string|max:500', 'confirmed' => 'accepted']);
        $s = $this->wallet->summary($r->user(), $book);
        abort_unless($s['account'], 409, '请先开通预存账户。');
        $id = $this->wallet->recharge($r->user(), $s['account']['id'], $d['amount'], $d['bank_account_code'], $d['bank_reference'], $d['received_on'], $d['note']);

        return response()->json(['entry_id' => $id], 201);
    }
}
