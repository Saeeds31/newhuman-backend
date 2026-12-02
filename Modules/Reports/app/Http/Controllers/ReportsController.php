<?php

namespace Modules\Reports\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Modules\Orders\Models\Order;

class ReportsController extends Controller
{
    public function sales(Request $request)
    {
        $nowTehran = Carbon::now('Asia/Tehran');
        $days = max(7, min(60, (int) $request->query('days', 14)));
        $startDate = $nowTehran->copy()->subDays($days - 1)->startOfDay();

        $salesExpr = 'COALESCE(NULLIF(total, 0), NULLIF(subtotal, 0), (COALESCE(wallet_payment, 0) + COALESCE(online_payment, 0)), 0)';

        $orders = Order::query()
            ->where('created_at', '>=', $startDate)
            ->get(['id', 'total', 'subtotal', 'discount_amount', 'wallet_payment', 'online_payment', 'payment_status', 'status', 'created_at']);

        $grouped = $orders->groupBy(function ($o) {
            return Carbon::parse($o->created_at)->timezone('Asia/Tehran')->toDateString();
        });

        $chart = [];
        for ($i = 0; $i < $days; $i++) {
            $d = $startDate->copy()->addDays($i)->toDateString();
            $dayRows = $grouped->get($d, collect());
            $paidRows = $dayRows->filter(function ($o) {
                return in_array(strtolower((string) $o->payment_status), ['paid', 'completed'], true)
                    || in_array(strtolower((string) $o->status), ['paid', 'processing', 'shipped', 'delivered', 'completed'], true);
            });
            $sourceRows = $paidRows->isNotEmpty() ? $paidRows : $dayRows;

            $daySum = $sourceRows->sum(function ($o) {
                $t = (int) ($o->total ?? 0);
                if ($t > 0) return $t;
                $s = (int) ($o->subtotal ?? 0);
                if ($s > 0) return $s;
                return (int) ($o->wallet_payment ?? 0) + (int) ($o->online_payment ?? 0);
            });

            $chart[] = [
                'date' => $d,
                'total_sales' => (int) $daySum,
                'orders_count' => $dayRows->count(),
            ];
        }

        $table = Order::with(['user', 'product'])
            ->orderByDesc('id')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'chart' => $chart,
            'table' => $table,
        ]);
    }
}