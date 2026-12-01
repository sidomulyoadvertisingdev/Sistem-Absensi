<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Str;

class Lembur extends Model
{
    use HasFactory;

    protected $table = 'lemburs'; // pastikan sesuai tabel

    protected $fillable = [
        'user_id',
        'tanggal',
        'jam_mulai',
        'jam_selesai',
        'foto_mulai',
        'foto_selesai',
        'keterangan',
        'status',
        'approved_at',
        'approved_by',
    ];

    protected $casts = [
        'approved_at' => 'datetime',
    ];

    protected $appends = ['foto_mulai_url', 'foto_selesai_url', 'durasi_jam'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Admin yang menyetujui lembur ini untuk dihitung ke gaji.
     */
    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function getDurasiJamAttribute(): float
    {
        return self::durationMinutes($this->jam_mulai, $this->jam_selesai) / 60;
    }

    public static function durationMinutes(?string $jamMulai, ?string $jamSelesai): float
    {
        if (!$jamMulai || !$jamSelesai) {
            return 0.0;
        }

        $tanggal = CarbonImmutable::today('UTC');
        $mulai = $tanggal->setTimeFromTimeString($jamMulai);
        $selesai = $tanggal->setTimeFromTimeString($jamSelesai);

        // Kolom TIME menyimpan jam saja. Jam selesai yang lebih kecil jatuh pada hari berikutnya.
        if ($selesai->lessThan($mulai)) {
            $selesai = $selesai->addDay();
        }

        return $mulai->diffInMinutes($selesai);
    }

    /**
     * Scope: lembur yang SUDAH DISETUJUI UNTUK DIHITUNG KE GAJI.
     *
     * Dua jalur yang dianggap approved untuk payroll:
     *  1) status = 'approved' — jalur input manual admin (all-in-one, admin
     *     sekaligus jadi approver saat submit form, backward-compatible
     *     dengan data lama sebelum kolom approved_at/approved_by ada).
     *  2) status = 'finished' DAN approved_at terisi — jalur mobile app:
     *     user ajukan & selesaikan lembur sendiri, admin approve terpisah
     *     kapan saja (sebelum/sesudah finished) supaya nominal masuk gaji.
     */
    public function scopeApprovedForPayroll(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where('status', 'approved')
                ->orWhere(function (Builder $q2) {
                    $q2->where('status', 'finished')
                        ->whereNotNull('approved_at');
                });
        });
    }

    public function isApprovedForPayroll(): bool
    {
        return $this->status === 'approved'
            || ($this->status === 'finished' && $this->approved_at !== null);
    }

    /**
     * Scope: lembur yang MASIH MENUNGGU APPROVAL admin -- nominalnya belum
     * masuk gaji (masih pending). Tidak termasuk lembur yang sudah masuk
     * scopeApprovedForPayroll() maupun yang sudah ditolak (rejected).
     */
    public function scopePendingPayroll(Builder $query): Builder
    {
        return $query->whereNull('approved_at')
            ->where('status', '!=', 'rejected')
            ->where('status', '!=', 'approved');
    }

    /**
     * URL publik foto bukti awal lembur.
     * Kolom `foto_mulai` menyimpan path relatif (mis. "lembur/xxxx.jpg") hasil
     * store('lembur', 'public'). Butuh `php artisan storage:link` sekali.
     */
    public function getFotoMulaiUrlAttribute(): ?string
    {
        return $this->resolveFotoUrl($this->foto_mulai);
    }

    /**
     * URL publik foto bukti selesai lembur.
     */
    public function getFotoSelesaiUrlAttribute(): ?string
    {
        return $this->resolveFotoUrl($this->foto_selesai);
    }

    private function resolveFotoUrl(?string $foto): ?string
    {
        if (!$foto) {
            return null;
        }

        if (Str::startsWith($foto, ['http://', 'https://'])) {
            return $foto;
        }

        if (Str::startsWith($foto, 'storage/')) {
            return asset($foto);
        }

        return asset('storage/' . ltrim($foto, '/'));
    }
}
