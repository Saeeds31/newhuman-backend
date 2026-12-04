<?php

namespace Modules\Orders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Services\SmsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Coupons\Services\CouponService;
use Modules\Gateway\Models\GatewayTransaction;
use Modules\Notifications\Services\NotificationService;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Http\Requests\OrderStoreRequest;
use Modules\Orders\Http\Requests\OrderUpdateRequest;
use Modules\Orders\Models\Order;
use Modules\Orders\Models\ShippingMethod;
use Modules\Orders\Services\PaymentService;
use Modules\Products\Models\Product;
use Modules\Users\Models\User;
use Modules\Wallet\Models\Wallet;

class OrdersController extends Controller
{
    /**
     * لیست سفارش‌ها
     */
    public function index(Request $request)
    {
        $query = Order::with(['user', 'product.productType', 'province', 'city', 'shippingMethod'])->orderByDesc('id');

        if ($search = $request->get('q')) {
            $query->whereHas('user', function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%");
            });
        }

        $orders = $query->paginate(20);

        return response()->json([
            'message' => "لیست سفارشات",
            'data' => $orders,
            'success' => true
        ]);
    }

    /**
     * ایجاد سفارش جدید
     */
    public function store(OrderStoreRequest $request, NotificationService $notifications)
    {
        $data = $request->validate([
            'user_id'               => 'required|exists:users,id',
            'product_id'            => 'required|exists:products,id',
            'quantity'              => 'nullable|integer|min:1',
            'subtotal'              => 'required|numeric|min:0',
            'discount_amount'       => 'nullable|numeric|min:0',
            'total'                 => 'required|numeric|min:0',
            'payment_method'        => 'nullable|string|max:50',
            'payment_status'        => 'nullable|in:pending,paid,failed',
            'status'                => 'nullable|in:pending,processing,completed,cancelled',
            'receiver_name'         => 'nullable|string|max:150',
            'receiver_mobile'       => 'nullable|string|max:20',
            'postal_code'           => 'nullable|string|max:20',
            'shipping_address'      => 'nullable|string|max:1000',
            'shipping_method_id'    => 'nullable|exists:shipping_methods,id',
            'shipping_method_title' => 'nullable|string|max:150',
            'shipping_pricing_type' => 'nullable|string|max:20',
            'shipping_cost'         => 'nullable|integer|min:0',
            'province_id'           => 'nullable|exists:provinces,id',
            'city_id'               => 'nullable|exists:cities,id',
        ]);

        $data['quantity'] = max(1, (int) ($data['quantity'] ?? 1));

        $order = Order::create($data);
        $notifications->create(
            "ثبت سفارش",
            " یک سفارش در سیستم ثبت شد",
            "notification_order",
            ['order' => $order->id]
        );

        return response()->json($order->load(['user', 'product', 'province', 'city', 'shippingMethod']), 201);
    }

    /**
     * نمایش جزئیات سفارش
     */
    public function show(Order $order)
    {
        return response()->json([
            'message' => 'جزئیات سفارش',
            'success' => true,
            'data' => $order->load(['user', 'product.productType', 'province', 'city', 'shippingMethod'])
        ]);
    }

    /**
     * بروزرسانی سفارش
     */
    public function update(OrderUpdateRequest $request, Order $order, NotificationService $notifications)
    {
        $data = $request->validate([
            'user_id'               => 'sometimes|exists:users,id',
            'product_id'            => 'sometimes|exists:products,id',
            'quantity'              => 'sometimes|integer|min:1',
            'subtotal'              => 'sometimes|numeric|min:0',
            'discount_amount'       => 'nullable|numeric|min:0',
            'total'                 => 'sometimes|numeric|min:0',
            'payment_method'        => 'nullable|string|max:50',
            'payment_status'        => 'nullable|in:pending,paid,failed',
            'status'                => 'nullable|in:pending,processing,shipped,completed,cancelled,canceled',
            'receiver_name'         => 'nullable|string|max:150',
            'receiver_mobile'       => 'nullable|string|max:20',
            'postal_code'           => 'nullable|string|max:20',
            'shipping_address'      => 'nullable|string|max:1000',
            'shipping_method_id'    => 'nullable|exists:shipping_methods,id',
            'shipping_method_title' => 'nullable|string|max:150',
            'shipping_pricing_type' => 'nullable|string|max:20',
            'shipping_cost'         => 'nullable|integer|min:0',
            'province_id'           => 'nullable|exists:provinces,id',
            'city_id'               => 'nullable|exists:cities,id',
        ]);

        $order->update($data);
        $notifications->create(
            "ویرایش سفارش",
            " یک سفارش در سیستم ویرایش شد",
            "notification_order",
            ['order' => $order->id]
        );

        return response()->json($order->load(['user', 'product', 'province', 'city', 'shippingMethod']));
    }

    public function storeInAdmin(Request $request, NotificationService $notifications)
    {
        $data = $request->validate([
            'user_id'               => 'required|exists:users,id',
            'product_id'            => 'required|exists:products,id',
            'quantity'              => 'nullable|integer|min:1',
            'subtotal'              => 'required|numeric|min:0',
            'discount_amount'       => 'nullable|numeric|min:0',
            'total'                 => 'required|numeric|min:0',
            'receiver_name'         => 'nullable|string|max:150',
            'receiver_mobile'       => 'nullable|string|max:20',
            'postal_code'           => 'nullable|string|max:20',
            'shipping_address'      => 'nullable|string|max:1000',
            'shipping_method_id'    => 'nullable|exists:shipping_methods,id',
            'shipping_method_title' => 'nullable|string|max:150',
            'shipping_pricing_type' => 'nullable|string|max:20',
            'shipping_cost'         => 'nullable|integer|min:0',
            'province_id'           => 'nullable|exists:provinces,id',
            'city_id'               => 'nullable|exists:cities,id',
        ]);

        return DB::transaction(function () use ($data, $notifications) {
            $user = User::with(['wallet'])->findOrFail($data['user_id']);

            if (empty($user->wallet)) {
                Wallet::create([
                    'user_id' => $user->id,
                    'balance' => 0,
                ]);
                $user->load('wallet');
            }

            if ($user->wallet->balance < $data['total']) {
                return response()->json(['message' => 'موجودی کیف پول کافی نیست'], 422);
            }

            $order = Order::create([
                'user_id'               => $data['user_id'],
                'product_id'            => $data['product_id'],
                'quantity'              => max(1, (int) ($data['quantity'] ?? 1)),
                'subtotal'              => $data['subtotal'],
                'discount_amount'       => $data['discount_amount'] ?? 0,
                'total'                 => $data['total'],
                'payment_method'        => "wallet",
                'payment_status'        => "paid",
                'status'                => "processing",
                'receiver_name'         => $data['receiver_name'] ?? $user->full_name,
                'receiver_mobile'       => $data['receiver_mobile'] ?? $user->mobile,
                'postal_code'           => $data['postal_code'] ?? null,
                'shipping_address'      => $data['shipping_address'] ?? null,
                'shipping_method_id'    => $data['shipping_method_id'] ?? null,
                'shipping_method_title' => $data['shipping_method_title'] ?? null,
                'shipping_pricing_type' => $data['shipping_pricing_type'] ?? null,
                'shipping_cost'         => (int) ($data['shipping_cost'] ?? 0),
                'province_id'           => $data['province_id'] ?? null,
                'city_id'               => $data['city_id'] ?? null,
            ]);

            $user->wallet()->update([
                'balance' => $user->wallet->balance - $data['total'],
            ]);

            $user->wallet->transactions()->create([
                'type' => 'debit',
                'amount' => $data['total'],
                'description' => "پرداخت برای سفارش #{$order->id}",
            ]);

            $notifications->create(
                "ثبت سفارش",
                "یک سفارش در پنل ادمین ثبت شد",
                "notification_order",
                ['order' => $order->id]
            );

            return response()->json($order->load(['user', 'product', 'province', 'city', 'shippingMethod']), 201);
        });
    }

    public function changeStatus(Request $request, Order $order, NotificationService $notifications)
    {
        $data = $request->validate([
            'status' => 'required|in:pending,processing,shipped,completed,canceled,returned,reserved',
        ]);

        if (isset($data['status'])) {
            if ($order->status == 'processing' && $data['status'] === 'canceled') {
                if ($order->payment_status === 'paid') {
                    $order->user->wallet()->increment('balance', $order->total);
                    $order->user->wallet->transactions()->create([
                        'type' => 'credit',
                        'amount' => $order->total,
                        'description' => "Refund for canceled order #{$order->id}",
                    ]);
                }
            }
            $order->status = $data['status'];
        }

        $order->save();

        $notifications->create(
            "تغییر وضعیت",
            " یک سفارش در سیستم تغییر وضعیت پیدا کرد",
            "notification_order",
            ['order' => $order->id]
        );

        try {
            $receiverName = $order->receiver_name ?: $order->user?->full_name;
            $smsService = new SmsService();
            $smsService->sendToKavenegar('change-order-status', $order->user->mobile, $order->id, [
                'token20' => $order->user->getDisplayName($receiverName),
                'token2' => $order->status_label
            ]);
        } catch (\Throwable $e) {
            // جلوگیری از خطا در صورت اختلال پیامک
        }

        return response()->json([
            'message' => 'وضعیت سفارش با موفقیت تغییر کرد',
            'order'   => $order->load(['user', 'product'])
        ]);
    }

    public function todaysOrders()
    {
        $today = Carbon::today();
        $orders = Order::with(['user', 'product'])
            ->whereDate('created_at', $today)
            ->where('status', "processing")
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'تعداد سفارشات امروز',
            'data'    => $orders
        ]);
    }

    public function checkout(Request $request, NotificationService $notifications)
    {
        $user = $request->user();

        $dataValidated = $request->validate([
            'product_id'         => 'required|exists:products,id',
            'quantity'           => 'nullable|integer|min:1|max:100',
            'payment_method'     => 'required|in:wallet,online,hybrid',
            'coupon_code'        => 'nullable|string',
            'gateway'            => 'required_if:payment_method,online,hybrid|nullable|in:zarinpal,payir,saman',
            'receiver_name'      => 'nullable|string|max:150',
            'receiver_mobile'    => 'nullable|string|max:20',
            'postal_code'        => 'nullable|string|max:20',
            'shipping_address'   => 'nullable|string|max:1000',
            'shipping_method_id' => 'nullable|integer|exists:shipping_methods,id',
            'province_id'        => 'nullable|integer|exists:provinces,id',
            'city_id'            => 'nullable|integer|exists:cities,id',
        ]);

        $product = Product::with('productType')->findOrFail($dataValidated['product_id']);
        $bookMeta = is_array($product->book_meta)
            ? $product->book_meta
            : (json_decode((string) ($product->book_meta ?? '{}'), true) ?: []);

        $isBookProduct = $product->productType?->slug === 'printed-book';
        $bookFormat = $bookMeta['format'] ?? 'printed'; // printed | pdf
        $requiresShipping = $isBookProduct && $bookFormat !== 'pdf';
        $isWebinarProduct = $product->productType?->slug === 'webinar' || !empty($bookMeta['event_format']); if ($isWebinarProduct) { if ($product->registration_deadline && now()->gt($product->registration_deadline)) { return response()->json(['message' => 'مهلت ثبت‌نام در این رویداد به پایان رسیده است.'], 422); } if ($product->end_date && now()->gt($product->end_date)) { return response()->json(['message' => 'زمان برگزاری این رویداد به پایان رسیده است.'], 422); } $reqQty = max(1, (int) ($dataValidated['quantity'] ?? 1)); if ($product->max_attendees !== null && $product->max_attendees > 0) { $rem = max(0, (int) $product->max_attendees - (int) ($product->sold_count ?? 0)); if ($rem < $reqQty) { return response()->json(['message' => $rem === 0 ? 'ظرفیت ثبت‌نام این رویداد تکمیل شده است.' : "تنها {$rem} ظرفیت برای این رویداد باقی مانده است."], 422); } } }

        // اگر کتاب PDF دیجیتال است تعداد همیشه ۱ باشد
        $quantity = ($isBookProduct && $bookFormat === 'pdf')
            ? 1
            : max(1, (int) ($dataValidated['quantity'] ?? 1));

        // فقط برای کتاب‌های فیزیکی (غیر PDF) نشانی پستی الزامی است
        if ($requiresShipping && empty(trim((string) ($dataValidated['shipping_address'] ?? '')))) {
            return response()->json([
                'message' => 'برای سفارش نسخه چاپی کتاب، وارد کردن نشانی پستی الزامی است.',
            ], 422);
        }

        $unitPrice = $product->isChild()
            ? ($product->is_child_free ? 0 : (int) ($product->child_discount_price ?? $product->child_price ?? 0))
            : ($product->is_free ? 0 : (int) ($product->final_price ?: ($product->sale_price ?? $product->price ?? 0)));
        $subtotal = $unitPrice * $quantity;
        $discountAmount = 0;
        $coupon = null;

        if ($request->filled('coupon_code')) {
            $couponResult = (new CouponService)->validateAndCalculate($request->coupon_code, $subtotal, $user->id);
            if (!$couponResult['success']) {
                return response()->json(['message' => $couponResult['message']], 422);
            }
            $discountAmount = $couponResult['discount'];
            $coupon = $couponResult['coupon'];
        }

        $itemsPayable = max(0, $subtotal - $discountAmount);

        $provinceId = $requiresShipping && !empty($dataValidated['province_id'])
            ? (int) $dataValidated['province_id']
            : null;
        $cityId = $requiresShipping && !empty($dataValidated['city_id'])
            ? (int) $dataValidated['city_id']
            : null;

        $shippingMethodId = null;
        $shippingMethodTitle = null;
        $shippingPricingType = null;
        $shippingCost = 0;

        if ($requiresShipping) {
            $hasActiveShippingMethods = ShippingMethod::where('is_active', true)->exists();

            if (!empty($dataValidated['shipping_method_id'])) {
                $shippingMethod = ShippingMethod::with('rules')
                    ->where('is_active', true)
                    ->find($dataValidated['shipping_method_id']);

                if (!$shippingMethod) {
                    return response()->json([
                        'message' => 'روش ارسال انتخاب‌شده معتبر یا فعال نیست.',
                    ], 422);
                }

                $quote = $shippingMethod->resolveQuote($provinceId, $cityId, $itemsPayable);
                if (!$quote['available']) {
                    return response()->json([
                        'message' => 'روش ارسال انتخاب‌شده برای شهر شما در دسترس نیست.',
                    ], 422);
                }

                $shippingMethodId = $shippingMethod->id;
                $shippingMethodTitle = $shippingMethod->title;
                $shippingPricingType = $quote['pricing_type'];
                $shippingCost = (int) $quote['cost'];
            } elseif ($hasActiveShippingMethods) {
                return response()->json([
                    'message' => 'لطفاً روش ارسال سفارش را انتخاب کنید.',
                ], 422);
            }
        }

        $total = max(0, $itemsPayable + $shippingCost);

        $walletBalance = $user->wallet?->balance ?? 0;
        $fromWallet = 0;
        $toPayOnline = $total;

        if ($request->payment_method === 'wallet') {
            if ($walletBalance >= $total) {
                $fromWallet = $total;
                $toPayOnline = 0;
            } else {
                return response()->json([
                    'message' => "موجودی کیف پول کافی نیست. موجودی: {$walletBalance} تومان",
                    'wallet_balance' => $walletBalance
                ], 422);
            }
        } elseif ($request->payment_method === 'hybrid') {
            if ($walletBalance > 0) {
                $fromWallet = min($walletBalance, $total);
                $toPayOnline = $total - $fromWallet;
            }
        }

        $finalStatus = OrderStatus::PROCESSING->value;

        return DB::transaction(function () use (
            $notifications,
            $user,
            $subtotal,
            $product,
            $quantity,
            $discountAmount,
            $total,
            $fromWallet,
            $toPayOnline,
            $request,
            $dataValidated,
            $requiresShipping,
            $shippingMethodId,
            $shippingMethodTitle,
            $shippingPricingType,
            $shippingCost,
            $provinceId,
            $cityId,
            $coupon,
            $finalStatus,
            $walletBalance
        ) {
            $order = Order::create([
                'user_id'               => $user->id,
                'subtotal'              => $subtotal,
                'product_id'            => $product->id,
                'quantity'              => $quantity,
                'discount_amount'       => $discountAmount,
                'total'                 => $total,
                'payment_method'        => $request->payment_method,
                'payment_status'        => $toPayOnline > 0 ? 'pending' : 'paid',
                'status'                => $finalStatus,
                'wallet_payment'        => $fromWallet,
                'online_payment'        => $toPayOnline,
                'receiver_name'         => $requiresShipping ? ($dataValidated['receiver_name'] ?? $user->full_name) : null,
                'receiver_mobile'       => $requiresShipping ? ($dataValidated['receiver_mobile'] ?? $user->mobile) : null,
                'postal_code'           => $requiresShipping ? ($dataValidated['postal_code'] ?? null) : null,
                'shipping_address'      => $requiresShipping ? ($dataValidated['shipping_address'] ?? null) : null,
                'shipping_method_id'    => $requiresShipping ? $shippingMethodId : null,
                'shipping_method_title' => $requiresShipping ? $shippingMethodTitle : null,
                'shipping_pricing_type' => $requiresShipping ? $shippingPricingType : null,
                'shipping_cost'         => $requiresShipping ? $shippingCost : 0,
                'province_id'           => $requiresShipping ? $provinceId : null,
                'city_id'               => $requiresShipping ? $cityId : null,
            ]);

            if ($coupon) {
                (new CouponService)->applyCoupon($coupon, $user->id);
                $order->coupon_id = $coupon->id;
                $order->save();
            }

            if ($fromWallet > 0 && $user->wallet) {
                $user->wallet->update(['balance' => $walletBalance - $fromWallet]);
                $user->wallet->transactions()->create([
                    'type'        => 'debit',
                    'amount'      => $fromWallet,
                    'description' => "پرداخت برای سفارش #{$order->id}",
                    'order_id'    => $order->id,
                ]);
            }

            if ($toPayOnline > 0) {
                $gateway = $request->get('gateway', config('payment.default', 'zarinpal'));

                $transaction = GatewayTransaction::create([
                    'order_id' => $order->id,
                    'user_id'  => $user->id,
                    'amount'   => $toPayOnline,
                    'gateway'  => $gateway,
                    'status'   => 'pending',
                ]);

                $paymentService = new PaymentService();
                $paymentResult = $paymentService->requestPayment($order, $gateway, [
                    'transaction_id' => $transaction->id,
                    'callback_url'   => route('gateway.callback.show', $transaction->id)
                ]);

                if (!$paymentResult['success']) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'خطا در اتصال به درگاه پرداخت',
                        'error'   => $paymentResult['message'] ?? 'Unknown error'
                    ], 500);
                }

                $notifications->create(
                    "سفارش در انتظار پرداخت",
                    "مبلغ {$toPayOnline} تومان باقی مانده است",
                    "notification_order",
                    ['order' => $order->id]
                );

                return response()->json([
                    'order'        => $order->load(['product', 'province', 'city', 'shippingMethod']),
                    'payment_info' => [
                        'from_wallet'    => $fromWallet,
                        'to_pay_online'  => $toPayOnline,
                        'transaction_id' => $transaction->id,
                        'gateway'        => $gateway,
                        'gateway_url'    => $paymentResult['payment_url'],
                    ],
                ], 201);
            }

            $message = "سفارش با موفقیت ثبت و پرداخت شد";

            $notifications->create(
                "سفارش تکمیل شد",
                $message,
                "notification_order",
                ['order' => $order->id]
            );

            try {
                $smsService = new SmsService();
                $smsService->sendOrderConfirmationSms($order);
                $smsService->sendToAdmins('customer-order-admin', $order->id);
            } catch (\Throwable $e) {
                // جلوگیری از لغو تراکنش در صورت اختلال موقت پنل پیامک
            }

            return response()->json([
                'order'   => $order->load(['product', 'province', 'city', 'shippingMethod']),
                'message' => $message,
            ], 201);
        });
    }

    public function checkoutSummary(Request $request)
    {
        $user = $request->user();
        $product = Product::findOrFail($request->input('product_id'));
        $quantity = max(1, (int) $request->input('quantity', 1));
        $couponDiscount = 0;
        $coupon = null;
        $unitPrice = $product->isChild()
            ? ($product->is_child_free ? 0 : (int) ($product->child_discount_price ?? $product->child_price ?? 0))
            : ($product->is_free ? 0 : (int) ($product->final_price ?: ($product->sale_price ?? $product->price ?? 0)));
        $subtotal = $unitPrice * $quantity;

        if ($request->filled('coupon_code')) {
            $couponResult = (new CouponService)->validateAndCalculate($request->coupon_code, $subtotal, $user->id);

            if (!$couponResult['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $couponResult['message']
                ], 422);
            }

            $couponDiscount = $couponResult['discount'];
            $coupon = $couponResult['coupon'];
        }

        $itemsPayable = max(0, $subtotal - $couponDiscount);
        $shippingCost = 0;

        if ($request->filled('shipping_method_id')) {
            $shippingMethod = ShippingMethod::with('rules')->find((int) $request->input('shipping_method_id'));
            if ($shippingMethod) {
                $quote = $shippingMethod->resolveQuote(
                    $request->filled('province_id') ? (int) $request->input('province_id') : null,
                    $request->filled('city_id') ? (int) $request->input('city_id') : null,
                    $itemsPayable
                );
                if ($quote['available']) {
                    $shippingCost = (int) $quote['cost'];
                }
            }
        }

        $payable = max(0, $itemsPayable + $shippingCost);

        return response()->json([
            'success' => true,
            'summary' => [
                'subtotal'        => (int) $subtotal,
                'quantity'        => (int) $quantity,
                'coupon_discount' => (int) $couponDiscount,
                'shipping_cost'   => (int) $shippingCost,
                'payable_amount'  => (int) $payable,
            ],
            'coupon' => $coupon?->code ?? null,
        ]);
    }

    public function userDashboardOrders(Request $request)
    {
        $user = $request->user();

        $query = Order::with(['product.productType', 'province', 'city', 'shippingMethod'])
            ->where('user_id', $user->id);

        if ($status = $request->get('status')) {
            $query->where('status', $status);
        }

        if ($paymentStatus = $request->get('payment_status')) {
            $query->where('payment_status', $paymentStatus);
        }

        if ($fromDate = $request->get('from_date')) {
            $query->whereDate('created_at', '>=', $fromDate);
        }

        if ($toDate = $request->get('to_date')) {
            $query->whereDate('created_at', '<=', $toDate);
        }

        $query->orderBy('created_at', 'desc');
        $orders = $query->paginate(15);

        return response()->json([
            'orders' => $orders,
        ]);
    }

    public function userDashboardOrderDetail(Request $request, $orderId)
    {
        $user = $request->user();

        $order = Order::with([
            'product',
            'user',
            'province',
            'city',
            'shippingMethod',
        ])->where('id', $orderId)
            ->where('user_id', $user->id)
            ->first();

        if (!$order) {
            return response()->json([
                'message' => 'سفارش پیدا نشد یا دسترسی ندارید.'
            ], 404);
        }

        return response()->json([
            'order' => $order,
        ]);
    }
}