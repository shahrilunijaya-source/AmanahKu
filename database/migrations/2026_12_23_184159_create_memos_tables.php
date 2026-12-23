<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HR memos. A stamp is proof that someone read one exact wording, so `memo_reads` holds one
 * row per person per version and is never overwritten by an edit. Memos and their files are
 * soft deleted for the same reason: hidden from staff, still there to back the stamps.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('title', 160);
            $table->text('body')->nullable();
            $table->boolean('needs_stamp')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['tenant_id', 'deleted_at', 'created_at']);
        });

        Schema::create('memo_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('memo_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->string('name');
            $table->string('mime', 120)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('memo_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('memo_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->timestamp('stamped_at')->nullable();
            // created_at is when they first opened this version.
            $table->timestamps();
            $table->unique(['memo_id', 'employee_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memo_reads');
        Schema::dropIfExists('memo_attachments');
        Schema::dropIfExists('memos');
    }
};
