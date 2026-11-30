<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paket_menu_pilihan', function (Blueprint $table) {
            $table->json('tiebreaker_rules')->nullable()->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('paket_menu_pilihan', function (Blueprint $table) {
            $table->dropColumn('tiebreaker_rules');
        });
    }
};
