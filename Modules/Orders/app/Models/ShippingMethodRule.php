<?php

namespace Modules\Orders\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Locations\Models\City;
use Modules\Locations\Models\Province;

class ShippingMethodRule extends Model
{
    protected $fillable = [
        'shipping_method_id',
        'province_id',
        'city_id',
        'pricing_type',
        'cost',
    ];

    protected $casts = [
        'province_id' => 'integer',
        'city_id' => 'integer',
        'cost' => 'integer',
    ];

    public function shippingMethod()
    {
        return $this->belongsTo(ShippingMethod::class);
    }

    public function province()
    {
        return $this->belongsTo(Province::class);
    }

    public function city()
    {
        return $this->belongsTo(City::class);
    }
}