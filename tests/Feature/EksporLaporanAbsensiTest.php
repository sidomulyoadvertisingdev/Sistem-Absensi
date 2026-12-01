<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EksporLaporanAbsensiTest extends TestCase
{
    use RefreshDatabase;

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
            ->assertSee(route('admin.absensi.export.csv'))
            ->assertSeeText('Ekspor Laporan CSV');

        $response = $this->get(route('admin.absensi.export.csv'))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertDownload('laporan-absensi-' . now()->format('Y-m-d') . '.csv');

        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringNotContainsString('bukti.jpg', $csv);
        $this->assertStringNotContainsString('Admin HR', $csv);

        $lines = explode("\n", trim(substr($csv, 3)));
        $this->assertCount(23, $lines);
        $this->assertSame([
            'Nama Karyawan', 'Tanggal', 'Jam Masuk', 'Mulai Istirahat',
            'Selesai Istirahat', 'Jam Pulang', 'Status Keterlambatan',
        ], str_getcsv($lines[0], escape: ''));
        $this->assertSame(
            ["'=Nama", '2026-11-22', '', '', '', '', ''],
            str_getcsv($lines[1], escape: ''),
        );
        $this->assertSame(
            ["'=Nama", '2026-11-21', '08:00:00', '', '', '', 'Tidak Terlambat'],
            str_getcsv($lines[2], escape: ''),
        );
        $this->assertSame(
            ['Dewi', '2026-11-01', '08:12:00', '12:00:00', '13:00:00', '17:00:00', 'Terlambat'],
            str_getcsv($lines[22], escape: ''),
        );
    }

    public function test_employee_cannot_download_the_report(): void
    {
        $employee = User::factory()->create(['role' => User::ROLE_KARYAWAN]);

        $this->actingAs($employee)
            ->get(route('admin.absensi.export.csv'))
            ->assertForbidden();
    }
}
