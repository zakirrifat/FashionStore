<?php

namespace App\Models;

use App\Models\Concerns\LogsAdminActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use LogsAdminActivity;

    use SoftDeletes;

    public const STATUSES = ['draft' => 'Draft', 'active' => 'Active', 'archived' => 'Archived'];

    /** Size choices in the admin "Add sizes" picker, and which are ticked to start with. */
    public const ADULT_SIZES = ['XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL'];

    public const ADULT_DEFAULT_SIZES = ['S', 'M', 'L', 'XL', 'XXL'];

    public const KIDS_SIZES = ['1/2 Y', '2/3 Y', '3/4 Y', '4/5 Y', '5/6 Y', '6/7 Y', '7/8 Y', '9/10 Y', '11/12 Y', '13/14 Y'];

    public const KIDS_DEFAULT_SIZES = ['2/3 Y', '3/4 Y', '4/5 Y', '5/6 Y'];

    /** Stock a new size starts with; admins change it only when they need to. */
    public const DEFAULT_STOCK = 999;

    public const GENDERS = ['woman' => 'Woman', 'man' => 'Man', 'girl' => 'Girl', 'boy' => 'Boy', 'unisex' => 'Unisex'];

    protected $fillable = [
        'name', 'slug', 'style_code', 'tagline', 'gender', 'description', 'details',
        'composition', 'care', 'model_info', 'price', 'compare_at_price', 'status',
        'published_at', 'is_featured', 'seo_title', 'seo_description',
    ];

    public function sizeGuides(): BelongsToMany
    {
        return $this->belongsToMany(SizeGuide::class);
    }

    /**
     * The size guides to show, for every colour: the product's own (in the order they
     * were picked), else the nearest one set on its categories (checking parents too).
     * Empty = use the general Size Guide page.
     *
     * @return \Illuminate\Support\Collection<int, SizeGuide>
     */
    public function resolveSizeGuides(): \Illuminate\Support\Collection
    {
        $own = $this->sizeGuides()->orderByPivot('id')->get();

        if ($own->isNotEmpty()) {
            return $own;
        }

        foreach ($this->categories()->with('parent.parent')->get() as $category) {
            for ($c = $category, $i = 0; $c && $i < 5; $c = $c->parent, $i++) {
                if ($c->size_guide_id) {
                    return SizeGuide::whereKey($c->size_guide_id)->get();
                }
            }
        }

        return collect();
    }

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'compare_at_price' => 'integer',
            'is_featured' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class);
    }

    public function collections(): BelongsToMany
    {
        return $this->belongsToMany(Collection::class);
    }

    public function wishlistItems(): HasMany
    {
        return $this->hasMany(WishlistItem::class);
    }

    public function colours(): HasMany
    {
        return $this->hasMany(ProductColour::class)->orderBy('sort_order');
    }

    public function variants(): HasManyThrough
    {
        return $this->hasManyThrough(ProductVariant::class, ProductColour::class);
    }

    /** Products customers can see on the storefront. */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now()));
    }

    /** True when a "was" price higher than the current price is set. */
    public function isOnSale(): bool
    {
        return $this->compare_at_price !== null && $this->compare_at_price > $this->price;
    }

    public function url(?ProductColour $colour = null): string
    {
        return route('shop.product', ['product' => $this->slug] + ($colour ? ['colour' => $colour->code] : []));
    }

    public function totalStock(): int
    {
        return (int) $this->variants()->sum('stock');
    }
}
