<?php
namespace App\Modules\Products\Infrastructure\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
final class ProductReviewPublication extends Model {
    protected $guarded=['id'];
    protected $casts=['scheduled_at'=>'immutable_datetime','completed_at'=>'immutable_datetime'];
    public function review(): BelongsTo {return $this->belongsTo(ProductReviewRecord::class,'product_review_record_id');}
}
