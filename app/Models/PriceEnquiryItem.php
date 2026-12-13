<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One product in an "enquiry list" request. */
class PriceEnquiryItem extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'product_id', 'product_variant_id', 'product_name', 'colour', 'size', 'sku', 'quantity',
    ];

    protected $casts = [
        'quantity' => 'integer',
    ];

    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(PriceEnquiry::class, 'price_enquiry_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** "Black · M" — the options the customer picked, if any. */
    public function optionsLabel(): string
    {
        return collect([$this->colour, $this->size ? 'Size '.$this->size : null])->filter()->implode(' · ');
    }

    /** "500 pcs", or "Quantity not given". */
    public function quantityLabel(): string
    {
        return $this->quantity ? number_format($this->quantity).' pcs' : 'Quantity not given';
    }
}
