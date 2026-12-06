<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attempts', fn (Blueprint $table) => $table->timestamp('result_available_at', 6)->nullable());
        Schema::create('result_access_queues', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
            $table->timestamp('next_available_at', 6)->nullable();
        });
        DB::table('result_access_queues')->insert(['id' => 1, 'next_available_at' => null]);
    }

    public function down(): void
    {
        Schema::dropIfExists('result_access_queues');
        Schema::table('attempts', fn (Blueprint $table) => $table->dropColumn('result_available_at'));
    }
};
