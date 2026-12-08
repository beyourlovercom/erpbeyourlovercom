<?php

namespace Tests\Unit\Backup;

use App\Modules\Backup\Application\RestoreFailure;
use App\Modules\Backup\Infrastructure\BoundedZstdDecoder;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class BoundedZstdDecoderTest extends TestCase
{
    public function test_native_decompression_is_bounded_and_partial_file_removed(): void
    {
        $binary = (string) config('backup.tooling.zstd');
        try { (new Process([$binary,'--version']))->mustRun(); }
        catch (\Throwable) { $this->markTestSkipped('Native zstd not available'); }
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'byl-bounded-zstd-'.bin2hex(random_bytes(8));
        mkdir($root,0700,true);
        try {
            $input=$root.'/input';
            $compressed=$root.'/input.zst';
            $output=$root.'/output';
            $data=str_repeat('SYNTHETIC',131072);
            file_put_contents($input,$data);
            (new Process([$binary,'-q','-f',$input,'-o',$compressed]))->mustRun();
            $decoder = new BoundedZstdDecoder;
            try {
                $decoder->decode($compressed,$output,65536);
                self::fail('Expected expansion limit');
            } catch (RestoreFailure $e) {
                self::assertSame('package_tar_size_invalid',$e->reasonCode);
            }
            self::assertFileDoesNotExist($output);
            $decoder->decode($compressed,$output,strlen($data));
            self::assertSame(hash('sha256',$data),hash_file('sha256',$output));
        } finally { File::deleteDirectory($root); }
    }
}

