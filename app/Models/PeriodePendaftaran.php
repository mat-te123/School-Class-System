<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PeriodePendaftaran extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $table = 'periode_pendaftaran';

    public $timestamps = false;

    protected $fillable = [
        'nama_periode',
        'tahun_ajaran',
        'gelombang',
        'max_pilihan_siswa',
        'tanggal_buka',
        'tanggal_tutup',
        'tanggal_pengumuman',
        'tanggal_mulai_pertukaran',
        'tanggal_selesai_pertukaran',
        'status_pengumuman',
        'is_active',
        'is_hasil_final',
        'tiebreaker_rules',
    ];

    protected function casts(): array
    {
        return [
            'max_pilihan_siswa' => 'integer',
            'tanggal_buka' => 'datetime',
            'tanggal_tutup' => 'datetime',
            'tanggal_pengumuman' => 'datetime',
            'tanggal_mulai_pertukaran' => 'datetime',
            'tanggal_selesai_pertukaran' => 'datetime',
            'is_active' => 'boolean',
            'is_hasil_final' => 'boolean',
            'tiebreaker_rules' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (PeriodePendaftaran $periode) {
            if ($periode->is_active) {
                $periode->is_active = false;
                $periode->save();
            }
        });
    }

    /**
     * Mengecek apakah pengumuman hasil seleksi pada periode ini sudah terbuka untuk siswa.
     */
    public function isPengumumanDibuka(): bool
    {
        if ($this->status_pengumuman === 'AKTIF') {
            return true;
        }

        if ($this->tanggal_pengumuman && now()->gte($this->tanggal_pengumuman)) {
            return true;
        }

        return false;
    }

    /**
     * Scope untuk memfilter periode yang pengumumannya sudah dibuka (manual AKTIF atau jadwal waktu tercapai).
     */
    public function scopePengumumanDibuka(Builder $query): Builder
    {
        return $query->where(function ($q) {
            $q->where('status_pengumuman', 'AKTIF')
                ->orWhere(function ($sub) {
                    $sub->whereNotNull('tanggal_pengumuman')
                        ->where('tanggal_pengumuman', '<=', now());
                });
        });
    }

    /**
     * Relasi ke paket menu pilihan yang ditawarkan pada periode ini.
     */
    public function paketMenuPilihans(): HasMany
    {
        return $this->hasMany(PaketMenuPilihan::class, 'periode_id');
    }
}
