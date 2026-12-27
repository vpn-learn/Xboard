<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExpenseBill extends Model
{
    public const CATEGORY_SERVER = 'server';
    public const CATEGORY_DIVIDEND = 'dividend';
    public const CATEGORY_OTHER = 'other';

    public const DIRECTION_INCOME = 'income';
    public const DIRECTION_EXPENSE = 'expense';

    public const CATEGORIES = [
        self::CATEGORY_SERVER => '服务器',
        self::CATEGORY_DIVIDEND => '分红',
        self::CATEGORY_OTHER => '其它',
    ];

    public const DIRECTIONS = [
        self::DIRECTION_INCOME => '收入',
        self::DIRECTION_EXPENSE => '支出',
    ];

    protected $table = 'v2_expense_bill';

    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'integer',
        'bill_at' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];
}
