<?php

namespace Tests\Feature\Settings;

use App\Modules\Backup\Application\ApiCredentialRestoreProtection;
use App\Modules\Backup\Application\RestoreFailure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ApiCredentialRestoreProtectionTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): string
    {
        $q=chr(96);
        return "-- MySQL dump test\n-- Table structure for table {$q}wordpress_connector_settings{$q}\nCREATE TABLE {$q}wordpress_connector_settings{$q} (id int);\n-- Dumping data for table {$q}wordpress_connector_settings{$q}\nINSERT INTO {$q}wordpress_connector_settings{$q} VALUES (1,'SOURCE_SECRET');\n-- Table structure for table {$q}warehouse_openapi_connections{$q}\nCREATE TABLE {$q}warehouse_openapi_connections{$q} (id int);\n-- Dumping data for table {$q}warehouse_openapi_connections{$q}\nINSERT INTO {$q}warehouse_openapi_connections{$q} VALUES (1,'SOURCE_WAREHOUSE_SECRET');\n-- Table structure for table {$q}orders{$q}\nINSERT INTO {$q}orders{$q} VALUES (1,'BUSINESS_DATA');\n-- Dump completed on 2026-12-10\n";
    }

    public function test_source_rows_are_removed_but_business_data_and_schema_are_retained():void
    {
        $dir=sys_get_temp_dir().'/api-restore-test-'.bin2hex(random_bytes(6));mkdir($dir,0700);
        $source=$dir.'/source.sql.gz';$dest=$dir.'/target.sql.gz';
        try{
            file_put_contents($source,gzencode($this->fixture()));
            app(ApiCredentialRestoreProtection::class)->sanitize($source,$dest);
            $value=gzdecode(file_get_contents($dest));
            self::assertStringNotContainsString('SOURCE_SECRET',$value);
            self::assertStringNotContainsString('SOURCE_WAREHOUSE_SECRET',$value);
            self::assertStringContainsString('BUSINESS_DATA',$value);
            self::assertStringContainsString('CREATE TABLE '.chr(96).'warehouse_openapi_connections'.chr(96),$value);
            self::assertStringContainsString('CREATE TABLE '.chr(96).'wordpress_connector_settings'.chr(96),$value);
        }finally{@unlink($source);@unlink($dest);@rmdir($dir);}
    }

    public function test_target_credentials_are_preserved_by_stable_warehouse_identity():void
    {
        $w=DB::table('warehouses')->where('code','US-SM')->first();
        $row=['id'=>100,'warehouse_id'=>$w->id,'provider'=>'xlwms','app_key_encrypted'=>'TARGET_CIPHERTEXT_KEY','app_secret_encrypted'=>'TARGET_CIPHERTEXT_SECRET','oms_warehouse_code'=>'US-SM'];
        DB::table('warehouse_openapi_connections')->insert($row);
        $p=app(ApiCredentialRestoreProtection::class);
        $snapshot=$p->snapshotTarget();
        DB::table('warehouse_openapi_connections')->delete();
        DB::table('wordpress_connector_settings')->delete();
        $p->restoreTarget($snapshot);
        self::assertSame('TARGET_CIPHERTEXT_SECRET',DB::table('warehouse_openapi_connections')->where('id',100)->value('app_secret_encrypted'));
        $this->expectException(RestoreFailure::class);
        $p->restoreTarget($snapshot);
    }
}
