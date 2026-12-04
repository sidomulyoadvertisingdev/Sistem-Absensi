<?php

namespace Tests\Feature;

use App\Models\PelanggaranLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ReadsReportWorkbooks;
use Tests\TestCase;

class LaporanKeuanganTest extends TestCase
{
    use ReadsReportWorkbooks, RefreshDatabase;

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
            ->assertSee(route('admin.laporan.keuangan.export', ['format' => 'xlsx'] + $filters))
            ->assertSee(route('admin.laporan.keuangan.export', ['format' => 'pdf'] + $filters));
        $this->get(route('admin.laporan.absensi.karyawan', $filters + ['karyawan' => $employee->id]))
            ->assertOk()
            ->assertSeeText('Log Lembur')
            ->assertSeeText('Log Kesalahan Produksi')
            ->assertSeeText('Rp 25.000')
            ->assertSeeText('Label produk tertukar')
            ->assertDontSeeText('Pelanggaran umum');

        $route = 'admin.laporan.keuangan.export';
        $response = $this->get(route($route, ['format' => 'xlsx'] + $filters))
            ->assertOk()
            ->assertDownload('laporan-keuangan-2026-11.xlsx');
        $sheets = $this->workbookSheets($response->streamedContent());
        $this->assertSame(['Absensi', 'Keterlambatan', 'Lembur', 'Kesalahan Produksi'], array_keys($sheets));
        $this->assertSame(['2026-11-30'], array_column(array_slice($sheets['Absensi'], 4), 0));
        $this->assertSame('12:00:00', $sheets['Absensi'][4][5]);
        $this->assertSame(12, $sheets['Keterlambatan'][4][6]);
        $this->assertSame(['Tidak', 'Ya'], array_column(array_slice($sheets['Lembur'], 4), 8));
        $this->assertEmpty($sheets['Lembur'][4][6]);
        $this->assertEquals(180, $sheets['Lembur'][5][6]);
        $this->assertSame([0, 25000], array_column(array_slice($sheets['Kesalahan Produksi'], 4), 7));
        $this->assertSame($input['kronologi'], $sheets['Kesalahan Produksi'][5][5]);
        $this->assertStringContainsString('Rp 25.000', $sheets['Kesalahan Produksi'][2][0]);
        $exported = json_encode($sheets);
        $this->assertStringNotContainsString('bukti-', $exported);
        $this->assertStringNotContainsString('Pelanggaran umum', $exported);
        $this->assertStringNotContainsString('2026-12-01', $exported);

        $allFilters = $period + ['penempatan' => '', 'karyawan' => ''];
        $all = $this->get(route($route, ['format' => 'xlsx'] + $allFilters))
            ->assertOk()
            ->assertDownload('laporan-keuangan-2026-11.xlsx')
            ->streamedContent();
        $this->assertSame(['Dewi', 'Bima'], array_column(array_slice($this->workbookSheets($all)['Absensi'], 4), 2));

        $selected = $this->get(route($route, ['format' => 'xlsx', 'karyawan' => $other->id] + $filters))->streamedContent();
        $this->assertSame(['Bima'], array_column(array_slice($this->workbookSheets($selected)['Absensi'], 4), 2));

        $pdf = $this->get(route($route, ['format' => 'pdf'] + $filters))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('laporan-keuangan-2026-11.pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->streamedContent());
        $this->get('/admin/laporan/keuangan/csv')->assertNotFound();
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
        foreach (['xlsx', 'pdf'] as $format) {
            $this->get(route('admin.laporan.keuangan.export', ['format' => $format]))->assertForbidden();
        }
    }
}
