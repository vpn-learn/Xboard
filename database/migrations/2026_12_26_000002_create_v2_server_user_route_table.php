<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_server_user_route', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->integer('group_id')->index();
            $table->integer('user_id')->index();
            $table->string('outbound_tag', 64);
            $table->boolean('enabled')->default(true);
            $table->text('description')->nullable();
            $table->timestamps();

            $table->foreign('group_id')->references('id')->on('v2_server_group')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('v2_user')->cascadeOnDelete();
            $table->unique(['group_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_server_user_route');
    }
};
