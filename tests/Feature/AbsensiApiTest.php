<?php

namespace Tests\Feature;

use App\Models\Absensi;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AttendanceRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AbsensiApiTest extends TestCase
{
    use RefreshDatabase;

    private function actingKaryawan(array $attrs = []): User
    {
        $user = User::factory()->create(array_merge([
            'role' => User::ROLE_KARYAWAN,
            'schedule_mode' => 'per_hari',
        ], $attrs));
        $this->actingAs($user, 'sanctum');
        return $user;
    }

    public function test_history_returns_month_records_with_is_late_flag(): void
    {
        $user = $this->actingKaryawan();

        Absensi::create([
            'user_id' => $user->id,
            'tanggal' => '2026-09-03',
            'jam_masuk' => '08:00:00',
            'status' => 'hadir',
            'menit_terlambat' => 0,
        ]);
        Absensi::create([
            'user_id' => $user->id,
            'tanggal' => '2026-09-10',
            'jam_masuk' => '08:30:00',
            'status' => 'terlambat',
            'menit_terlambat' => 30,
        ]);
        // Bulan lain -> tidak boleh ikut.
        Absensi::create([
            'user_id' => $user->id,
            'tanggal' => '2026-08-15',
            'jam_masuk' => '07:55:00',
            'status' => 'hadir',
        ]);

        $res = $this->getJson('/api/absensi/history?bulan=2026-09')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $data = collect($res->json('data'))->keyBy('tanggal');

        $this->assertFalse($data['2026-09-03']['is_late']);
        $this->assertSame(0, $data['2026-09-03']['menit_terlambat']);
        $this->assertTrue($data['2026-09-10']['is_late']);
        $this->assertSame(30, $data['2026-09-10']['menit_terlambat']);
    }

    public function test_history_infers_is_late_from_menit_even_if_status_stale(): void
    {
        $user = $this->actingKaryawan();

        // status "hadir" tapi menit_terlambat > 0 (data lama tak konsisten).
        Absensi::create([
            'user_id' => $user->id,
            'tanggal' => now(config('app.attendance_timezone'))->toDateString(),
            'jam_masuk' => '09:15:00',
            'status' => 'hadir',
            'menit_terlambat' => 15,
        ]);

        $this->getJson('/api/absensi/history')
            ->assertOk()
            ->assertJsonPath('data.0.is_late', true);
    }

    public function test_today_exposes_is_late_and_schedule(): void
    {
        $user = $this->actingKaryawan();

        $hari = now(config('app.attendance_timezone'))->locale('id')->isoFormat('dddd');
        WorkSchedule::create([
            'user_id' => $user->id,
            'hari' => strtolower($hari),
            'jam_masuk' => '08:00:00',
            'jam_pulang' => '17:00:00',
            'aktif' => true,
        ]);

        Absensi::create([
            'user_id' => $user->id,
            'tanggal' => now(config('app.attendance_timezone'))->toDateString(),
            'jam_masuk' => '08:45:00',
            'status' => 'terlambat',
            'menit_terlambat' => 45,
        ]);

        $this->getJson('/api/absensi/today')
            ->assertOk()
            ->assertJsonPath('is_late', true)
            ->assertJsonPath('menit_terlambat', 45)
            ->assertJsonPath('schedule_in', '08:00:00')
            ->assertJsonPath('schedule_out', '17:00:00');
    }

    public function test_recorder_keeps_terlambat_boolean_in_sync_with_status(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_KARYAWAN,
            'schedule_mode' => 'per_hari',
        ]);

        $tanggal = '2026-09-10'; // Kamis
        WorkSchedule::create([
            'user_id' => $user->id,
            'hari' => 'kamis',
            'jam_masuk' => '08:00:00',
            'jam_pulang' => '17:00:00',
            'aktif' => true,
        ]);

        /** @var AttendanceRecorder $recorder */
        $recorder = app(AttendanceRecorder::class);

        $absensi = $recorder->record(
            user: $user,
            tanggal: $tanggal,
            aksi: 'masuk',
            jam: '09:30:00',
            requireFoto: false,
        );

        $this->assertSame('terlambat', $absensi->status);
        $this->assertSame(90, (int) $absensi->menit_terlambat);
        $this->assertTrue((bool) $absensi->fresh()->terlambat);
    }

    public function test_recorder_marks_on_time_when_within_schedule(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_KARYAWAN,
            'schedule_mode' => 'per_hari',
        ]);

        WorkSchedule::create([
            'user_id' => $user->id,
            'hari' => 'kamis',
            'jam_masuk' => '08:00:00',
            'jam_pulang' => '17:00:00',
            'aktif' => true,
        ]);

        $absensi = app(AttendanceRecorder::class)->record(
            user: $user,
            tanggal: '2026-09-10',
            aksi: 'masuk',
            jam: '07:55:00',
            requireFoto: false,
        );

        $this->assertSame('hadir', $absensi->status);
        $this->assertSame(0, (int) $absensi->menit_terlambat);
        $this->assertFalse((bool) $absensi->fresh()->terlambat);
    }

    public function test_check_in_within_the_scheduled_minute_and_early_checkout_are_reported_separately(): void
    {
        $user = $this->actingKaryawan();
        WorkSchedule::create([
            'user_id' => $user->id,
            'hari' => 'kamis',
            'jam_masuk' => '08:00:00',
            'jam_pulang' => '17:00:00',
            'aktif' => true,
        ]);

        $recorder = app(AttendanceRecorder::class);
        $recorder->record($user, '2026-09-10', 'masuk', '08:00:47', requireFoto: false);
        $record = $recorder->record($user, '2026-09-10', 'pulang', '16:45:00', requireFoto: false);

        $this->assertSame('hadir', $record->status);
        $this->assertFalse($record->terlambat);
        $this->getJson('/api/absensi/history?bulan=2026-09')
            ->assertOk()
            ->assertJsonPath('data.0.is_late', false)
            ->assertJsonPath('data.0.menit_terlambat', 0)
            ->assertJsonPath('data.0.menit_pulang_awal', 15);
    }

    public function test_overnight_checkout_uses_the_schedule_captured_at_check_in(): void
    {
        $user = $this->actingKaryawan();
        $schedule = WorkSchedule::create([
            'user_id' => $user->id,
            'hari' => 'kamis',
            'jam_masuk' => '15:00:00',
            'jam_pulang' => '00:00:00',
            'aktif' => true,
        ]);

        $recorder = app(AttendanceRecorder::class);
        $recorder->record($user, '2026-09-10', 'masuk', '15:01:05', requireFoto: false);
        $schedule->update(['jam_masuk' => '16:00:00', 'jam_pulang' => '23:00:00']);

        $midnight = \Carbon\Carbon::parse('2026-09-11 00:00:00', config('app.attendance_timezone'));
        $attendanceDate = $recorder->resolveAbsensiDate($user, $midnight, 'pulang');
        $record = $recorder->record($user, $attendanceDate, 'pulang', '00:00:00', requireFoto: false);

        $this->assertSame('2026-09-10', $attendanceDate);
        $this->assertSame('terlambat', $record->status);
        $this->assertSame(1, (int) $record->menit_terlambat);
        $this->assertSame(0, $record->menit_pulang_awal);
    }

    public function test_manual_attendance_does_not_count_early_checkout_as_late_check_in(): void
    {
        $employee = User::factory()->create([
            'role' => User::ROLE_KARYAWAN,
            'schedule_mode' => 'per_hari',
        ]);
        WorkSchedule::create([
            'user_id' => $employee->id,
            'hari' => 'kamis',
            'jam_masuk' => '08:00:00',
            'jam_pulang' => '17:00:00',
            'aktif' => true,
        ]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        foreach (['masuk' => '08:00', 'pulang' => '16:45'] as $action => $time) {
            $this->post(route('admin.absensi.store'), [
                'user_id' => $employee->id,
                'tanggal' => '2026-09-10',
                'aksi' => $action,
                'jam' => $time,
            ])->assertRedirect(route('admin.absensi'));
        }

        $record = Absensi::where('user_id', $employee->id)->sole();
        $this->assertSame('hadir', $record->status);
        $this->assertSame(15, $record->menit_pulang_awal);
        $this->assertFalse($record->terlambat);
    }
}
