<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductSku extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'product_id',
        'sku_code',
        'option_name',
        'option_group',
        'image_url',
        'additional_price',
        'regular_price',
        'sale_price',
        'stock_quantity',
        'status',
        'sort_order',
    ];

    protected static function booted(): void
    {
        // 재고가 0이 되면 어떤 경로로 저장하든 자동으로 품절 처리한다.
        static::saving(function (ProductSku $sku) {
            if ((int) $sku->stock_quantity <= 0 && $sku->status === 'ON_SALE') {
                $sku->status = 'SOLD_OUT';
            }
        });
    }

    protected function casts(): array
    {
        return [
            'additional_price' => 'decimal:2',
            'regular_price' => 'decimal:2',
            'sale_price' => 'decimal:2',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
