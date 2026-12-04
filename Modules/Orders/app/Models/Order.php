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
        $nowTehran = Carbon::now('Asia/Tehran');
        $paidQuery = self::query()->where(function ($q) {
            $q->whereIn('payment_status', ['paid', 'completed'])
              ->orWhereIn('status', ['paid', 'processing', 'shipped', 'delivered', 'completed']);
        });

        $salesExpr = 'COALESCE(NULLIF(total, 0), NULLIF(subtotal, 0), (COALESCE(wallet_payment, 0) + COALESCE(online_payment, 0)), 0)';
        $totalSales = (int) (clone $paidQuery)->selectRaw("SUM({$salesExpr}) as agg")->value('agg');
        if ($totalSales === 0) {
            $totalSales = (int) self::query()->selectRaw("SUM({$salesExpr}) as agg")->value('agg');
        }

        $startOfTodayUtc = $nowTehran->copy()->startOfDay()->timezone('UTC');
        $endOfTodayUtc   = $nowTehran->copy()->endOfDay()->timezone('UTC');
        $startOf30DaysUtc = $nowTehran->copy()->subDays(29)->startOfDay()->timezone('UTC');

        return [
            'total_orders'   => self::count(),
            'total_sales'    => $totalSales,
            'total_discount' => (int) self::sum('discount_amount'),
            'today_orders'   => self::whereBetween('created_at', [$startOfTodayUtc, $endOfTodayUtc])->count(),
            'month_orders'   => self::where('created_at', '>=', $startOf30DaysUtc)->count(),
        ];
    }

    protected static function booted(): void { static::saved(function (Order $order) { if ($order->product_id) { self::syncProductSoldCount((int) $order->product_id); } }); static::deleted(function (Order $order) { if ($order->product_id) { self::syncProductSoldCount((int) $order->product_id); } }); }
    public static function syncProductSoldCount(int $productId): void { $paidSold = (int) self::where('product_id', $productId)->where('payment_status', 'paid')->whereNotIn('status', ['cancelled', 'canceled', 'refunded', 'failed'])->sum('quantity'); Product::where('id', $productId)->update(['sold_count' => $paidSold]); }
}