<?php

namespace App\Modules\B2b\Experience\Controllers;

use App\Modules\B2b\Application\Wallet\DropshippingWallet;
use App\Modules\B2b\Application\Wallet\WalletStatement;
use Illuminate\Http\Request;

final class WalletPortalController
{
    public function __construct(private readonly DropshippingWallet $wallet) {}

    private function enabled(): void
    {
        abort_unless(config('b2b_wallet.enabled') && (app()->environment('testing') || config('b2b_wallet.dispatch_enabled')), 404);
    }

    public function page(Request $r)
    {
        $this->enabled();
        $s = $r->session()->get('b2b_wallet_portal');
        $data = null;
        if (is_array($s) && ($s['until'] ?? 0) > time()) {
            $data = $this->wallet->portalData((int) $s['id'], (string) $s['digest']);
        }
        if (! $data) {
            $r->session()->forget('b2b_wallet_portal');
        }

        return response()->view('b2b.wallet-portal', ['wallet' => $data])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function statement(Request $r)
    {
        $this->enabled();
        $s = $r->session()->get('b2b_wallet_portal');
        abort_unless(is_array($s) && ($s['until'] ?? 0) > time() && isset($s['id'],$s['digest']), 403);

        return app(WalletStatement::class)->download($this->wallet->customerStatement((int) $s['id'], (string) $s['digest']));
    }

    public function login(Request $r)
    {
        $this->enabled();
        $r->session()->forget('b2b_wallet_portal');
        $code = $r->input('access_code');
        $a = is_string($code) ? $this->wallet->portalLogin(trim($code)) : null;
        if (! $a) {
            return redirect()->route('b2b.wallet.portal')->with('wallet_error', 'Invalid or expired access code.');
        }
        $r->session()->regenerate();
        $r->session()->put('b2b_wallet_portal', ['id' => $a->id, 'digest' => $a->portal_digest, 'until' => time() + 8 * 3600]);

        return redirect()->route('b2b.wallet.portal')->header('Cache-Control', 'private, no-store');
    }

    public function logout(Request $r)
    {
        $r->session()->forget('b2b_wallet_portal');

        return redirect()->route('b2b.wallet.portal');
    }
}
