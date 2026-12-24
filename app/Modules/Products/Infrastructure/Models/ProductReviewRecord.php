<?php
namespace App\Modules\Products\Infrastructure\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
final class ProductReviewRecord extends Model {
    protected $guarded = ['id'];
    protected $hidden = ['reviewer_email_digest','reviewer_email_private','original_hash','observed_hash','source_key','canonical_source_key'];
    protected $casts = ['reviewed_at'=>'immutable_datetime','actual_published_at'=>'immutable_datetime','deleted_at'=>'immutable_datetime','source_picture_urls'=>'array','audited_at'=>'immutable_datetime','last_observed_at'=>'immutable_datetime','evidence_synced_at'=>'immutable_datetime','rating'=>'integer','republish_consent'=>'boolean','reviewer_email_private'=>'encrypted','verified_order_id'=>'integer'];
    public function product(): BelongsTo { return $this->belongsTo(Product::class); }
}
