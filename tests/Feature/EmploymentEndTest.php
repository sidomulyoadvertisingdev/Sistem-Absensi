<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EmploymentEndTest extends TestCase
{
    use RefreshDatabase;

    public function test_final_payroll_stops_on_last_workday_and_stays_payable(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 18));
        $this->withoutVite();
        $admin = User::factory()->create(['role' => User::ROLE_OWNER]);
        $employee = User::factory()->create(['role' => User::ROLE_KARYAWAN]);
        $employee->salary()->create([
            'aktif' => true, 'gaji_pokok' => 2600000, 'include_tunjangan' => true,
            'tunjangan_umum' => 300000, 'lembur_per_jam' => 50000,
            'is_paid' => true, 'payroll_period' => '2026-10', 'paid_at' => now(),
        ]);
        foreach (['2026-11-14', '2026-11-15', '2026-11-16'] as $date) {
            $employee->absensis()->create(['tanggal' => $date, 'status' => 'hadir', 'jam_masuk' => '08:00:00']);
            $employee->lemburs()->create([
                'tanggal' => $date, 'status' => 'approved', 'jam_mulai' => '17:00:00', 'jam_selesai' => '18:00:00',
            ]);
        }

        $end = route('admin.karyawan.end-employment', $employee);
        $this->actingAs($admin)->get(route('admin.karyawan.edit', $employee))->assertOk()->assertSee($end);
        $this->post($end, ['employment_ended_on' => '2026-11-19', 'employment_end_reason' => 'resign'])
            ->assertSessionHasErrors('employment_ended_on');
        $this->post($end, ['employment_ended_on' => '2026-11-15', 'employment_end_reason' => 'resign'])
            ->assertRedirect(route('admin.karyawan.index'));
        $this->assertSame('2026-11-15', $employee->fresh()->employment_ended_on->toDateString());
        $this->assertDatabaseHas('payrolls', ['user_id' => $employee->id, 'bulan' => 11, 'status' => 'draft', 'total_gaji' => 450000]);
        $this->assertDatabaseCount('absensis', 3);

        // The final amount stays fixed after a salary change or a repeated request.
        $employee->salary()->update(['gaji_pokok' => 5200000]);
        $this->post($end, ['employment_ended_on' => '2026-11-17', 'employment_end_reason' => 'diberhentikan'])
            ->assertSessionHas('warning');
        $this->get(route('admin.gaji.detail', $employee))
            ->assertOk()->assertViewHas('totalGaji', 450000)
            ->assertSeeText('Gaji akhir sampai 15-11-2026');
        $this->get(route('admin.gaji.slip.pdf', $employee))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('admin.laporan', ['bulan' => 11, 'tahun' => 2026]))
            ->assertOk()->assertViewHas('laporan', fn ($rows) => $rows[0]['gaji_diterima'] == 450000);
        $this->get(route('admin.laporan', ['bulan' => 12, 'tahun' => 2026]))
            ->assertOk()->assertViewHas('laporan', []);
        $this->get(route('admin.laporan.absensi.karyawan', ['karyawan' => $employee, 'bulan' => 11, 'tahun' => 2026]))
            ->assertOk()->assertSeeText('Terakhir kerja 15-11-2026');

        $token = $admin->createToken('integration:payroll', ['integration.attendance.payroll.read', 'integration.attendance.payroll.write'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $integration = '/api/integrations/attendance/salaries';
        $this->withToken($token)->getJson($integration.'?month=11&year=2026')
            ->assertOk()->assertJsonPath('data.rows.0.gaji_diterima', 450000);
        $this->postJson($integration.'/'.$employee->id.'/pay', ['period' => '2026-12'])->assertUnprocessable();
        $this->postJson($integration.'/'.$employee->id.'/pay', ['period' => '2026-11'])->assertOk();
        $this->postJson($integration.'/'.$employee->id.'/pay', ['period' => '2026-11'])->assertUnprocessable();
        $this->assertDatabaseHas('payrolls', ['user_id' => $employee->id, 'bulan' => 11, 'status' => 'dibayar', 'total_gaji' => 450000]);
        $this->assertTrue($employee->salary()->first()->isPaidFor('2026-10'));
        $this->assertTrue((bool) $employee->absensis()->whereDate('tanggal', '2026-11-15')->value('locked'));
    }

    public function test_offboarding_revokes_existing_access_and_blocks_new_login(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_HRD]);
        $employee = User::factory()->create(['role' => User::ROLE_KARYAWAN, 'remember_token' => 'old-token']);
        $token = $employee->createToken('mobile')->plainTextToken;
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            'id' => 'employee-session', 'user_id' => $employee->id, 'payload' => '', 'last_activity' => now()->timestamp,
        ]);

        $this->actingAs($admin)->post(route('admin.karyawan.end-employment', $employee), [
            'employment_ended_on' => now()->toDateString(), 'employment_end_reason' => 'diberhentikan',
        ])->assertRedirect(route('admin.karyawan.index'));

        $this->assertDatabaseMissing('sessions', ['id' => 'employee-session']);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $employee->id]);
        $this->assertNull($employee->fresh()->remember_token);
        Auth::forgetGuards();

        $this->withToken($token)->getJson('/api/profile')->assertUnauthorized();
        $credentials = ['email' => $employee->email, 'password' => 'password'];
        $this->postJson('/api/login', $credentials)->assertForbidden();
        Auth::shouldUse('web');
        $this->from('/login')->post('/login', $credentials)->assertSessionHasErrors('email');
        $this->actingAs($employee->fresh(), 'web')->post(route('app.update.ack'))->assertRedirect(route('login'));
    }
}
