<?php

namespace Modules\Orders\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Users\Models\User;
use Carbon\Carbon;
use Modules\Locations\Models\City;
use Modules\Locations\Models\Province;
use Modules\Products\Models\Product;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'subtotal',
        'discount_amount',
        'total',
        'product_id',
        'quantity',
        'payment_method',
        'payment_status',
        'status',
        'wallet_payment',
        'online_payment',
        'coupon_id',
        'receiver_name',
        'receiver_mobile',
        'postal_code',
        'shipping_address',
        'shipping_method_id',
        'shipping_method_title',
        'shipping_pricing_type',
        'shipping_cost',
        'province_id',
        'city_id',
    ];

    protected $casts = [
        'quantity'           => 'integer',
        'shipping_cost'      => 'integer',
        'shipping_method_id' => 'integer',
        'province_id'        => 'integer',
        'city_id'            => 'integer',
    ];

    public function getStatusLabelAttribute()
    {
        $statuses = [
            'pending' => 'در انتظار پرداخت',
            'processing' => 'در حال پردازش',
            'paid' => 'پرداخت شده',
            'shipped' => 'ارسال شده',
            'delivered' => 'تحویل داده شده',
            'cancelled' => 'لغو شده',
            'canceled' => 'لغو شده',
            'completed' => 'کامل شده',
            'returned' => 'مرجوع شده',
            'failed' => 'ناموفق',
        ];

        return $statuses[$this->status] ?? $this->status;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function shippingMethod()
    {
        return $this->belongsTo(ShippingMethod::class, 'shipping_method_id');
    }

    public function province()
    {
        return $this->belongsTo(Province::class, 'province_id');
    }

    public function city()
    {
        return $this->belongsTo(City::class, 'city_id');
    }

    public static function dashboardReport()
    {
        return [
            'total_orders'   => self::count(),
            'total_sales'    => self::sum('total'),
            'total_discount' => self::sum('discount_amount'),
            'today_orders'   => self::whereDate('created_at', Carbon::today())->count(),
            'month_orders'   => self::whereMonth('created_at', Carbon::now()->month)->count(),
        ];
    }
}