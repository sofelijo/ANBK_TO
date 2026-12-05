<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attempts', function (Blueprint $table) {
            // Zero identifies the current attempt; archived attempts use their own ID.
            $table->unsignedBigInteger('archive_slot')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->unique(['assessment_id', 'user_id', 'archive_slot'], 'attempts_current_unique');
        });
        Schema::table('attempts', function (Blueprint $table) {
            $table->dropUnique(['assessment_id', 'user_id']);
        });
        Schema::create('retake_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->foreignId('assessment_id')->constrained()->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('status')->default('pending')->index();
            $table->text('reason');
            $table->string('evidence_path')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('review_note')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('retake_request_students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('retake_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('attempt_id')->nullable()->constrained()->nullOnDelete();
            $table->string('student_name');
            $table->string('student_identifier')->nullable();
            $table->unique(['retake_request_id', 'user_id']);
        });
    }

    public function down(): void
    {
        if (DB::table('attempts')->where('archive_slot', '!=', 0)->exists()) {
            throw new RuntimeException('Arsip pengerjaan harus direkonsiliasi sebelum membatalkan migrasi try out ulang.');
        }
        Schema::dropIfExists('retake_request_students');
        Schema::dropIfExists('retake_requests');
        Schema::table('attempts', function (Blueprint $table) {
            $table->unique(['assessment_id', 'user_id']);
        });
        Schema::table('attempts', function (Blueprint $table) {
            $table->dropUnique('attempts_current_unique');
            $table->dropColumn(['archive_slot', 'archived_at']);
        });
    }
};
