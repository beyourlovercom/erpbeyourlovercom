<?php

namespace App\Modules\Backup\Application;

final class RestoreWorkspacePath
{
    public static function configured(): string
    {
        $path = (string) config('backup.storage.workspace', 'storage/app/backups');
        return str_starts_with($path, DIRECTORY_SEPARATOR) || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1
            ? $path : base_path($path);
    }

    public static function contains(string $path, string $root): bool
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = strtolower($path);
            $root = strtolower($root);
        }
        return $path === $root || str_starts_with($path, $root.'/');
    }
}

