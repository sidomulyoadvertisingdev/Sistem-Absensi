<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ReadsReportWorkbooks;
use Tests\TestCase;

class EksporLaporanAbsensiTest extends TestCase
{
    use ReadsReportWorkbooks, RefreshDatabase;

    public function test_attendance_menu_exports_all_employee_records_without_photos(): void
    {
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
        $hr->absensis()->create(['tanggal' => '2026-11-01', 'status' => 'hadir']);

        $this->withoutVite();
        $this->actingAs($hr)
            ->get(route('admin.absensi'))
            ->assertOk()
            ->assertSee(route('admin.absensi.export', ['format' => 'xlsx']))
            ->assertSee(route('admin.absensi.export', ['format' => 'pdf']));

        $response = $this->get(route('admin.absensi.export', ['format' => 'xlsx']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->assertDownload('laporan-absensi-' . now()->toDateString() . '.xlsx');

        $rows = $this->workbookSheets($response->streamedContent())['Absensi'];
        $this->assertCount(26, $rows);
        $this->assertSame([
            'Nama Karyawan', 'Tanggal', 'Jam Masuk', 'Mulai Istirahat',
            'Selesai Istirahat', 'Jam Pulang', 'Status Keterlambatan',
        ], $rows[3]);
        $this->assertSame(['=Nama', '2026-11-22'], array_slice($rows[4], 0, 2));
        $this->assertEmpty($rows[4][6] ?? null);
        $this->assertSame('Tidak Terlambat', $rows[5][6]);
        $this->assertSame(
            ['Dewi', '2026-11-01', '08:12:00', '12:00:00', '13:00:00', '17:00:00', 'Terlambat'],
            $rows[25],
        );
        $pdf = $this->get(route('admin.absensi.export', ['format' => 'pdf']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('laporan-absensi-' . now()->toDateString() . '.pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->streamedContent());
        $this->get('/admin/absensi/export/csv')->assertNotFound();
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
