<?php

namespace App\Modules\Logistics\Application\ShipOut;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class MorePlusRestockController
{
    private function safe(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (RuntimeException $e) {
            // Preserve authorization/404/409 HTTP exceptions, redact all provider failures.
            if ($e instanceof HttpExceptionInterface) {
                throw $e;
            }
            $code = preg_match('/^(MP|SHIPOUT)_[A-Z_]+$/D', $e->getMessage()) ? $e->getMessage() : 'MP_RESTOCK_OPERATION_FAILED';
            throw ValidationException::withMessages(['inbound' => $code]);
        }
    }

    public function status(int $id, MorePlusRestockDocuments $s)
    {
        return $this->safe(fn () => response()->json($s->status($id)));
    }

    public function preview(int $id, MorePlusRestockPreflight $s)
    {
        return $this->safe(fn () => response()->json($s->preview($id)));
    }

    public function bind(Request $request, int $id, MorePlusExistingInbound $s)
    {
        $v = $request->validate(['snapshot_hash' => 'required|regex:/^[a-f0-9]{64}$/', 'payload_hash' => 'required|regex:/^[a-f0-9]{64}$/', 'acknowledged' => 'accepted']);

        return $this->safe(fn () => response()->json($s->bind($id, $v['snapshot_hash'], $v['payload_hash'], (int) $request->user()->getAuthIdentifier())));
    }

    public function registerSku(Request $request, int $id, MorePlusRestockSubmission $s)
    {
        $v = $request->validate(['snapshot_hash' => 'required|regex:/^[a-f0-9]{64}$/', 'defaults_hash' => 'required|regex:/^[a-f0-9]{64}$/',
            'sku' => 'required|regex:/^[A-Za-z0-9._-]{1,40}$/', 'confirmation' => 'required|same:sku', 'profile' => 'required|array|max:12', 'acknowledged' => 'accepted']);

        return $this->safe(fn () => response()->json($s->sku($id, $v['snapshot_hash'], $v['sku'], $v['defaults_hash'], $v['profile'], (int) $request->user()->getAuthIdentifier()), 202));
    }

    public function submit(Request $request, int $id, MorePlusRestockSubmission $s)
    {
        $v = $request->validate(['snapshot_hash' => 'required|regex:/^[a-f0-9]{64}$/', 'payload_hash' => 'required|regex:/^[a-f0-9]{64}$/',
            'confirmation' => 'required|string|max:50', 'acknowledged' => 'accepted']);
        abort_unless(DB::table('independent_restock_orders')->where('id', $id)->value('reference') === $v['confirmation'], 409);

        return $this->safe(fn () => response()->json($s->inbound($id, $v['snapshot_hash'], $v['payload_hash'], (int) $request->user()->getAuthIdentifier()), 202));
    }

    public function blue(Request $request, int $id, MorePlusRestockDocuments $s)
    {
        return $this->safe(fn () => response()->json($s->blue($id, $request->user()), 202));
    }

    public function carton(int $id, MorePlusRestockDocuments $s)
    {
        return $this->safe(fn () => response($s->carton($id), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="MOREPLUS-TEST-ONLY-'.$id.'-official.pdf"', 'Cache-Control' => 'private, no-store']));
    }

    public function download(int $id, MorePlusRestockDocuments $s)
    {
        return $this->safe(function () use ($id, $s) {
            $r = $s->download($id);
            if ($r['status'] !== 'ready') {
                return response()->json($r, 202)->header('Retry-After', '15');
            }

            return response($r['zip'], 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="MOREPLUS-TEST-ONLY-'.$id.'.zip"', 'Cache-Control' => 'private, no-store']);
        });
    }
}
