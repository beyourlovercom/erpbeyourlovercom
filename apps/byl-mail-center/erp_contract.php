<?php
declare(strict_types=1);

/**
 * Cross-language signing contract only. This is not a Laravel route or a
 * production credential store. The authenticated ERP backend must resolve
 * the employee identity from its canonical session/RBAC, never request input.
 */
function bylMailCenterHeaders(
    string $key, string $method, string $path, string $actor,
    string $timestamp, string $nonce, string $body
): array {
    if (strlen($key) < 32 || !in_array($method, ['GET','POST'], true)
        || !str_starts_with($path, '/v1/')
        || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $actor)
        || !preg_match('/^[0-9]{1,12}$/D', $timestamp)
        || !preg_match('/^[a-f0-9]{32,64}$/D', $nonce)) {
        throw new InvalidArgumentException('Invalid service signing parameters');
    }
    $material = json_encode(
        ['BYL-MC-V1', $method, $path, $actor, $timestamp, $nonce, hash('sha256', $body)],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
    );
    return [
        'X-BYL-Actor' => $actor,
        'X-BYL-Timestamp' => $timestamp,
        'X-BYL-Nonce' => $nonce,
        'X-BYL-Signature' => hash_hmac('sha256', $material, $key),
    ];
}
