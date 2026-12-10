<?php

namespace App\Modules\Backup\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Preserve destination-local encrypted credentials; source credentials are never imported. */
final class ApiCredentialRestoreProtection
{
    private const TABLES=['wordpress_connector_settings','warehouse_openapi_connections'];

    public function snapshotTarget(): array
    {
        $wordpress=Schema::hasTable(self::TABLES[0])?DB::table(self::TABLES[0])->get()->map(fn($r)=>(array)$r)->all():[];
        $warehouse=Schema::hasTable(self::TABLES[1])?DB::table(self::TABLES[1].' as c')->join('warehouses as w','w.id','=','c.warehouse_id')->select('c.*','w.code as target_warehouse_code')->get()->map(fn($r)=>(array)$r)->all():[];
        if(Schema::hasTable(self::TABLES[1])&&count($warehouse)!==DB::table(self::TABLES[1])->count())throw new RestoreFailure('api_target_credential_identity_invalid');
        return ['wordpress'=>$wordpress,'warehouse'=>$warehouse];
    }

    /**
     * Authenticated canonical mysqldump only. Its extended INSERTs are single
     * SQL lines (embedded newlines are escaped). Keep table schema and business
     * rows, remove protected-table data, reject other credential DML syntax.
     */
    public function sanitize(string $source,string $destination): void
    {
        if(!is_file($source)||is_link($source)||file_exists($destination)||is_link($destination))throw new RestoreFailure('api_restore_source_invalid');
        $in=gzopen($source,'rb');$out=gzopen($destination,'wb1');
        if($in===false||$out===false){if(is_resource($in))gzclose($in);if(is_resource($out))gzclose($out);throw new RestoreFailure('api_restore_staging_failed');}
        chmod($destination,0600);
        $seen=[];$header=false;$done=false;
        try{
            while(!gzeof($in)){
                $line=gzgets($in);
                if($line===false){if(gzeof($in))break;throw new RestoreFailure('api_restore_read_failed');}
                if(str_starts_with($line,'-- MySQL dump'))$header=true;
                if(preg_match('/^-- Table structure for table \x60([^\x60]+)\x60/', $line,$m))$seen[$m[1]]=true;
                if(str_starts_with($line,'-- Dump completed on'))$done=true;
                if(preg_match('/^\s*(INSERT|REPLACE)\s+INTO\s+\x60([^\x60]+)\x60\s+VALUES\s*/i',$line,$m)&&in_array($m[2],self::TABLES,true)){
                    if(!str_ends_with(rtrim($line),';'))throw new RestoreFailure('api_restore_noncanonical_credential_statement');
                    continue;
                }
                // Refuse alternate DML addressing either credential table.
                if(preg_match('/^\s*(?:INSERT(?:\s+IGNORE)?\s+INTO|REPLACE\s+INTO|UPDATE|DELETE\s+FROM|TRUNCATE(?:\s+TABLE)?)\s+[\x60"]?(?:wordpress_connector_settings|warehouse_openapi_connections)\b/i',$line)){
                    throw new RestoreFailure('api_restore_noncanonical_credential_statement');
                }
                if(gzwrite($out,$line)!==strlen($line))throw new RestoreFailure('api_restore_write_failed');
            }
            if(!$header||!$done||array_diff(self::TABLES,array_keys($seen))!==[])throw new RestoreFailure('api_restore_dump_contract_invalid');
        }catch(\Throwable $e){gzclose($in);gzclose($out);@unlink($destination);throw $e;}
        gzclose($in);gzclose($out);
    }

    public function restoreTarget(array $snapshot): void
    {
        DB::transaction(function() use($snapshot):void{
            foreach(self::TABLES as $table){
                if(!Schema::hasTable($table)||DB::table($table)->exists())throw new RestoreFailure('api_restore_source_credentials_not_isolated');
            }
            foreach($snapshot['wordpress'] as $row){
                DB::table(self::TABLES[0])->insert($row);
            }
            foreach($snapshot['warehouse'] as $row){
                $code=$row['target_warehouse_code'];unset($row['target_warehouse_code']);
                $ids=DB::table('warehouses')->where('code',$code)->pluck('id');
                if($ids->count()!==1)throw new RestoreFailure('api_restore_target_warehouse_missing');
                $row['warehouse_id']=(int)$ids[0];
                DB::table(self::TABLES[1])->insert($row);
            }
        });
    }
}
