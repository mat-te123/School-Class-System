<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

    class HasilSeleksi extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hasil_seleksi';

    public $timestamps = false; // tabel memakai kolom tanggal_diproses

    protected $fillable = [
        'id',
        'siswa_id',
        'periode_pendaftaran_id',
        'paket_menu_pilihan_id',
        'pilihan_ke_diterima',
        'rank_pada_pilihan',
        'skor_penempatan',
        'rata_6_mapel',
        'mekanisme',
        'is_tie_case',
        'tiebreaker_reason',
        'tanggal_diproses',
        'is_manual_override',
        'catatan_perubahan',
        'diubah_oleh',
        'tanggal_perubahan',
        'riwayat_proses',
    ];

    protected $casts = [
        'pilihan_ke_diterima' => 'integer',
        'rank_pada_pilihan' => 'integer',
        'skor_penempatan' => 'float',
        'rata_6_mapel' => 'float',
        'is_tie_case' => 'boolean',
        'tanggal_diproses' => 'datetime',
        'is_manual_override' => 'boolean',
        'tanggal_perubahan' => 'datetime',
        'riwayat_proses' => 'array',
    ];

    public function siswa(): BelongsTo
    {
        return $this->belongsTo(Siswa::class);
    }

    public function paketMenuPilihan(): BelongsTo
    {
        return $this->belongsTo(PaketMenuPilihan::class);
    }

    public function pengubah(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diubah_oleh');
    }
}
