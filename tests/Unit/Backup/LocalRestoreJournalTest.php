<?php

namespace Tests\Unit\Backup;

use App\Modules\Backup\Application\LocalRestoreJournal;
use App\Modules\Backup\Application\RestoreFailure;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class LocalRestoreJournalTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'byl-restore-journal-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700, true);
        config(['backup.storage.workspace'=>$this->root]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function rejects(string $code, callable $work): void
    {
        try {
            $work();
            self::fail('Expected restore refusal');
        } catch (RestoreFailure $e) { self::assertSame($code, $e->reasonCode); }
    }

    public function test_persistent_target_lock_and_interrupted_restore_fail_closed(): void
    {
        $journal = new LocalRestoreJournal;
        $id = str_repeat('a',32);
        $journal->append($id, ['state'=>'uploaded','actor'=>42]);
        $journal->append($id, ['state'=>'queued']);
        $this->rejects('restore_interrupted_recovery_required', fn () => $journal->assertNoInterruptedRestore());
        $journal->assertNoInterruptedRestore($id);
        $journal->exclusive(fn () => $this->rejects('restore_target_busy', fn () => (new LocalRestoreJournal)->exclusive(fn () => null)));
        $journal->append($id, ['state'=>'restoring','metadata'=>['snapshot_sha256'=>str_repeat('b',64)]]);
        $other = new LocalRestoreJournal;
        self::assertSame('restoring', $other->events($id)[2]['state']);
        $this->rejects('restore_interrupted_recovery_required', fn () => $other->assertNoInterruptedRestore());
        $journal->append($id, ['state'=>'rolled_back']);
        $other->assertNoInterruptedRestore();
        self::assertSame('rolled_back', $other->events($id)[3]['state']);
        $journal->append($id, ['state'=>'failed','error'=>'rollback_failed']);
        $this->rejects('restore_interrupted_recovery_required', fn () => $other->assertNoInterruptedRestore());
    }

    public function test_restart_discovery_distinguishes_preview_from_interrupted_execution(): void
    {
        $journal = new LocalRestoreJournal;
        $id = str_repeat('c',32);
        $journal->append($id, ['state'=>'uploaded']);
        $journal->append($id, ['state'=>'compatible']);
        self::assertNull($journal->interruptedId());
        $journal->assertNoInterruptedRestore();
        $journal->append($id, ['state'=>'queued']);
        $journal->append($id, ['state'=>'starting']);
        $journal->append($id, ['state'=>'compatible']);
        self::assertSame($id,$journal->interruptedId());
        $this->rejects('restore_interrupted_recovery_required',fn () => $journal->assertNoInterruptedRestore());
        $journal->append($id, ['state'=>'restoring']);
        self::assertNull($journal->interruptedId());
        $this->rejects('restore_interrupted_recovery_required',fn () => $journal->assertNoInterruptedRestore());
        $journal->append($id, ['state'=>'health_checking']);
        self::assertSame($id,$journal->interruptedId());
        $journal->append($id, ['state'=>'reconciling']);
        self::assertNull($journal->interruptedId());
        $this->rejects('restore_interrupted_recovery_required',fn () => $journal->assertNoInterruptedRestore());
        $journal->append($id, ['state'=>'rolled_back']);
        $journal->assertNoInterruptedRestore();
        self::assertNull($journal->interruptedId());
    }

    public function test_rejects_path_traversal_and_corrupt_journal(): void
    {
        $journal = new LocalRestoreJournal;
        $this->rejects('restore_run_invalid', fn () => $journal->append('../other', ['state'=>'queued']));
        $id = str_repeat('a',32);
        $journal->append($id,['state'=>'uploaded','actor'=>42]);
        file_put_contents($this->root.'/restore-journal/'.$id.'.jsonl','incomplete',FILE_APPEND);
        $this->rejects('restore_journal_corrupt', fn () => $journal->events($id));
        $this->rejects('restore_journal_corrupt', fn () => $journal->assertNoInterruptedRestore());
    }
}

