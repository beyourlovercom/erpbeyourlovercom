<?php

namespace App\Modules\Backup\Infrastructure;

use App\Modules\Backup\Application\RestoreFailure;

/** Bound expansion while streaming, not after a full archive has filled the disk. */
final class BoundedZstdDecoder
{
    public function decode(string $source, string $destination, int $limit): void
    {
        if ($limit < 1 || ! is_file($source) || is_link($source) || file_exists($destination) || is_link($destination)) {
            throw new RestoreFailure('package_decompression_failed');
        }
        $out = @fopen($destination, 'xb');
        if ($out === false) throw new RestoreFailure('package_decompression_failed');
        $process = null;
        $pipe = null;
        $success = false;
        try {
            $process = @proc_open([(string) config('backup.tooling.zstd', 'zstd'), '-q', '-d', '-c', '--', $source],
                [0=>['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],1=>['pipe','w'],
                    2=>['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes, dirname($destination));
            if (! is_resource($process)) throw new RestoreFailure('package_decompression_failed');
            $pipe = $pipes[1];
            $size = 0;
            while (! feof($pipe)) {
                $chunk = fread($pipe, 1024 * 1024);
                if ($chunk === false) throw new RestoreFailure('package_decompression_failed');
                $size += strlen($chunk);
                if ($size > $limit) throw new RestoreFailure('package_tar_size_invalid');
                if ($chunk !== '' && fwrite($out, $chunk) !== strlen($chunk)) throw new RestoreFailure('package_decompression_failed');
            }
            fclose($pipe); $pipe = null;
            $code = proc_close($process); $process = null;
            if ($code !== 0 || $size < 1 || ! fflush($out)) throw new RestoreFailure('package_decompression_failed');
            $success = true;
        } finally {
            if (is_resource($process)) proc_terminate($process);
            if (is_resource($pipe)) fclose($pipe);
            if (is_resource($process)) proc_close($process);
            fclose($out);
            if (! $success) @unlink($destination);
        }
    }
}

