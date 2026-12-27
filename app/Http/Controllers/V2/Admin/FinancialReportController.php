<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

class FinancialReportController extends Controller
{
    public function fetch()
    {
        $orderRows = DB::table('v2_order')
            ->selectRaw('DATE(FROM_UNIXTIME(CASE WHEN paid_at > 0 THEN paid_at ELSE created_at END)) as date, SUM(total_amount) as order_income')
            ->whereNotIn('status', [Order::STATUS_PENDING, Order::STATUS_CANCELLED])
            ->whereRaw('(CASE WHEN paid_at > 0 THEN paid_at ELSE created_at END) > 0')
            ->groupBy('date')
            ->get()
            ->keyBy('date');

        $commissionRows = DB::table('v2_commission_log')
            ->selectRaw('DATE(FROM_UNIXTIME(created_at)) as date, SUM(get_amount) as commission')
            ->where('created_at', '>', 0)
            ->groupBy('date')
            ->get()
            ->keyBy('date');

        $expenseRows = DB::table('v2_expense_bill')
            ->selectRaw("DATE(FROM_UNIXTIME(bill_at)) as date, SUM(CASE WHEN direction = 'income' THEN amount ELSE -amount END) as expense_net")
            ->where('bill_at', '>', 0)
            ->groupBy('date')
            ->get()
            ->keyBy('date');

        $dates = $orderRows->keys()
            ->merge($commissionRows->keys())
            ->merge($expenseRows->keys())
            ->unique()
            ->sortDesc()
            ->values();

        $orderIncomeTotal = 0;
        $commissionTotal = 0;
        $expenseTotal = 0;
        $list = [];

        foreach ($dates as $date) {
            $orderIncome = (int) ($orderRows->get($date)->order_income ?? 0);
            $commission = (int) ($commissionRows->get($date)->commission ?? 0);
            $expense = (int) ($expenseRows->get($date)->expense_net ?? 0);
            $total = $orderIncome - $commission + $expense;

            $orderIncomeTotal += $orderIncome;
            $commissionTotal += $commission;
            $expenseTotal += $expense;

            $list[] = [
                'date' => $date,
                'total' => $total,
                'expense' => $expense,
                'order_income' => $orderIncome,
                'commission' => $commission,
            ];
        }

        return $this->success([
            'summary' => [
                'total_balance' => $orderIncomeTotal - $commissionTotal + $expenseTotal,
                'order_income' => $orderIncomeTotal,
                'commission' => $commissionTotal,
                'expense' => $expenseTotal,
            ],
            'list' => $list,
        ]);
    }
}
