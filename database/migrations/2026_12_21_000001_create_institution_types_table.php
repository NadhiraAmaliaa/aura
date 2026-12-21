<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Jenis Institusi becomes master data. A type names its participants'
     * identifier (NIM, NISN, Nomor Pekerja, ...) and says whether they have a
     * study program (Program Studi/Jurusan) and what it is called.
     *
     * universities.institution_type is unchanged: it keeps holding the type's
     * code. Only the two built-in (system) types are inserted, with the names
     * and rules AURA has had so far; administrators add any other type.
     *
     * There is no foreign key from universities.institution_type: like the
     * column itself, the reference is enforced by the application (validation,
     * and a type that is in use can't be deleted), so this migration only adds
     * a table.
     */
    public function up(): void
    {
        Schema::create('institution_types', function (Blueprint $table) {
            $table->id();
            // Stored in universities.institution_type, which is nvarchar(20).
            $table->string('code', 20)->unique();
            $table->string('name', 100)->unique();
            $table->string('identifier_label', 30);
            $table->boolean('uses_study_program')->default(true);
            $table->string('study_program_label', 40)->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });

        $now = now();

        DB::table('institution_types')->insert([
            [
                'code' => 'perguruan_tinggi',
                'name' => 'Perguruan Tinggi',
                'identifier_label' => 'NIM',
                'uses_study_program' => true,
                'study_program_label' => 'Program Studi',
                'is_active' => true,
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'sekolah',
                'name' => 'Sekolah',
                'identifier_label' => 'NISN',
                'uses_study_program' => true,
                'study_program_label' => 'Jurusan',
                'is_active' => true,
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    /**
     * Reverse the migrations.
     *
     * Only the new table goes; universities keep their institution_type codes.
     */
    public function down(): void
    {
        Schema::dropIfExists('institution_types');
    }
};
