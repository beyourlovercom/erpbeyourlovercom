<?php

namespace Tests\Unit\Backup;

use App\Modules\Backup\Application\PortableRestorePreflight;
use App\Modules\Backup\Application\RestoreFailure;
use App\Modules\Backup\Infrastructure\ZstdTarStorageRestorer;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class PortableStoragePreflightTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'byl-storage-preflight-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0700, true);
        config(['backup.storage.workspace' => $this->root.'/workspace']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public static function unsafePaths(): array
    {
        return [
            'alternate stream' => [['storage/app/private/file.txt:stream']],
            'reserved device' => [['storage/app/private/NUL.txt']],
            'reserved superscript device' => [['storage/app/private/COM¹.txt']],
            'trailing dot' => [['storage/app/private/file.']],
            'trailing space' => [['storage/app/private/file ']],
            'control character' => [["storage/app/private/file\x01"]],
            'path traversal' => [['storage/app/private/../file']],
            'case collision' => [['storage/app/private/Test.txt', 'storage/app/private/test.txt']],
            'case alias in parents' => [['storage/app/private/Folder/a', 'storage/app/private/folder/b']],
        ];
    }

    #[DataProvider('unsafePaths')]
    public function test_windows_incompatible_paths_are_rejected_before_extraction(array $names): void
    {
        $method = new \ReflectionMethod(ZstdTarStorageRestorer::class, 'assertArchiveEntries');
        $this->expectException(\RuntimeException::class);
        $method->invoke(new ZstdTarStorageRestorer, $names, implode("\n", array_fill(0, count($names), '-fixture')));
    }

    public function test_valid_archive_preflight_leaves_live_storage_untouched(): void
    {
        $archive = $this->archive('ordinary-file.txt');
        $before = $this->storageInventory();
        (new ZstdTarStorageRestorer)->preflight($archive);
        self::assertSame($before, $this->storageInventory());
        self::assertSame([], array_values(array_diff(scandir($this->root.'/workspace'), ['.', '..'])));
    }

    public function test_unicode_archive_names_survive_native_windows_listing(): void
    {
        $archive = $this->archive('中文附件 test.txt');
        $before = $this->storageInventory();
        (new ZstdTarStorageRestorer)->preflight($archive);
        self::assertSame($before, $this->storageInventory());
        self::assertSame([], array_values(array_diff(scandir($this->root.'/workspace'), ['.', '..'])));
    }

    public function test_preflight_inventory_matches_extracted_file_bytes_without_installing(): void
    {
        $archive = $this->archive('ordinary-file.txt');
        $before = $this->storageInventory();
        $inventory = (new ZstdTarStorageRestorer)->preflightInventory($archive);
        $files = ['ordinary-file.txt'=>['bytes'=>7, 'sha256'=>hash('sha256','fixture')]];
        self::assertSame(['files'=>1,'bytes'=>7,'inventory_sha256'=>hash('sha256',json_encode($files,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))],$inventory['storage/app/private']);
        self::assertSame(['files'=>0,'bytes'=>0,'inventory_sha256'=>hash('sha256','[]')],$inventory['storage/app/public']);
        self::assertSame($before,$this->storageInventory());
    }

    public function test_corrupt_storage_archive_is_rejected_with_stable_reason(): void
    {
        $archive = $this->root.'/invalid.tar.zst';
        file_put_contents($archive, 'not a zstd archive');
        $before = $this->storageInventory();
        try {
            app(PortableRestorePreflight::class)->assertStorageArchiveSafe($archive);
            self::fail('Corrupt archive accepted');
        } catch (RestoreFailure $e) {
            self::assertSame('storage_archive_preflight_failed', $e->reasonCode);
        }
        self::assertSame($before, $this->storageInventory());
    }

    private function archive(string $name): string
    {
        $fixture = $this->root.'/fixture';
        mkdir($fixture.'/storage/app/private', 0700, true);
        mkdir($fixture.'/storage/app/public', 0700, true);
        file_put_contents($fixture.'/storage/app/private/'.$name, 'fixture');
        $tar = $this->root.'/storage.tar';
        $archive = $tar.'.zst';
        (new Process([(string) config('backup.tooling.tar'), '-cf', $tar, '-C', $fixture, 'storage/app/private', 'storage/app/public']))->mustRun();
        (new Process([(string) config('backup.tooling.zstd'), '-q', '-f', $tar, '-o', $archive]))->mustRun();
        return $archive;
    }

    private function storageInventory(): array
    {
        $out = [];
        foreach (['storage/app/private', 'storage/app/public'] as $name) {
            $out[$name] = array_values(array_diff(scandir(base_path($name)), ['.', '..']));
        }
        return $out;
    }
}

