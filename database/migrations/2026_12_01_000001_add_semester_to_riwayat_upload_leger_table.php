<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('riwayat_upload_leger', function (Blueprint $table) {
            $table->dropUnique('unique_kelas_angkatan_upload');
            $table->string('semester', 10)->default('Genap')->after('angkatan');
            $table->unique(['nama_kelas', 'angkatan', 'semester'], 'unique_kelas_angkatan_semester_upload');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('riwayat_upload_leger', function (Blueprint $table) {
            $table->dropUnique('unique_kelas_angkatan_semester_upload');
            $table->dropColumn('semester');
            $table->unique(['nama_kelas', 'angkatan'], 'unique_kelas_angkatan_upload');
        });
    }
};
