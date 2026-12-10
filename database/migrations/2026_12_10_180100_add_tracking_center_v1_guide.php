<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        $slug = 'tracking-center-v1';
        if (DB::table('guide_articles')->where('slug', $slug)->exists()) {
            return;
        }
        DB::table('guide_articles')->insert([
            'slug' => $slug, 'content_type' => 'manual', 'title' => '订单物流查询操作指南',
            'summary' => '单击复制、承运商官网查询、分段运单及异常处理。',
            'markdown_body' => file_get_contents(base_path('docs/logistics/tracking-center-v1-manual.zh.md')),
            'status' => 'published', 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Preserve the published guide and any later staff edits on rollback.
    }
};
