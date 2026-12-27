<?php

namespace App\Modules\Identity\Experience\Controllers;

use App\Modules\Identity\Application\DealerAccountAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use JsonException;
use Throwable;

final class AndyAppAccessController
{
    private const PATH = '/internal/andy-app-access/check';

    public function __invoke(Request $request): JsonResponse
    {
        if (config('andy-app-access.enabled') !== true || config('andy-app-access.private_transport_verified') !== true) {
            return $this->result(['allow' => false], 404);
        }
        $raw = $request->getContent();
        if (! is_string($raw) || strlen($raw) > 2048 || ! $request->isJson()) {
            return $this->result(['allow' => false], 403);
        }
        try {
            $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->result(['allow' => false], 403);
        }

        if (! is_array($body) || array_is_list($body)) {
            return $this->result(['allow' => false], 403);
        }
        $keys = array_keys($body);
        sort($keys);
        if ($keys !== ['app', 'erp_user_id', 'identity', 'issued_at', 'nonce']) {
            return $this->result(['allow' => false], 403);
        }

        $app = $body['app'];
        $actor = $body['erp_user_id'];
        $identity = $body['identity'];
        $timestamp = $body['issued_at'];
        $nonce = $body['nonce'];
        if (! in_array($app, ['analytics', 'seo'], true)
            || ! is_int($actor) || $actor < 1
            || ! is_string($identity) || strlen($identity) > 254 || $identity !== strtolower(trim($identity)) || ! filter_var($identity, FILTER_VALIDATE_EMAIL)
            || ! is_int($timestamp) || abs(now()->getTimestamp() - $timestamp) > 30
            || ! is_string($nonce) || ! preg_match('/\A[a-f0-9]{32}\z/D', $nonce)) {
            return $this->result(['allow' => false], 403);
        }

        $scope = config('andy-app-access.apps.'.$app);
        if (! is_array($scope) || ($scope['enabled'] ?? null) !== true) {
            return $this->result(['allow' => false], 404);
        }
        $secret = $scope['hmac_key'] ?? null;
        $otherKey = config('andy-app-access.apps.'.($app === 'seo' ? 'analytics' : 'seo').'.hmac_key');
        $sourceIps = $scope['source_ips'] ?? [];
        if (! is_string($secret) || ! preg_match('/\A[a-fA-F0-9]{64}\z/D', $secret)
            || (is_string($otherKey) && hash_equals(strtolower($otherKey), strtolower($secret)))
            || ! is_array($sourceIps) || ! in_array($request->ip(), $sourceIps, true)) {
            return $this->result(['allow' => false], 403);
        }
        $signature = $request->header('X-Andy-App-Signature');
        $canonical = implode("\n", ['andy-app-access-v1', 'POST', self::PATH, $app, (string) $timestamp, $nonce, hash('sha256', $raw)]);
        $expected = hash_hmac('sha256', $canonical, hex2bin($secret));
        if (! is_string($signature) || ! preg_match('/\A[a-f0-9]{64}\z/D', $signature) || ! hash_equals($expected, $signature)) {
            return $this->result(['allow' => false], 403);
        }

        // Cross-worker atomic nonce consumption is required; an unavailable store
        // or an unsupported production store must never allow a policy request.
        $store = config('andy-app-access.nonce_store');
        if (! in_array($store, ['redis', 'database'], true) && ! (app()->environment('testing') && $store === 'array')) {
            return $this->result(['allow' => false], 503);
        }
        try {
            $accepted = Cache::store($store)->add('andy-app-access:v1:'.hash('sha256', $app.'|'.$nonce), 1, 90);
        } catch (Throwable) {
            return $this->result(['allow' => false], 503);
        }
        if (! $accepted) {
            return $this->result(['allow' => false], 409);
        }

        $allowedIds = $scope['allowed_erp_ids'] ?? [];
        $user = is_array($allowedIds) && in_array((string) $actor, $allowedIds, true)
            ? User::query()->find($actor)
            : null;
        $allow = $user instanceof User && $user->is_active
            && hash_equals(strtolower((string) $user->email), $identity)
            && ! DealerAccountAccess::external($user)
            && $user->can('marketing.view');

        return $this->result([
            'allow' => $allow,
            'erp_user_id' => $actor,
            'app' => $app,
            'decision_id' => (string) Str::uuid(),
            'expires_at' => now()->utc()->addSeconds(5)->toISOString(),
        ]);
    }

    private function result(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
