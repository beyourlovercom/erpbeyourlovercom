<?php

namespace App\Modules\Identity\Application;

/** Load a locally provisioned secret. Never export, log or return it to a user. */
final class MailCenterSigningKey
{
    public static function resolve(string $file, string $legacyBase64 = ''): ?string
    {
        if ($file === '') {
            $key = base64_decode($legacyBase64, true);
            return is_string($key) && strlen($key) === 32 ? $key : null;
        }
        // Never silently fall back to another credential.
        if ($legacyBase64 !== '' || ! function_exists('posix_geteuid') || ! str_starts_with($file, '/')) {
            return null;
        }

        clearstatcache(true, $file);
        $parent = dirname($file);
        if (realpath($file) !== $file || realpath($parent) !== $parent || is_link($file) || ! is_file($file)) {
            return null;
        }
        $dir = @stat($parent);
        $before = @lstat($file);
        $uid = posix_geteuid();
        if (! is_array($dir) || ! is_array($before)
            || $dir['uid'] !== $uid || ($dir['mode'] & 0077) !== 0
            || $before['uid'] !== $uid || ($before['mode'] & 0170000) !== 0100000
            || ($before['mode'] & 0077) !== 0 || $before['size'] !== 32) {
            return null;
        }

        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            $opened = fstat($handle);
            if (! is_array($opened) || $opened['dev'] !== $before['dev']
                || $opened['ino'] !== $before['ino'] || $opened['uid'] !== $uid
                || ($opened['mode'] & 0170000) !== 0100000 || ($opened['mode'] & 0077) !== 0
                || $opened['size'] !== 32) {
                return null;
            }
            $key = stream_get_contents($handle, 33);
            return is_string($key) && strlen($key) === 32 ? $key : null;
        } finally {
            fclose($handle);
        }
    }
}
