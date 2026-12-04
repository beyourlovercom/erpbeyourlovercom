<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Preserve the original source row number and hashes. Add the wider
        // unique key first, so the old key never needs to be dropped unguarded.
        Schema::table('warehouse_bill_import_rows', function (Blueprint $table): void {
            $table->unique(['batch_id','category','source_sheet','source_row_number'],'warehouse_bill_row_sheet_source_unique');
        });
        Schema::table('warehouse_bill_import_rows', function (Blueprint $table): void {
            $table->dropUnique('warehouse_bill_row_source_unique');
        });
    }

    public function down(): void
    {
        // Never delete legitimate multi-sheet evidence just to roll back DDL.
        if (DB::table('warehouse_bill_import_rows')->select('batch_id','category','source_row_number')
            ->groupBy('batch_id','category','source_row_number')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Cannot restore old warehouse bill row uniqueness: multi-sheet evidence exists.');
        }
        Schema::table('warehouse_bill_import_rows', function (Blueprint $table): void {
            $table->unique(['batch_id','category','source_row_number'],'warehouse_bill_row_source_unique');
        });
        Schema::table('warehouse_bill_import_rows', function (Blueprint $table): void {
            $table->dropUnique('warehouse_bill_row_sheet_source_unique');
        });
    }
};
