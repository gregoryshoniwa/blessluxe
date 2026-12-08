<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Product extends Model
{
    protected $table = 'products';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $guarded = [];
    protected $casts = [
        'metadata'            => 'array',
        'exclusivity_enabled' => 'boolean',
    ];

    /**
     * Products another affiliate holds exclusively are hidden everywhere by
     * default. Admin screens opt out with
     * `Product::withoutGlobalScope(ExclusivityScope::class)`.
     */
    protected static function booted(): void
    {
        static::addGlobalScope(new \App\Models\Scopes\ExclusivityScope());
    }

    /**
     * Pieces the shop sells one at a time. A product created AS a series (Quick
     * process → Series) is only ever bought by claiming a size in its series, so
     * it never appears in grids, search, recommendations or the sitemap, and it
     * can't be added to the bag on its own.
     */
    public function scopeSoldSingly($query)
    {
        return $query->where(fn ($w) => $w->whereNull('products.metadata->created_by')->orWhere('products.metadata->created_by', '!=', 'quick_series'))
            ->shopsOwn();
    }

    /**
     * An affiliate's OWN piece is advertised in their shop only (`owner_affiliate_id`): everywhere else
     * it is left out of whatever lists products. Opening it by its link is not blocked.
     */
    public function scopeShopsOwn($query)
    {
        $viewer = \App\Services\AffiliatePricing::viewing()?->id;

        return $query->where(fn ($w) => $w->whereNull('products.owner_affiliate_id')->when($viewer, fn ($q) => $q->orWhere('products.owner_affiliate_id', $viewer)));
    }

    public function isSeriesOnly(): bool
    {
        return ($this->metadata['created_by'] ?? null) === 'quick_series';
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderBy('rank');
    }

    public function media(): HasMany
    {
        return $this->hasMany(ProductMedia::class)->orderBy('position');
    }

    public function options(): HasMany
    {
        return $this->hasMany(ProductOption::class)->orderBy('rank');
    }

    public function catalogues(): BelongsToMany
    {
        return $this->belongsToMany(Catalogue::class, 'product_catalogue_map', 'product_id', 'catalogue_id');
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(ProductCategory::class, 'product_category_map', 'product_id', 'category_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(ProductTag::class, 'product_tag_map', 'product_id', 'tag_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ProductReview::class);
    }
}
