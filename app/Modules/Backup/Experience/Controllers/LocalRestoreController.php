<?php

namespace App\Modules\Backup\Experience\Controllers;

use App\Modules\Backup\Application\LocalRestoreWorkflow;
use App\Modules\Backup\Application\RestoreFailure;
use App\Modules\Backup\Experience\RestoreOperatorGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Synthetic local candidate only. No route is enabled on deployed ERP. */
final readonly class LocalRestoreController
{
    public function __construct(private LocalRestoreWorkflow $workflow, private RestoreOperatorGuard $guard) {}

    private function actor(Request $request, bool $fresh = true): int
    {
        if (! app()->environment('testing') || config('backup.restore.synthetic_local_enabled') !== true
            || ! in_array($request->server('REMOTE_ADDR'), ['127.0.0.1','::1'], true)
            || ! in_array($request->getHost(), ['127.0.0.1','localhost','::1'], true)) {
            throw new RestoreFailure('restore_target_disabled');
        }
        return $this->guard->assertAuthorized($request, $fresh);
    }

    private function respond(callable $action, int $status = 200): JsonResponse
    {
        try {
            return response()->json($action(), $status)->header('Cache-Control', 'no-store, private');
        } catch (RestoreFailure $e) {
            $code = $e->reasonCode;
            $http = in_array($code, ['restore_target_disabled','restore_authorization_disabled'], true) ? 404 :
                (in_array($code, ['restore_operator_forbidden','restore_password_confirmation_required'], true) ? 403 : 409);
            return response()->json(['error'=>$code], $http)->header('Cache-Control', 'no-store, private');
        } catch (\Throwable) {
            return response()->json(['error'=>'restore_request_failed'], 503)->header('Cache-Control', 'no-store, private');
        }
    }

    public function upload(Request $request): JsonResponse
    {
        return $this->respond(function () use ($request) {
            $actor = $this->actor($request);
            $file = $request->file('backup');
            if (! $file instanceof \Illuminate\Http\UploadedFile) throw new RestoreFailure('encrypted_size_or_suffix_invalid');
            return $this->workflow->stage($file, $actor, $request->session()->getId());
        }, 201);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->respond(function () use ($request, $id) {
            $actor = $this->actor($request);
            $sha = $request->input('sha256');
            if (! is_string($sha) || preg_match('/^[a-f0-9]{64}$/D', $sha) !== 1) throw new RestoreFailure('restore_approval_invalid');
            return $this->workflow->approve($id, $sha, $actor, $request->session()->getId());
        }, 202);
    }

    public function status(Request $request, string $id): JsonResponse
    {
        return $this->respond(fn () => $this->workflow->status($id, $this->actor($request, false)));
    }
}

