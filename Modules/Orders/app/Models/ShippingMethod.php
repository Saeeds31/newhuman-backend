<?php

namespace Modules\Orders\Models;

use Illuminate\Database\Eloquent\Model;

class ShippingMethod extends Model
{
    protected $fillable = [
        'title',
        'description',
        'pricing_type',
        'cost',
        'free_shipping_threshold',
        'icon',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'cost' => 'integer',
        'free_shipping_threshold' => 'integer',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function rules()
    {
        return $this->hasMany(ShippingMethodRule::class);
    }

    /**
     * محاسبه تعرفه و وضعیت ارسال برای استان/شهر و مبلغ سفارش
     */
    public function resolveQuote(?int $provinceId = null, ?int $cityId = null, int $subtotal = 0): array
    {
        $rules = $this->relationLoaded('rules') ? $this->rules : $this->rules()->get();

        $matchedRule = null;
        if ($cityId) {
            $matchedRule = $rules->first(fn ($r) => (int) $r->city_id === (int) $cityId);
        }
        if (!$matchedRule && $provinceId) {
            $matchedRule = $rules->first(fn ($r) => empty($r->city_id) && (int) $r->province_id === (int) $provinceId);
        }

        $effectiveType = $matchedRule ? $matchedRule->pricing_type : $this->pricing_type;
        $effectiveCost = $matchedRule ? (int) $matchedRule->cost : (int) $this->cost;

        if ($effectiveType === 'unavailable') {
            return [
                'available' => false,
                'pricing_type' => 'unavailable',
                'cost' => 0,
                'label' => 'غیرقابل ارسال به این شهر',
            ];
        }

        if (
            $effectiveType === 'fixed' &&
            $this->free_shipping_threshold &&
            $this->free_shipping_threshold > 0 &&
            $subtotal >= $this->free_shipping_threshold
        ) {
            $effectiveType = 'free';
            $effectiveCost = 0;
        }

        if ($effectiveType === 'free') {
            return [
                'available' => true,
                'pricing_type' => 'free',
                'cost' => 0,
                'label' => 'رایگان',
            ];
        }

        if ($effectiveType === 'cod') {
            return [
                'available' => true,
                'pricing_type' => 'cod',
                'cost' => 0,
                'label' => 'پس‌کرایه (پرداخت در محل)',
            ];
        }

        return [
            'available' => true,
            'pricing_type' => 'fixed',
            'cost' => max(0, $effectiveCost),
            'label' => number_format(max(0, $effectiveCost)) . ' تومان',
        ];
    }
}