<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Store Izin Datang Terlambat (IDT) notices: an intern's same-day notice,
     * submitted before the work start time, that they will arrive late.
     *
     * A notice is its own record. It never creates, replaces or edits an
     * attendance row; it only locks check-in / check-out until the start time
     * has passed and is shown as a code in the report's Keterangan column.
     *
     * SQL Server notes (2008 R2 locally, 2012 on the office server): plain
     * types only, no enum (CHECK constraint); `user_id` is the only cascading
     * path into this table, so there is no "multiple cascade paths" error; the
     * unique index covers two NOT NULL columns, so no filtered index is needed.
     */
    public function up(): void
    {
        Schema::create('late_arrival_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Business date (Asia/Jakarta), always set by the server.
            $table->date('notice_date');
            $table->string('reason', 500);
            // Optional attachment on the private `local` disk.
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
            // created_at doubles as the submission time.
            $table->timestamps();

            $table->unique(['user_id', 'notice_date']);
        });
    }

    /**
     * Reverse the migrations. Drops the IDT notices only; attendance data is
     * never touched.
     */
    public function down(): void
    {
        Schema::dropIfExists('late_arrival_notices');
    }
};
