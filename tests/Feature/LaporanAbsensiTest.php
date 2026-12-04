<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LaporanAbsensiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_finance_can_review_daily_logs_without_an_active_salary_and_match_the_report_period(): void
    {
        $finance = User::factory()->create(['role' => User::ROLE_KEUANGAN]);
        $employee = User::factory()->create(['role' => User::ROLE_KARYAWAN, 'penempatan' => 'Toko Utara']);
        $other = User::factory()->create(['role' => User::ROLE_KARYAWAN, 'penempatan' => 'Toko Selatan']);
        $attendance = $employee->absensis()->create([
            'tanggal' => '2026-11-03',
            'status' => 'terlambat',
            'jam_masuk' => '08:12:25',
            'menit_terlambat' => 12,
        ]);
        $attendance->jadwal_snapshot = [
            'jam_masuk' => '08:00:00',
            'jam_pulang' => '17:00:00',
            'toleransi_masuk' => 0,
        ];
        $attendance->save();

        $duplicate = $employee->absensis()->create([
            'tanggal' => '2026-11-03',
            'status' => 'hadir',
            'jam_masuk' => '08:00:10',
            'jam_pulang' => '16:50:00',
            'menit_terlambat' => 0,
        ]);
        $duplicate->menit_pulang_awal = 10;
        $duplicate->save();

        $employee->absensis()->create(['tanggal' => '2026-10-31', 'status' => 'hadir']);
        $other->absensis()->create(['tanggal' => '2026-11-03', 'status' => 'hadir']);

        $this->actingAs($finance)
            ->get(route('admin.laporan.absensi.karyawan', [
                'karyawan' => $employee->id, 'bulan' => 11, 'tahun' => 2026, 'penempatan' => 'Toko Selatan',
            ]))
            ->assertOk()
            ->assertViewHas('absensis', fn ($rows) => $rows->modelKeys() === [$attendance->id, $duplicate->id])
            ->assertViewHas('karyawan', fn (User $selected) => $selected->is($employee))
            ->assertDontSee('name="karyawan"', false)
            ->assertViewHas('hariHadir', 2)
            ->assertViewHas('hariTelat', 1)
            ->assertViewHas('menitTelat', 12)
            ->assertSeeText('08:12:25')
            ->assertSeeText('Jam absen belum lengkap')
            ->assertSeeText('Lebih dari satu catatan')
            ->assertSeeText('Belum tersimpan');
    }

    public function test_payroll_report_links_each_employee_log_with_the_current_filters(): void
    {
        $finance = User::factory()->create(['role' => User::ROLE_KEUANGAN]);
        $employee = User::factory()->create(['role' => User::ROLE_KARYAWAN, 'penempatan' => 'Toko Utara']);
        $employee->salary()->create(['aktif' => true, 'gaji_pokok' => 2600000]);
        $filters = ['bulan' => 11, 'tahun' => 2026, 'penempatan' => 'Toko Utara'];

        $link = route('admin.laporan.absensi.karyawan', ['karyawan' => $employee->id] + $filters);
        $this->actingAs($finance)
            ->get(route('admin.laporan', $filters))
            ->assertOk()
            ->assertSee($link);

        $this->get($link)
            ->assertOk()
            ->assertViewHas('karyawan', fn (User $selected) => $selected->is($employee))
            ->assertViewHas('bulan', 11)
            ->assertViewHas('tahun', 2026)
            ->assertDontSee('name="karyawan"', false);

        $this->get(route('admin.laporan.absensi', $filters + ['karyawan' => $employee->id]))
            ->assertRedirect($link);
    }

    public function test_empty_form_filters_include_all_locations_in_a_past_month(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 4));
        $finance = User::factory()->create(['role' => User::ROLE_KEUANGAN]);
        $employees = collect(['Toko Utara', 'Toko Selatan'])->map(function (string $location) {
            $employee = User::factory()->create(['role' => User::ROLE_KARYAWAN, 'penempatan' => $location]);
            $employee->salary()->create(['aktif' => true, 'gaji_pokok' => 2600000]);
            $employee->absensis()->create(['tanggal' => '2026-11-30', 'status' => 'hadir']);

            return $employee;
        });
        $filters = ['bulan' => 11, 'tahun' => 2026, 'penempatan' => ''];

        $this->actingAs($finance)->get(route('admin.laporan', $filters))
            ->assertOk()
            ->assertViewHas('penempatanFilter', null)
            ->assertViewHas('laporan', function (array $rows) use ($employees) {
                return collect($rows)->pluck('user_id')->sort()->values()->all() === $employees->pluck('id')->all()
                    && array_column($rows, 'hari_hadir') === [1, 1];
            });

        $this->get(route('admin.laporan.absensi', $filters + ['karyawan' => '']))
            ->assertOk()
            ->assertViewHas('karyawan', null)
            ->assertViewHas('karyawanList', fn ($list) => $list->count() === 2)
            ->assertSee(route('admin.laporan.keuangan.export', ['format' => 'xlsx', 'bulan' => 11, 'tahun' => 2026]));
    }

    public function test_log_requires_report_permission(): void
    {
        $hr = User::factory()->create(['role' => User::ROLE_HRD]);
        $employee = User::factory()->create(['role' => User::ROLE_KARYAWAN]);

        $this->actingAs($hr)
            ->get(route('admin.laporan.absensi.karyawan', ['karyawan' => $employee->id]))
            ->assertForbidden();
    }
}
