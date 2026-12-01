<?php

namespace Tests\Feature;

use App\Models\PelanggaranLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LaporanKeuanganTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_can_review_and_export_monthly_employee_logs(): void
    {
        $this->withoutVite();
        $hr = User::factory()->create(['role' => User::ROLE_HRD, 'name' => 'Petugas HRD']);
        $finance = User::factory()->create(['role' => User::ROLE_KEUANGAN]);
        $employee = User::factory()->create([
            'name' => 'Dewi', 'role' => User::ROLE_KARYAWAN, 'penempatan' => 'Toko Utara',
        ]);
        $other = User::factory()->create([
            'name' => 'Bima', 'role' => User::ROLE_KARYAWAN, 'penempatan' => 'Toko Selatan',
        ]);

        $attendance = [
            'tanggal' => '2026-11-30', 'status' => 'terlambat', 'menit_terlambat' => 12,
            'jam_masuk' => '08:12:00', 'istirahat_mulai' => '12:00:00',
            'istirahat_selesai' => '13:00:00', 'jam_pulang' => '17:00:00', 'foto' => 'bukti-absen.jpg',
        ];
        $employee->absensis()->create($attendance);
        $employee->absensis()->create(array_replace($attendance, ['tanggal' => '2026-12-01']));
        $other->absensis()->create(array_replace($attendance, ['status' => 'hadir', 'menit_terlambat' => 0]));

        $employee->lemburs()->create([
            'tanggal' => '2026-11-30', 'status' => 'finished', 'approved_at' => now(),
            'jam_mulai' => '22:00:00', 'jam_selesai' => '01:00:00', 'foto_mulai' => 'bukti-lembur.jpg',
        ]);
        $employee->lemburs()->create([
            'tanggal' => '2026-11-29', 'status' => 'requested', 'jam_mulai' => '17:00:00',
        ]);

        $input = [
            'user_id' => $employee->id, 'tanggal' => '2026-11-30',
            'kronologi' => "Label produk tertukar, dikemas ulang.\nBatch 2", 'potongan_produksi' => 25000,
        ];
        $this->actingAs($hr)->get(route('admin.pelanggaran.produksi.create'))
            ->assertOk()
            ->assertSeeText('Nominal Potongan');
        $this->post(route('admin.pelanggaran.produksi.store'), $input)
            ->assertRedirect(route('admin.pelanggaran.index'));
        $this->post(route('admin.pelanggaran.produksi.store'), array_replace($input, [
            'tanggal' => '2026-11-29', 'potongan_produksi' => 0, 'kronologi' => 'Diperbaiki sebelum dikirim',
        ]))->assertRedirect(route('admin.pelanggaran.index'));

        $this->assertDatabaseHas('pelanggaran_logs', [
            'user_id' => $employee->id, 'lokasi' => 'Toko Utara',
            'penanggung_jawab' => 'Petugas HRD', 'potongan_produksi' => 25000,
        ]);
        PelanggaranLog::create([
            'tanggal' => '2026-11-30', 'user_id' => $employee->id, 'jabatan' => '-',
            'lokasi' => 'Toko Utara', 'kode_pelanggaran' => 'SP1', 'jenis_pelanggaran' => 'SP1',
            'kategori' => 'Disiplin', 'kronologi' => 'Pelanggaran umum', 'penanggung_jawab' => 'Petugas HRD',
        ]);

        $period = ['bulan' => 11, 'tahun' => 2026];
        $filters = $period + ['penempatan' => 'Toko Utara'];
        $this->actingAs($finance)->get(route('admin.laporan', $filters))
            ->assertOk()
            ->assertSee(route('admin.laporan.keuangan.csv', $filters));
        $this->get(route('admin.laporan.absensi.karyawan', $filters + ['karyawan' => $employee->id]))
            ->assertOk()
            ->assertSeeText('Log Lembur')
            ->assertSeeText('Log Kesalahan Produksi')
            ->assertSeeText('Rp 25.000')
            ->assertSeeText('Label produk tertukar')
            ->assertDontSeeText('Pelanggaran umum');

        $response = $this->get(route('admin.laporan.keuangan.csv', $filters))
            ->assertOk()
            ->assertDownload('laporan-keuangan-2026-11.csv');
        $csv = $response->streamedContent();
        $this->assertStringNotContainsString('bukti-', $csv);
        $this->assertStringNotContainsString('Pelanggaran umum', $csv);
        $this->assertStringNotContainsString('2026-12-01', $csv);

        $rows = collect($this->csvRows($csv))->groupBy('Jenis Log');
        $this->assertSame(['Absensi', 'Keterlambatan', 'Lembur', 'Kesalahan Produksi'], $rows->keys()->all());
        $this->assertCount(1, $rows['Absensi']);
        $this->assertSame('12:00:00', $rows['Absensi'][0]['Mulai Istirahat']);
        $this->assertSame('12', $rows['Keterlambatan'][0]['Menit Terlambat']);
        $this->assertSame(['Tidak', 'Ya'], $rows['Lembur']->pluck('Lembur Dihitung ke Gaji')->all());
        $this->assertSame(['', '180'], $rows['Lembur']->pluck('Menit Lembur')->all());
        $this->assertSame(['0', '25000'], $rows['Kesalahan Produksi']->pluck('Potongan Produksi (Rp)')->all());
        $this->assertSame($input['kronologi'], $rows['Kesalahan Produksi'][1]['Keterangan']);

        $all = $this->get(route('admin.laporan.keuangan.csv', $period))->streamedContent();
        $this->assertSame(['Dewi', 'Bima'], collect($this->csvRows($all))->pluck('Nama Karyawan')->unique()->values()->all());

        $selected = $this->get(route('admin.laporan.keuangan.csv', $filters + ['karyawan' => $other->id]))->streamedContent();
        $this->assertSame(['Bima'], array_column($this->csvRows($selected), 'Nama Karyawan'));
    }

    public function test_production_amount_validation_and_report_permissions(): void
    {
        $hr = User::factory()->create(['role' => User::ROLE_HRD]);
        $finance = User::factory()->create(['role' => User::ROLE_KEUANGAN]);
        $employee = User::factory()->create(['role' => User::ROLE_KARYAWAN]);
        $input = [
            'user_id' => $employee->id, 'tanggal' => '2026-11-30',
            'kronologi' => 'Label tertukar', 'potongan_produksi' => -1,
        ];

        $this->actingAs($finance)->post(route('admin.pelanggaran.produksi.store'), $input)->assertForbidden();
        $this->actingAs($hr)->post(route('admin.pelanggaran.produksi.store'), $input)
            ->assertSessionHasErrors('potongan_produksi');
        $this->post(route('admin.pelanggaran.produksi.store'), array_replace($input, [
            'user_id' => $hr->id, 'potongan_produksi' => 10000,
        ]))->assertSessionHasErrors('user_id');
        $this->assertDatabaseCount('pelanggaran_logs', 0);
        $this->get(route('admin.laporan.keuangan.csv'))->assertForbidden();
    }

    private function csvRows(string $content): array
    {
        $handle = fopen('php://temp', 'w+');
        fwrite($handle, substr($content, 3));
        rewind($handle);
        $columns = fgetcsv($handle, escape: '');
        $rows = [];
        while (($row = fgetcsv($handle, escape: '')) !== false) {
            $rows[] = array_combine($columns, $row);
        }
        fclose($handle);

        return $rows;
    }
}
