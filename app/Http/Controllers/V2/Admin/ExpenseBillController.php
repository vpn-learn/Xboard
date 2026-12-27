<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\ExpenseBill;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ExpenseBillController extends Controller
{
    public function fetch(Request $request)
    {
        $current = max(1, (int) $request->input('current', 1));
        $pageSize = min(100, max(1, (int) $request->input('pageSize', 20)));

        $query = ExpenseBill::query();

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($query) use ($search) {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('model', 'like', "%{$search}%")
                    ->orWhere('remark', 'like', "%{$search}%");
            });
        }

        $startDate = trim((string) $request->input('start_date', ''));
        $endDate = trim((string) $request->input('end_date', ''));
        $isValidDate = static function (string $value): bool {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return false;
            }

            [$year, $month, $day] = array_map('intval', explode('-', $value));

            return checkdate($month, $day, $year);
        };

        if ($isValidDate($startDate)) {
            $query->whereRaw('DATE(FROM_UNIXTIME(bill_at)) >= ?', [$startDate]);
        }
        if ($isValidDate($endDate)) {
            $query->whereRaw('DATE(FROM_UNIXTIME(bill_at)) <= ?', [$endDate]);
        }

        $sortField = (string) $request->input('sort_field', 'bill_at');
        $allowedSortFields = ['id', 'name', 'model', 'category', 'direction', 'amount', 'bill_at', 'created_at', 'updated_at'];
        if (!in_array($sortField, $allowedSortFields, true)) {
            $sortField = 'bill_at';
        }
        $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortField, $sortOrder);

        $paginator = $query->paginate($pageSize, ['*'], 'page', $current);
        $paginator->getCollection()->transform(function (ExpenseBill $bill) {
            return [
                'id' => $bill->id,
                'name' => $bill->name,
                'model' => $bill->model,
                'category' => $bill->category,
                'category_name' => ExpenseBill::CATEGORIES[$bill->category] ?? $bill->category,
                'direction' => $bill->direction,
                'direction_name' => ExpenseBill::DIRECTIONS[$bill->direction] ?? $bill->direction,
                'amount' => (int) $bill->amount,
                'amount_yuan' => number_format($bill->amount / 100, 2, '.', ''),
                'bill_at' => $this->timestampValue($bill->bill_at),
                'remark' => $bill->remark,
                'created_at' => $this->timestampValue($bill->created_at),
                'updated_at' => $this->timestampValue($bill->updated_at),
            ];
        });

        return $this->paginate($paginator);
    }

    public function save(Request $request)
    {
        $request->merge([
            'name' => trim((string) $request->input('name', '')),
            'model' => $request->filled('model') ? trim((string) $request->input('model')) : null,
            'remark' => $request->filled('remark') ? trim((string) $request->input('remark')) : null,
        ]);

        $params = $request->validate([
            'id' => 'nullable|integer',
            'name' => 'required|string|max:100',
            'model' => 'nullable|string|max:100',
            'category' => 'required|string|in:' . implode(',', array_keys(ExpenseBill::CATEGORIES)),
            'direction' => 'required|string|in:' . implode(',', array_keys(ExpenseBill::DIRECTIONS)),
            'amount_yuan' => 'required|numeric|gt:0',
            'bill_at' => 'required|integer|min:1',
            'remark' => 'nullable|string',
        ], [
            'name.required' => '请填写名称',
            'name.max' => '名称不能超过 100 个字符',
            'model.max' => '型号SKU不能超过 100 个字符',
            'category.in' => '类型只能是' . implode('、', ExpenseBill::CATEGORIES),
            'direction.in' => '方向只能是收入或支出',
            'amount_yuan.required' => '请填写金额',
            'amount_yuan.numeric' => '金额格式不正确',
            'amount_yuan.gt' => '金额必须大于 0',
            'bill_at.required' => '请选择订单时间',
            'bill_at.integer' => '订单时间格式不正确',
        ]);

        $bill = null;
        if (!empty($params['id'])) {
            $bill = ExpenseBill::find($params['id']);
            if (!$bill) {
                return $this->fail([404, '费用单不存在']);
            }
        }

        $data = [
            'name' => $params['name'],
            'model' => $params['model'] ?? null,
            'category' => $params['category'],
            'direction' => $params['direction'],
            'amount' => (int) round(((float) $params['amount_yuan']) * 100),
            'bill_at' => (int) $params['bill_at'],
            'remark' => $params['remark'] ?? null,
        ];

        try {
            if ($bill) {
                $bill->update($data);
            } else {
                ExpenseBill::create($data);
            }

            return $this->success(true);
        } catch (\Throwable $e) {
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }
    }

    public function drop(Request $request)
    {
        $params = $request->validate([
            'id' => 'required|integer',
        ]);

        $bill = ExpenseBill::find($params['id']);
        if (!$bill) {
            return $this->fail([404, '费用单不存在']);
        }

        try {
            $bill->delete();
            return $this->success(true);
        } catch (\Throwable $e) {
            Log::error($e);
            return $this->fail([500, '删除失败']);
        }
    }

    private function timestampValue($value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (is_numeric($value)) {
            return (int) $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }

        return null;
    }
}
