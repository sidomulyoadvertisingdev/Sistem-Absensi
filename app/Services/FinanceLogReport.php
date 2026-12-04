<?php

namespace App\Services;

use App\Models\Lembur;
use App\Models\User;
use Carbon\Carbon;

class FinanceLogReport
{
    public function relations(Carbon $periode): array
    {
        $start = $periode->copy()->startOfMonth();
        $end = $start->copy()->addMonth();
        $monthly = fn ($query) => $query->where('tanggal', '>=', $start->toDateString())
            ->where('tanggal', '<', $end->toDateString())
            ->orderBy('tanggal')
            ->orderBy('id');

        return [
            'absensis' => fn ($query) => $monthly($query)->select([
                'id', 'user_id', 'tanggal', 'jadwal_snapshot', 'jam_masuk', 'jam_pulang',
                'istirahat_mulai', 'istirahat_selesai', 'status', 'menit_terlambat',
                'menit_pulang_awal', 'locked',
            ]),
            'lemburs' => fn ($query) => $monthly($query)->select([
                'id', 'user_id', 'tanggal', 'jam_mulai', 'jam_selesai', 'status', 'approved_at', 'keterangan',
            ]),
            'kesalahanProduksi' => fn ($query) => $monthly($query)->select([
                'id', 'user_id', 'tanggal', 'lokasi', 'kronologi', 'potongan_produksi', 'penanggung_jawab',
            ]),
        ];
    }

    public function tables(iterable $employees): array
    {
        $identity = ['Tanggal' => 15, 'ID' => 7, 'Nama Karyawan' => 26, 'Penempatan' => 22];
        $tables = [
            'Absensi' => [
                'columns' => $identity + [
                    'Jam Masuk' => 14, 'Mulai Istirahat' => 17, 'Selesai Istirahat' => 18,
                    'Jam Pulang' => 14, 'Status Absensi' => 17,
                ],
                'rows' => [],
            ],
            'Keterlambatan' => [
                'columns' => $identity + ['Jadwal Masuk' => 17, 'Jam Masuk' => 15, 'Menit Terlambat' => 20],
                'rows' => [],
            ],
            'Lembur' => [
                'columns' => $identity + [
                    'Jam Mulai' => 14, 'Jam Selesai' => 14, 'Durasi (menit)' => 17,
                    'Status Lembur' => 16, 'Dihitung ke Gaji' => 18, 'Keterangan' => 34,
                ],
                'rows' => [],
            ],
            'Kesalahan Produksi' => [
                'columns' => $identity + [
                    'Lokasi Kejadian' => 23, 'Rincian Kesalahan' => 52, 'Dicatat Oleh' => 21, 'Potongan (Rp)' => 18,
                ],
                'currency' => 'Potongan (Rp)',
                'rows' => [],
            ],
        ];
        $totalPotongan = 0;

        foreach ($employees as $employee) {
            $person = [$employee->id, $employee->name, $employee->penempatan];
            foreach ($employee->absensis as $record) {
                $date = $record->tanggal->toDateString();
                $tables['Absensi']['rows'][] = [
                    $date, ...$person, $record->jam_masuk, $record->istirahat_mulai,
                    $record->istirahat_selesai, $record->jam_pulang, ucfirst($record->status),
                ];
                if ($record->status === 'terlambat') {
                    $tables['Keterlambatan']['rows'][] = [
                        $date, ...$person, $record->jadwal_snapshot['jam_masuk'] ?? null,
                        $record->jam_masuk, $record->menit_terlambat === null ? null : (int) $record->menit_terlambat,
                    ];
                }
            }

            foreach ($employee->lemburs as $record) {
                $tables['Lembur']['rows'][] = [
                    $record->tanggal, ...$person, $record->jam_mulai, $record->jam_selesai,
                    $record->jam_selesai ? Lembur::durationMinutes($record->jam_mulai, $record->jam_selesai) : null,
                    match ($record->status) {
                        'requested', 'pending' => 'Diajukan',
                        'finished' => 'Selesai',
                        'approved' => 'Disetujui',
                        'rejected' => 'Ditolak',
                        default => ucfirst($record->status),
                    },
                    $record->isApprovedForPayroll() ? 'Ya' : 'Tidak',
                    $record->keterangan,
                ];
            }

            foreach ($employee->kesalahanProduksi as $record) {
                $tables['Kesalahan Produksi']['rows'][] = [
                    $record->tanggal, ...$person, $record->lokasi, $record->kronologi,
                    $record->penanggung_jawab, $record->potongan_produksi,
                ];
                $totalPotongan += $record->potongan_produksi;
            }
        }

        $tables['Kesalahan Produksi']['note'] = 'Total potongan tercatat Rp '.number_format($totalPotongan, 0, ',', '.');

        return $tables;
    }
}
