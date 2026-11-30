<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_populates_master_mata_pelajaran_and_kriteria_bobot(): void
    {
        $this->seed(DatabaseSeeder::class);

        $configured = config('seeding.paket_kriteria_bobot', []);
        $expectedSubjectCodes = collect($configured)
            ->flatMap(fn (array $weights) => array_keys($weights))
            ->unique()
            ->values();

        foreach ($expectedSubjectCodes as $code) {
            $this->assertDatabaseHas('master_mata_pelajaran', [
                'kode_mapel' => $code,
                'is_active' => true,
            ]);
        }

        $expectedCriteriaCount = collect($configured)
            ->sum(fn (array $weights) => count($weights));

        $this->assertSame($expectedCriteriaCount, DB::table('kriteria_bobot_menu')->count());
    }
}
