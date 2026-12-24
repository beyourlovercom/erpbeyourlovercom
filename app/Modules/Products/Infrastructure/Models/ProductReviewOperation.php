<?php
namespace App\Modules\Products\Infrastructure\Models;
use Illuminate\Database\Eloquent\Model;
final class ProductReviewOperation extends Model {
    public $incrementing=false;
    protected $keyType='string';
    protected $guarded=[];
    protected $casts=['facts'=>'array','receipt'=>'array'];
}
