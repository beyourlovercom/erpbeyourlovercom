<?php

namespace App\Modules\Products\Infrastructure\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Product extends Model
{
    public function setCountryOfOriginAttribute($value): void
    {
        $this->attributes['country_of_origin'] = \App\Support\Countries\CountryStandard::forWrite($value, 'country_of_origin', $this->getRawOriginal('country_of_origin'));
    }

    protected $fillable = [
        'woocommerce_product_id',
        'source_type',
        'product_type',
        'sku',
        'brand',
        'brand_local_override',
        'woocommerce_brand',
        'has_battery',
        'has_liquid',
        'material_full_name',
        'material_name_manual_override',
        'label_sku',
        'label_description',
        'gtin',
        'barcode_69',
        'name',
        'unit',
        'is_active',
        'weight_kg',
        'weight_evidence_id',
        'sale_price',
        'regular_price',
        'shipping_weight_kg',
        'shipping_weight_evidence_id',
        'shipping_weight_standard_candidate_id',
        'length_cm',
        'width_cm',
        'height_cm',
        'country_of_origin',
        'hs_code',
        'customs_us_title',
        'customs_us_chinese_title',
        'customs_us_unit_usd',
        'customs_us_evidence',
        'customs_other_title',
        'customs_other_chinese_title',
        'customs_other_unit_usd',
        'customs_other_evidence',
        'standard_production_cost',
        'standard_packaging_cost',
        'standard_purchase_cost',
        'cost_currency',
        'cost_note',
        'notes',
    ];

    /** Retired catalogue SKUs remain directly addressable for historical orders. */
    public function scopeBusinessCatalog(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where(fn ($q) => $q->whereNull('products.sku')
            ->orWhereRaw('UPPER(TRIM(products.sku)) NOT LIKE ?', ['00W%']));
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(ProductTag::class, 'product_tag_relations')->orderBy('product_tags.sequence')->orderBy('product_tags.id');
    }

    public function skuAliases(): HasMany
    {
        return $this->hasMany(ProductSkuAlias::class);
    }

    public function warehouseSkus(): HasMany
    {
        return $this->hasMany(ProductWarehouseSku::class);
    }

    public function materialVersions(): HasMany
    {
        return $this->hasMany(ProductMaterialVersion::class);
    }

    public function costSources(): HasMany
    {
        return $this->hasMany(ProductCostSource::class);
    }

    public function externalReferences(): HasMany
    {
        return $this->hasMany(ProductExternalReference::class);
    }

    public function providerSnapshots(): HasMany
    {
        return $this->hasMany(ProductProviderSnapshot::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(ProductMedia::class)->orderBy('position');
    }

    public function parameterTask(): HasOne
    {
        return $this->hasOne(ProductParameterTask::class);
    }

    public function parameterSubmissions(): HasMany
    {
        return $this->hasMany(ProductParameterSubmission::class);
    }

    public function parameterAccessories(): HasMany
    {
        return $this->hasMany(ProductParameterAccessory::class);
    }

    public function packagingProfile(): HasOne
    {
        return $this->hasOne(ProductPackagingProfile::class);
    }

    public function weightEvidence(): BelongsTo
    {
        return $this->belongsTo(ProductWeightEvidence::class, 'weight_evidence_id');
    }

    public function shippingWeightEvidence(): BelongsTo
    {
        return $this->belongsTo(ProductWeightEvidence::class, 'shipping_weight_evidence_id');
    }

    public function shippingWeightStandardCandidate(): BelongsTo
    {
        return $this->belongsTo(ProductShippingWeightStandardCandidate::class, 'shipping_weight_standard_candidate_id');
    }

    protected $casts = [
        'customs_us_unit_usd' => 'decimal:2',
        'customs_other_unit_usd' => 'decimal:2',
        'sale_sync_state' => 'array',
        'sale_sync_checked_at' => 'immutable_datetime',
        'sale_sync_attempted_at' => 'immutable_datetime',
        'material_name_manual_override' => 'boolean',
        'woocommerce_product_id' => 'integer',
        'is_active' => 'boolean',
        'has_battery' => 'boolean',
        'has_liquid' => 'boolean',
        'brand_local_override' => 'boolean',
        'weight_kg' => 'decimal:4',
        'weight_evidence_id' => 'integer',
        'shipping_weight_evidence_id' => 'integer',
        'shipping_weight_standard_candidate_id' => 'integer',
        'sale_price' => 'decimal:2',
        'regular_price' => 'decimal:2',
        'shipping_weight_kg' => 'decimal:4',
        'length_cm' => 'decimal:2',
        'width_cm' => 'decimal:2',
        'height_cm' => 'decimal:2',
        'standard_production_cost' => 'decimal:4',
        'standard_packaging_cost' => 'decimal:4',
        'standard_purchase_cost' => 'decimal:4',
    ];
}
