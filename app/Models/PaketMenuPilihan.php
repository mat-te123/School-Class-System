<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PaketMenuPilihan extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    /**
     * Nama tabel database yang digunakan oleh model ini.
     *
     * @var string
     */
    protected $table = 'paket_menu_pilihan';

    /**
     * Indikasi apakah model memiliki timestamp (created_at, updated_at).
     *
     * @var bool
     */
    public $timestamps = true;

    /**
     * Atribut yang dapat diisi secara massal (mass assignable).
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'periode_id',
        'nama_menu',
        'rumpun',
        'kuota_kapasitas',
        'kuota_terisi',
        'is_active',
        'tiebreaker_rules',
    ];

    /**
     * Casting atribut model.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kuota_kapasitas' => 'integer',
            'kuota_terisi' => 'integer',
            'is_active' => 'boolean',
            'tiebreaker_rules' => 'array',
        ];
    }

    /**
     * Accessor untuk menghitung sisa kuota yang masih tersedia.
     */
    public function getKuotaTersisaAttribute(): int
    {
        return max(0, $this->kuota_kapasitas - $this->kuota_terisi);
    }

    /**
     * Relasi ke kriteria bobot menu.
     */
    public function kriteriaBobots(): HasMany
    {
        return $this->hasMany(KriteriaBobotMenu::class, 'paket_menu_pilihan_id');
    }

    /**
     * Mendapatkan nama kelas berdasarkan periode.
     */
    public static function getKelasNameByPeriod(string $periodeId)
    {
        if (! $periodeId) {
            return collect();
        };

        return self::where('periode_id', $periodeId)->select('id', 'nama_menu')->get();
    }

    /**
     * Relasi ke periode pendaftaran.
     */
    public function periode(): BelongsTo
    {
        return $this->belongsTo(PeriodePendaftaran::class, 'periode_id');
    }

    /**
     * Mengembalikan konfigurasi tiebreaker untuk kelas ini (atau fallback ke periode).
     */
    public function resolvedTiebreakerConfig(?PeriodePendaftaran $periode = null): array
    {
        $raw = $this->tiebreaker_rules;

        if (is_array($raw) && isset($raw['items']) && is_array($raw['items']) && count($raw['items']) > 0) {
            return [
                'mode' => ($raw['mode'] ?? 'priority') === 'weighted' ? 'weighted' : 'priority',
                'items' => array_values($raw['items']),
                'source' => 'paket',
            ];
        }

        if (is_array($raw) && count($raw) > 0 && ! isset($raw['mode'])) {
            return [
                'mode' => 'priority',
                'items' => array_values($raw),
                'source' => 'paket',
            ];
        }

        $periodeConfig = ($periode ?? $this->periode)?->resolvedTiebreakerConfig() ?? [
            'mode' => 'weighted',
            'items' => [],
        ];

        return [
            ...$periodeConfig,
            'source' => 'periode',
        ];
    }
}
