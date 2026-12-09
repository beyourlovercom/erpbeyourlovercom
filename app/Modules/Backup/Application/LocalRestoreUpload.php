<?php

namespace App\Modules\Backup\Application;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Throwable;

/** Stages and verifies a single authorized upload; no destructive execution. */
final readonly class LocalRestoreUpload
{
    public function __construct(private PortableRestorePreflight $preflight, private LocalRestoreJournal $journal) {}

    public function stage(UploadedFile $upload, int $actor, string $session, string $target): array
    {
        $root = realpath(RestoreWorkspacePath::configured());
        if ($root === false || is_link(RestoreWorkspacePath::configured()) || $actor < 1) throw new RestoreFailure('workspace_unavailable');
        $size = $upload->getSize();
        if (! $upload->isValid() || ! str_ends_with($upload->getClientOriginalName(), '.tar.zst.enc')
            || ! is_int($size) || $size < 1 || $size > (int) config('backup.restore.max_upload_bytes', 2147483647)) {
            throw new RestoreFailure('encrypted_size_or_suffix_invalid');
        }
        $id = bin2hex(random_bytes(16));
        $directory = $root.'/incoming-'.$id;
        if (! mkdir($directory, 0700)) throw new RestoreFailure('workspace_unavailable');
        try {
            $path = $directory.'/source.tar.zst.enc';
            $upload->move($directory, 'source.tar.zst.enc');
            $sha = hash_file('sha256', $path);
            if ($sha === false) throw new RestoreFailure('encrypted_checksum_invalid');
            $this->journal->append($id, ['state'=>'uploaded','actor'=>$actor,'sha256'=>$sha,'bytes'=>$size]);
            $manifest = $this->preflight->verify($path, $sha);
            $result = ['id'=>$id,'state'=>'compatible','sha256'=>$sha,'bytes'=>$size,'manifest'=>$manifest];
            $this->journal->append($id, [...$result, 'actor'=>$actor, 'session'=>$session, 'target'=>$target, 'expires_at'=>now()->timestamp+300]);
            return $result;
        } catch (Throwable $e) {
            File::deleteDirectory($directory);
            $this->journal->append($id, ['state'=>'failed','error'=>$e instanceof RestoreFailure ? $e->reasonCode : 'restore_preflight_failed']);
            throw $e instanceof RestoreFailure ? $e : new RestoreFailure('restore_preflight_failed');
        }
    }
}

