<?php

namespace App\Modules\Kol\Experience\Console;

use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Kol\Application\KolHistoricalArchive;
use App\Modules\Kol\Application\KolHistoricalIdentityImport;
use Illuminate\Console\Command;
use RuntimeException;

final class ImportKolHistoricalArchiveCommand extends Command
{
    protected $signature='kol:historical-archive {manifest} {--actor=} {--sha=} {--phase=archive} {--apply}';
    protected $description='Validate or import private 2025 historical cooperation evidence; never dispatch or provision.';
    public function handle(KolHistoricalArchive $service, KolHistoricalIdentityImport $identities): int
    {
        $path=realpath((string)$this->argument('manifest'));
        $expected=strtolower((string)$this->option('sha'));
        if (!$path||!is_file($path)||filesize($path)>30*1024*1024||!preg_match('/^[a-f0-9]{64}$/D',$expected)||!hash_equals($expected,hash_file('sha256',$path))) throw new RuntimeException('Private manifest checksum mismatch.');
        $actor=User::query()->findOrFail((int)$this->option('actor'));
        $data=json_decode(file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
        if (!is_array($data)||!array_is_list($data)) throw new RuntimeException('Expected archive row array.');
        $result=match($this->option('phase')){ 'archive'=>$service->archive($data,$actor,(bool)$this->option('apply')), 'identities'=>$identities->run($data,$actor,(bool)$this->option('apply')), default=>throw new RuntimeException('Unknown phase.') };
        $this->line(json_encode($result,JSON_THROW_ON_ERROR));return self::SUCCESS;
    }
}
