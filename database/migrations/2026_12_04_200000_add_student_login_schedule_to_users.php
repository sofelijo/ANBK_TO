<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('student_login_restricted')->default(false);
            $table->foreignId('student_login_schedule_id')->nullable()->constrained('assessment_schedules')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('student_login_schedule_id');
            $table->dropColumn('student_login_restricted');
        });
    }
};
