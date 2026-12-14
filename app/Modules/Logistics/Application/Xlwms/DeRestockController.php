<?php

namespace App\Modules\Logistics\Application\Xlwms;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class DeRestockController
{
    private function safe(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (RuntimeException $e) {
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }
            throw ValidationException::withMessages(['inbound' => preg_match('/^(DE_RESTOCK|OMS)_[A-Z_]+$/D', $e->getMessage()) ? $e->getMessage() : 'DE_RESTOCK_OPERATION_FAILED']);
        }
    }

    public function status(int $id, DeRestockDocuments $s)
    {
        return $this->safe(fn () => response()->json($s->status($id)));
    }

    public function preview(int $id, DeRestockPreflight $s)
    {
        return $this->safe(fn () => response()->json($s->preview($id)));
    }

    public function bind(Request $r, int $id, DeRestockExistingInbound $s)
    {
        $v = $r->validate(['snapshot_hash' => 'required|regex:/^[a-f0-9]{64}$/', 'payload_hash' => 'required|regex:/^[a-f0-9]{64}$/', 'acknowledged' => 'accepted']);

        return $this->safe(fn () => response()->json($s->bind($id, $v['snapshot_hash'], $v['payload_hash'], (int) $r->user()->getAuthIdentifier())));
    }

    public function registerSku(Request $r, int $id, DeRestockSubmission $s)
    {
        $v = $r->validate(['snapshot_hash' => 'required|regex:/^[a-f0-9]{64}$/', 'defaults_hash' => 'required|regex:/^[a-f0-9]{64}$/', 'sku' => 'required|regex:/^[A-Za-z0-9._-]{1,100}$/', 'confirmation' => 'required|same:sku', 'profile' => 'required|array|max:10', 'acknowledged' => 'accepted']);

        return $this->safe(fn () => response()->json($s->sku($id, $v['snapshot_hash'], $v['sku'], $v['defaults_hash'], $v['profile'], (int) $r->user()->getAuthIdentifier()), 202));
    }

    public function submit(Request $r, int $id, DeRestockSubmission $s)
    {
        $v = $r->validate(['snapshot_hash' => 'required|regex:/^[a-f0-9]{64}$/', 'payload_hash' => 'required|regex:/^[a-f0-9]{64}$/', 'confirmation' => 'required|string|max:100', 'acknowledged' => 'accepted', 'loose_cartons' => 'accepted']);
        abort_unless(DB::table('independent_restock_orders')->where('id', $id)->value('reference') === $v['confirmation'], 409);

        return $this->safe(fn () => response()->json($s->inbound($id, $v['snapshot_hash'], $v['payload_hash'], (int) $r->user()->getAuthIdentifier()), 202));
    }

    public function blue(Request $r, int $id, DeRestockDocuments $s)
    {
        return $this->safe(fn () => response()->json($s->blue($id, $r->user()), 202));
    }

    public function carton(int $id, DeRestockDocuments $s)
    {
        return $this->pdf($id, $s, false);
    }

    public function sku(int $id, DeRestockDocuments $s)
    {
        return $this->pdf($id, $s, true);
    }

    private function pdf(int $id, DeRestockDocuments $s, bool $sku)
    {
        return $this->safe(fn () => response($s->original($id, $sku), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="DE-TEST-ONLY-'.$id.($sku ? '-SKU-expanded' : '-carton').'.pdf"', 'Cache-Control' => 'private, no-store']));
    }

    public function download(int $id, DeRestockDocuments $s)
    {
        return $this->safe(function () use ($id, $s) {
            $r = $s->download($id);
            if ($r['status'] !== 'ready') {
                return response()->json($r, 202)->header('Retry-After', '15');
            }

            return response($r['zip'], 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="DE-TEST-ONLY-'.$id.'.zip"', 'Cache-Control' => 'private, no-store']);
        });
    }
}
