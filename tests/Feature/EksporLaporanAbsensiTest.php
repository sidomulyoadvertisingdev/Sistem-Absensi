<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ReadsReportWorkbooks;
use Tests\TestCase;

class EksporLaporanAbsensiTest extends TestCase
{
    use ReadsReportWorkbooks, RefreshDatabase;

    public function test_attendance_menu_exports_employee_records_only_from_the_selected_month(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 1));
        $hr = User::factory()->create(['role' => User::ROLE_HRD, 'name' => 'Admin HR']);
        $employee = User::factory()->create(['role' => User::ROLE_KARYAWAN, 'name' => 'Dewi']);
        $other = User::factory()->create(['role' => User::ROLE_KARYAWAN, 'name' => '=Nama']);

        $employee->absensis()->create([
            'tanggal' => '2026-11-01',
            'jam_masuk' => '08:12:00',
            'istirahat_mulai' => '12:00:00',
            'istirahat_selesai' => '13:00:00',
            'jam_pulang' => '17:00:00',
            'status' => 'terlambat',
            'foto' => 'absensi/bukti.jpg',
        ]);
        foreach (range(2, 21) as $day) {
            $other->absensis()->create([
                'tanggal' => sprintf('2026-11-%02d', $day),
                'jam_masuk' => '08:00:00',
                'status' => 'hadir',
            ]);
        }
        $other->absensis()->create(['tanggal' => '2026-11-22', 'status' => 'izin']);
        $employee->absensis()->create(['tanggal' => '2026-10-31', 'status' => 'hadir']);
        $employee->absensis()->create(['tanggal' => '2026-11-30', 'status' => 'hadir']);
        $employee->absensis()->create(['tanggal' => '2026-12-01', 'status' => 'hadir']);
        $hr->absensis()->create(['tanggal' => '2026-11-01', 'status' => 'hadir']);

        $this->withoutVite();
        $this->actingAs($hr)
            ->get(route('admin.absensi'))
            ->assertOk()
            ->assertSee('name="periode" type="month"', false)
            ->assertSee('value="2026-12"', false)
            ->assertSee(route('admin.absensi.export', ['format' => 'xlsx']))
            ->assertSee(route('admin.absensi.export', ['format' => 'pdf']));

        $response = $this->get(route('admin.absensi.export', ['format' => 'xlsx', 'periode' => '2026-11']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->assertDownload('laporan-absensi-2026-11.xlsx');

        $rows = $this->workbookSheets($response->streamedContent())['Absensi'];
        $this->assertCount(27, $rows);
        $this->assertSame('November 2026 | Semua karyawan', $rows[1][0]);
        $this->assertSame([
            'Nama Karyawan', 'Tanggal', 'Jam Masuk', 'Mulai Istirahat',
            'Selesai Istirahat', 'Jam Pulang', 'Status Keterlambatan',
        ], $rows[3]);
        $this->assertSame(['Dewi', '2026-11-30'], array_slice($rows[4], 0, 2));
        $this->assertSame(['=Nama', '2026-11-22'], array_slice($rows[5], 0, 2));
        $this->assertEmpty($rows[5][6] ?? null);
        $this->assertSame('Tidak Terlambat', $rows[6][6]);
        $this->assertSame(
            ['Dewi', '2026-11-01', '08:12:00', '12:00:00', '13:00:00', '17:00:00', 'Terlambat'],
            $rows[26],
        );
        $pdf = $this->get(route('admin.absensi.export', ['format' => 'pdf', 'periode' => '2026-11']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('laporan-absensi-2026-11.pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->streamedContent());

        $currentMonth = $this->get(route('admin.absensi.export', ['format' => 'xlsx']))
            ->assertOk()
            ->assertDownload('laporan-absensi-2026-12.xlsx');
        $this->assertSame(
            ['2026-12-01'],
            array_column(array_slice($this->workbookSheets($currentMonth->streamedContent())['Absensi'], 4), 1),
        );
        $this->from(route('admin.absensi'))
            ->get(route('admin.absensi.export', ['format' => 'xlsx', 'periode' => '2026-13']))
            ->assertRedirect(route('admin.absensi'))
            ->assertSessionHasErrors('periode');
        $this->get('/admin/absensi/export/csv')->assertNotFound();
    }

    public function test_export_defaults_to_the_latest_month_with_attendance_and_honors_an_empty_selection(): void
    {
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 4));
        $hr = User::factory()->create(['role' => User::ROLE_HRD]);
        $employee = User::factory()->create(['role' => User::ROLE_KARYAWAN, 'name' => 'Dewi']);
        $employee->absensis()->create(['tanggal' => '2026-11-30', 'jam_masuk' => '08:00:00', 'status' => 'hadir']);

        $this->actingAs($hr)->get(route('admin.absensi'))->assertOk()->assertSee('value="2026-11"', false);
        $download = $this->get(route('admin.absensi.export', ['format' => 'xlsx']))
            ->assertDownload('laporan-absensi-2026-11.xlsx');
        $rows = $this->workbookSheets($download->streamedContent())['Absensi'];
        $this->assertSame(['Dewi', '2026-11-30'], array_slice($rows[4], 0, 2));

        $this->get(route('admin.absensi', ['periode' => '2026-12']))->assertOk()
            ->assertSeeText('Tidak ada catatan absensi karyawan di bulan yang sedang ditampilkan.');
    }

    public function test_employee_cannot_download_the_report(): void
    {
        $employee = User::factory()->create(['role' => User::ROLE_KARYAWAN]);

        $this->actingAs($employee);
        foreach (['xlsx', 'pdf'] as $format) {
            $this->get(route('admin.absensi.export', ['format' => $format]))->assertForbidden();
        }
    }
}
