<?php

namespace App\Modules\Finance\Experience\Console\Commands;

use App\Modules\Finance\Application\BillingManagerHistoryMigration;
use App\Models\User;
use Illuminate\Console\Command;

final class BillingManagerHistoryCommand extends Command
{
    protected $signature='billing-manager:history {--apply : Archive explicitly reviewed originals only} {--actor-id= : Authorized finance reviewer} {--manifest= : JSON array of batch_id, sha256, month, reason decisions}';
    protected $description='Read-only historical bill inventory by default; optional approved original archive, never financial posting.';

    public function handle(BillingManagerHistoryMigration $migration):int
    {
        try{
            if(!$this->option('apply')){
                $this->line(json_encode($migration->plan(),JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return self::SUCCESS;
            }
            $id=(string)$this->option('actor-id');$path=(string)$this->option('manifest');
            if(!ctype_digit($id)||!is_file($path)||filesize($path)>65536)throw new \RuntimeException('Explicit reviewer and reviewed manifest required.');
            $actor=User::findOrFail((int)$id);
            $decisions=json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
            if(!is_array($decisions)||!array_is_list($decisions)||!$decisions||count($decisions)>100)throw new \RuntimeException('Invalid reviewed manifest.');
            $this->line(json_encode($migration->archiveApproved($decisions,$actor),JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return self::SUCCESS;
        }catch(\Throwable $e){$this->error('History operation stopped: '.get_class($e).' '.$e->getMessage());return self::FAILURE;}
    }
}
