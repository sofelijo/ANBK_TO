<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attempts', function (Blueprint $table): void {
            $table->timestamp('grading_queued_at')->nullable();
            $table->timestamp('grading_failed_at')->nullable();
            $table->index(['status', 'grading_queued_at']);
        });
    }

    public function down(): void
    {
        Schema::table('attempts', function (Blueprint $table): void {
            $table->dropIndex(['status', 'grading_queued_at']);
            $table->dropColumn(['grading_queued_at', 'grading_failed_at']);
        });
    }
};
