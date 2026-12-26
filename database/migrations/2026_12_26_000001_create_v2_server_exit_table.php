<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_server_exit', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('tag', 64)->unique();
            $table->string('protocol', 32);
            $table->json('settings');
            $table->string('proxy_tag', 64)->nullable();
            $table->integer('group_id')->nullable()->index();
            $table->boolean('enabled')->default(true);
            $table->text('description')->nullable();
            $table->timestamps();

            $table->foreign('group_id')->references('id')->on('v2_server_group')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_server_exit');
    }
};
