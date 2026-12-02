<?php

namespace Modules\Orders\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Orders\Models\ShippingMethod;

class ShippingMethodsController extends Controller
{
    /**
     * لیست روش‌های ارسال در پنل ادمین
     */
    public function index(Request $request)
    {
        $query = ShippingMethod::with(['rules.province', 'rules.city'])
            ->orderBy('sort_order')
            ->orderByDesc('id');

        if ($search = trim((string) $request->get('search', ''))) {
            $query->where('title', 'like', "%{$search}%");
        }

        $methods = $query->get()->map(function ($method) {
            $method->status = $method->is_active ? 1 : 0;
            return $method;
        });

        return response()->json([
            'success' => true,
            'message' => 'لیست روش‌های ارسال',
            'data'    => $methods,
        ]);
    }

    /**
     * ایجاد روش ارسال جدید در پنل ادمین
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title'                   => 'required|string|max:150',
            'description'             => 'nullable|string|max:1000',
            'pricing_type'            => 'nullable|in:fixed,cod,free',
            'cost'                    => 'nullable|integer|min:0',
            'free_shipping_threshold' => 'nullable|integer|min:0',
            'is_active'               => 'nullable',
            'status'                  => 'nullable',
            'sort_order'              => 'nullable|integer',
            'icon'                    => 'nullable|file|mimes:jpg,jpeg,png,webp,svg|max:2048',
            'rules'                   => 'nullable|array',
            'rules.*.province_id'     => 'nullable|integer|exists:provinces,id',
            'rules.*.city_id'         => 'nullable|integer|exists:cities,id',
            'rules.*.pricing_type'    => 'required_with:rules|in:fixed,cod,free,unavailable',
            'rules.*.cost'            => 'nullable|integer|min:0',
        ]);

        return DB::transaction(function () use ($request, $validated) {
            $iconPath = null;
            if ($request->hasFile('icon')) {
                $iconPath = $request->file('icon')->store('shipping-methods', 'public');
            }

            $isActive = $request->has('is_active')
                ? filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN)
                : ($request->has('status') ? (bool) ((int) $request->input('status')) : true);

            $pricingType = $validated['pricing_type'] ?? 'fixed';
            $cost = $pricingType === 'fixed' ? (int) ($validated['cost'] ?? 0) : 0;

            $method = ShippingMethod::create([
                'title'                   => $validated['title'],
                'description'             => $validated['description'] ?? null,
                'pricing_type'            => $pricingType,
                'cost'                    => $cost,
                'free_shipping_threshold' => !empty($validated['free_shipping_threshold'])
                    ? (int) $validated['free_shipping_threshold']
                    : null,
                'icon'                    => $iconPath,
                'is_active'               => $isActive,
                'sort_order'              => (int) ($validated['sort_order'] ?? 0),
            ]);

            $this->syncRules($method, $validated['rules'] ?? []);

            $method->load(['rules.province', 'rules.city']);
            $method->status = $method->is_active ? 1 : 0;

            return response()->json([
                'success' => true,
                'message' => 'روش ارسال با موفقیت ایجاد شد',
                'data'    => $method,
            ], 201);
        });
    }

    /**
     * نمایش جزئیات یک روش ارسال
     */
    public function show($id)
    {
        $method = ShippingMethod::with(['rules.province', 'rules.city'])->findOrFail($id);
        $method->status = $method->is_active ? 1 : 0;

        return response()->json([
            'success' => true,
            'message' => 'جزئیات روش ارسال',
            'data'    => $method,
        ]);
    }

