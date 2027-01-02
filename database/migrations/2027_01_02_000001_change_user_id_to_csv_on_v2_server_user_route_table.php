<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_server_user_route', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropUnique(['group_id', 'user_id']);
            $table->dropIndex(['user_id']);
            $table->string('user_id', 255)->change();
        });
    }

    public function down(): void
    {
        DB::table('v2_server_user_route')->chunkById(100, function ($routes) {
            foreach ($routes as $route) {
                $firstUserId = collect(explode(',', (string) $route->user_id))
                    ->map(fn ($id) => trim($id))
                    ->filter(fn ($id) => $id !== '' && ctype_digit($id))
                    ->map(fn ($id) => (int) $id)
                    ->first();

                if ($firstUserId === null) {
                    DB::table('v2_server_user_route')->where('id', $route->id)->delete();
                    continue;
                }

                DB::table('v2_server_user_route')
                    ->where('id', $route->id)
                    ->update(['user_id' => $firstUserId]);
            }
        });

        Schema::table('v2_server_user_route', function (Blueprint $table) {
            $table->integer('user_id')->change();
            $table->index('user_id');
            $table->unique(['group_id', 'user_id']);
            $table->foreign('user_id')->references('id')->on('v2_user')->cascadeOnDelete();
        });
    }
};
