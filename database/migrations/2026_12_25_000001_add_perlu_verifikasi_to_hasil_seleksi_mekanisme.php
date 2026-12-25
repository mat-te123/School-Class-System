<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE hasil_seleksi DROP CONSTRAINT IF EXISTS hasil_seleksi_mekanisme_check');
            DB::statement("ALTER TABLE hasil_seleksi ADD CONSTRAINT hasil_seleksi_mekanisme_check CHECK (mekanisme IN ('Pilihan 1', 'Pilihan 2', 'Pilihan 3', 'Pelimpahan Kompetensi', 'Kuota Penuh', 'Perlu Verifikasi'))");
        } else {
            Schema::table('hasil_seleksi', function (Blueprint $table) {
                $table->enum('mekanisme', [
                    'Pilihan 1',
                    'Pilihan 2',
                    'Pilihan 3',
                    'Pelimpahan Kompetensi',
                    'Kuota Penuh',
                    'Perlu Verifikasi',
                ])->change();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE hasil_seleksi DROP CONSTRAINT IF EXISTS hasil_seleksi_mekanisme_check');
            DB::statement("ALTER TABLE hasil_seleksi ADD CONSTRAINT hasil_seleksi_mekanisme_check CHECK (mekanisme IN ('Pilihan 1', 'Pilihan 2', 'Pilihan 3', 'Pelimpahan Kompetensi', 'Kuota Penuh'))");
        } else {
            Schema::table('hasil_seleksi', function (Blueprint $table) {
                $table->enum('mekanisme', [
                    'Pilihan 1',
                    'Pilihan 2',
                    'Pilihan 3',
                    'Pelimpahan Kompetensi',
                    'Kuota Penuh',
                ])->change();
            });
        }
    }
};