    /**
     * ویرایش روش ارسال
     */
    public function update(Request $request, $id)
    {
        $method = ShippingMethod::findOrFail($id);

        $validated = $request->validate([
            'title'                   => 'required|string|max:150',
            'description'             => 'nullable|string|max:1000',
            'pricing_type'            => 'nullable|in:fixed,cod,free',
            'cost'                    => 'nullable|integer|min:0',
            'free_shipping_threshold' => 'nullable|integer|min:0',
            'is_active'               => 'nullable',
            'status'                  => 'nullable',
            'sort_order'              => 'nullable|integer',
            'icon'                    => 'nullable|file|mimes:jpg,jpeg,png,webp,svg|max:2048',
            'rules'                   => 'nullable|array',
            'rules.*.province_id'     => 'nullable|integer|exists:provinces,id',
            'rules.*.city_id'         => 'nullable|integer|exists:cities,id',
            'rules.*.pricing_type'    => 'required_with:rules|in:fixed,cod,free,unavailable',
            'rules.*.cost'            => 'nullable|integer|min:0',
        ]);

        return DB::transaction(function () use ($request, $method, $validated) {
            if ($request->hasFile('icon')) {
                if ($method->icon && Storage::disk('public')->exists($method->icon)) {
                    Storage::disk('public')->delete($method->icon);
                }
                $method->icon = $request->file('icon')->store('shipping-methods', 'public');
            }

            $isActive = $request->has('is_active')
                ? filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN)
                : ($request->has('status') ? (bool) ((int) $request->input('status')) : $method->is_active);

            $pricingType = $validated['pricing_type'] ?? $method->pricing_type;
            $cost = $pricingType === 'fixed' ? (int) ($validated['cost'] ?? 0) : 0;

            $method->update([
                'title'                   => $validated['title'],
                'description'             => $validated['description'] ?? null,
                'pricing_type'            => $pricingType,
                'cost'                    => $cost,
                'free_shipping_threshold' => !empty($validated['free_shipping_threshold'])
                    ? (int) $validated['free_shipping_threshold']
                    : null,
                'is_active'               => $isActive,
                'sort_order'              => (int) ($validated['sort_order'] ?? $method->sort_order),
            ]);

            if ($request->has('rules')) {
                $this->syncRules($method, $validated['rules'] ?? []);
            } elseif ($request->boolean('clear_rules')) {
                $method->rules()->delete();
            }

            $method->load(['rules.province', 'rules.city']);
            $method->status = $method->is_active ? 1 : 0;

            return response()->json([
                'success' => true,
                'message' => 'روش ارسال با موفقیت ویرایش شد',
                'data'    => $method,
            ]);
        });
    }

    /**
     * حذف روش ارسال
     */
    public function destroy($id)
    {
        $method = ShippingMethod::findOrFail($id);
        if ($method->icon && Storage::disk('public')->exists($method->icon)) {
            Storage::disk('public')->delete($method->icon);
        }
        $method->delete();

        return response()->json([
            'success' => true,
            'message' => 'روش ارسال با موفقیت حذف شد',
        ]);
    }

    /**
     * دریافت لیست روش‌های ارسال فعال و محاسبه نرخ بر اساس استان/شهر برای فرانت‌اند
     */
    public function frontIndex(Request $request)
    {
        $provinceId = $request->filled('province_id') ? (int) $request->input('province_id') : null;
        $cityId     = $request->filled('city_id') ? (int) $request->input('city_id') : null;
        $subtotal   = max(0, (int) $request->input('subtotal', 0));

        $methods = ShippingMethod::with('rules')
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(function (ShippingMethod $method) use ($provinceId, $cityId, $subtotal) {
                $quote = $method->resolveQuote($provinceId, $cityId, $subtotal);
                return [
                    'id'           => $method->id,
                    'title'        => $method->title,
                    'description'  => $method->description,
                    'icon'         => $method->icon,
                    'available'    => $quote['available'],
                    'pricing_type' => $quote['pricing_type'],
                    'cost'                    => $quote['cost'],
                    'free_shipping_threshold' => $method->free_shipping_threshold,
                    'label'                   => $quote['label'],
                    'rules'                   => $method->rules->map(fn ($r) => ['id' => $r->id, 'province_id' => $r->province_id, 'city_id' => $r->city_id, 'pricing_type' => $r->pricing_type, 'cost' => (int) $r->cost])->values(),
                ];
            })
            ->filter(fn ($item) => $item['available'])
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'روش‌های ارسال فعال',
            'data'    => $methods,
        ]);
    }

    private function syncRules(ShippingMethod $method, array $rules): void
    {
        $method->rules()->delete();

        foreach ($rules as $rule) {
            $provinceId = !empty($rule['province_id']) ? (int) $rule['province_id'] : null;
            $cityId     = !empty($rule['city_id']) ? (int) $rule['city_id'] : null;

            if (!$provinceId && !$cityId) {
                continue;
            }

            $ruleType = $rule['pricing_type'] ?? 'free';
            $ruleCost = $ruleType === 'fixed' ? max(0, (int) ($rule['cost'] ?? 0)) : 0;

            $method->rules()->create([
                'province_id'  => $provinceId,
                'city_id'      => $cityId,
                'pricing_type' => $ruleType,
                'cost'         => $ruleCost,
            ]);
        }
    }
}