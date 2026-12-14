<?php

namespace App\Modules\Orders\Infrastructure\Models;

use App\Support\Countries\ProvinceStandard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderAddress extends Model
{
    public function setCountryAttribute($value): void
    {
        $this->attributes['country'] = \App\Support\Countries\CountryStandard::forWrite($value, 'country', $this->getRawOriginal('country'));
    }

    protected static function booted(): void
    {
        static::saving(function (self $address): void {
            // No bulk rewrite or normalization on unrelated edits of legacy addresses.
            if ($address->isDirty(['country', 'province_state'])) {
                $address->province_state = ProvinceStandard::forAddress($address->country, $address->province_state);
            }
        });
    }

    protected $fillable = [
        'recipient_name', 'phone', 'email', 'company', 'country', 'province_state', 'city',
        'address_line_1', 'address_line_2', 'postal_code', 'recipient_customs_id',
    ];

    protected $casts = [
        'recipient_customs_id' => 'encrypted',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
