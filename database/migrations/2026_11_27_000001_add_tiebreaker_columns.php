<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('periode_pendaftaran', function (Blueprint $table) {
            $table->json('tiebreaker_rules')->nullable()->after('is_hasil_final');
        });

        Schema::table('hasil_seleksi', function (Blueprint $table) {
            $table->boolean('is_tie_case')->default(false)->after('mekanisme');
            $table->string('tiebreaker_reason')->nullable()->after('is_tie_case');
        });
    }

    public function down(): void
    {
        Schema::table('periode_pendaftaran', function (Blueprint $table) {
            $table->dropColumn('tiebreaker_rules');
        });

        Schema::table('hasil_seleksi', function (Blueprint $table) {
            $table->dropColumn(['is_tie_case', 'tiebreaker_reason']);
        });
    }
};
