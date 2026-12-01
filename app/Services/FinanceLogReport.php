<?php

namespace App\Services;

use App\Models\Lembur;
use App\Models\User;
use Carbon\Carbon;

class FinanceLogReport
{
    public function relations(Carbon $periode): array
    {
        $dates = [$periode->toDateString(), $periode->copy()->endOfMonth()->toDateTimeString()];
        $monthly = fn ($query) => $query->whereBetween('tanggal', $dates)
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

    public function writeCsv($handle, iterable $employees): void
    {
        $columns = [
            'jenis' => 'Jenis Log',
            'id' => 'ID Karyawan',
            'nama' => 'Nama Karyawan',
            'penempatan' => 'Penempatan',
            'tanggal' => 'Tanggal',
            'jadwal' => 'Jadwal Masuk',
            'masuk' => 'Jam Masuk',
            'mulai_istirahat' => 'Mulai Istirahat',
            'selesai_istirahat' => 'Selesai Istirahat',
            'pulang' => 'Jam Pulang',
            'status' => 'Status',
            'menit_telat' => 'Menit Terlambat',
            'mulai_lembur' => 'Mulai Lembur',
            'selesai_lembur' => 'Selesai Lembur',
            'durasi_lembur' => 'Menit Lembur',
            'approved' => 'Lembur Dihitung ke Gaji',
            'lokasi' => 'Lokasi Kejadian',
            'keterangan' => 'Keterangan',
            'dicatat_oleh' => 'Dicatat Oleh',
            'potongan' => 'Potongan Produksi (Rp)',
        ];
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, array_values($columns), escape: '');
        $emptyRow = array_fill_keys(array_keys($columns), null);

        foreach ($employees as $employee) {
            $identity = [
                'id' => $employee->id,
                'nama' => $employee->name,
                'penempatan' => $employee->penempatan,
            ];
            foreach ($this->employeeRows($employee) as $entry) {
                $row = array_replace($emptyRow, $identity, $entry);
                $cells = array_map(static function ($value) {
                    // Cegah teks yang diinput terbaca sebagai formula spreadsheet.
                    return is_string($value) && preg_match('/^\s*[=+@-]|^[\t\r\n]/', $value)
                        ? "'" . $value
                        : $value;
                }, array_values($row));

                fputcsv($handle, $cells, escape: '');
            }
        }
    }

    private function employeeRows(User $employee): iterable
    {
        foreach ($employee->absensis as $record) {
            $entry = [
                'jenis' => 'Absensi',
                'tanggal' => $record->tanggal->toDateString(),
                'jadwal' => $record->jadwal_snapshot['jam_masuk'] ?? null,
                'masuk' => $record->jam_masuk,
                'mulai_istirahat' => $record->istirahat_mulai,
                'selesai_istirahat' => $record->istirahat_selesai,
                'pulang' => $record->jam_pulang,
                'status' => ucfirst($record->status),
                'menit_telat' => $record->menit_terlambat,
            ];
            yield $entry;

            if ($record->status === 'terlambat') {
                $entry['jenis'] = 'Keterlambatan';
                yield $entry;
            }
        }

        foreach ($employee->lemburs as $record) {
            yield [
                'jenis' => 'Lembur',
                'tanggal' => $record->tanggal,
                'status' => $record->status,
                'mulai_lembur' => $record->jam_mulai,
                'selesai_lembur' => $record->jam_selesai,
                'durasi_lembur' => $record->jam_selesai ? Lembur::durationMinutes($record->jam_mulai, $record->jam_selesai) : null,
                'approved' => $record->isApprovedForPayroll() ? 'Ya' : 'Tidak',
                'keterangan' => $record->keterangan,
            ];
        }

        foreach ($employee->kesalahanProduksi as $record) {
            yield [
                'jenis' => 'Kesalahan Produksi',
                'tanggal' => $record->tanggal,
                'lokasi' => $record->lokasi,
                'keterangan' => $record->kronologi,
                'dicatat_oleh' => $record->penanggung_jawab,
                'potongan' => $record->potongan_produksi,
            ];
        }
    }
}
