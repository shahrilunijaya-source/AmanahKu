<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff folder (Peti Dokumen): a file type from the new list of six, and who may see the file.
 *
 * Add-only. No existing row is written: doc_type stays null and the old `category` still
 * names the type (EmployeeDocument::typeKey() maps it), and visibility defaults to 'staff',
 * so every existing file stays visible to its owner exactly as today. Code from before
 * this change ignores both columns and its inserts also get 'staff'.
 *
 * Do not undo this with migrate:rollback. down() drops `visibility`, so the HR-only files
 * can no longer be told apart, and old code would then show them to staff. To undo on a
 * live server: back up, count the rows with visibility 'hr', park them if there are any,
 * roll the code back and leave both columns in place. The steps are in the MR.
 * down() is there for dev databases only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->string('doc_type', 20)->nullable()->after('category');
            $table->string('visibility', 10)->default('staff')->after('doc_type');
        });
    }

    public function down(): void
    {
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->dropColumn(['doc_type', 'visibility']);
        });
    }
};
