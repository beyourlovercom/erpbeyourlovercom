<?php

namespace App\Modules\Marketing\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;

final class BlogPublication extends Model
{
    protected $table = 'marketing_blog_publications';

    protected $guarded = [];

    protected $casts = ['matches' => 'array', 'submitted_by' => 'integer', 'overwrite_post_id' => 'integer', 'wordpress_post_id' => 'integer', 'decided_by' => 'integer'];
}
