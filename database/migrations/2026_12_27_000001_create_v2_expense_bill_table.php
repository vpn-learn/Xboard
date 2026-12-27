<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_expense_bill', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('model', 100)->nullable();
            $table->string('category', 20)->default('other');
            $table->string('direction', 20)->default('expense');
            $table->unsignedInteger('amount')->comment('金额，单位：分');
            $table->unsignedInteger('bill_at')->index()->comment('订单时间，Unix 时间戳');
            $table->text('remark')->nullable();
            $table->timestamps();

            $table->index('name');
            $table->index('category');
            $table->index('direction');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_expense_bill');
    }
};
