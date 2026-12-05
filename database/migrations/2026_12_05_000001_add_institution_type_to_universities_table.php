<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The universities table now holds every education institution: higher
     * education (Perguruan Tinggi, `perguruan_tinggi`) and schools such as SMK
     * and MAK (Sekolah, `sekolah`). The table and its references keep their
     * names. Existing rows become Perguruan Tinggi through the default.
     *
     * Stored as a plain string (not an enum) for SQL Server portability, like
     * `interns.status`; the allowed values are enforced by the application
     * (University::TYPES).
     */
    public function up(): void
    {
        Schema::table('universities', function (Blueprint $table) {
            $table->string('institution_type', 20)->default('perguruan_tinggi');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('universities', function (Blueprint $table) {
            $table->dropColumn('institution_type');
        });
    }
};
