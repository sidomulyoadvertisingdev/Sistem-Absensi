<?php

namespace App\Services;

use App\Models\Absensi;
use App\Models\Lembur;
use App\Models\Payroll;
use App\Models\SalaryDeductionRule;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayrollService
{
    public function forPeriod(User $user, Carbon $date, ?Collection $rules = null): array
    {
        $date = $date->copy()->startOfMonth();
        abort_if($user->employment_ended_on?->lt($date), 404);
        $period = $date->format('Y-m');
        $stored = $user->relationLoaded('payrolls')
            ? $user->payrolls->first(fn (Payroll $record) => (int) $record->tahun === $date->year && (int) $record->bulan === $date->month)
            : $user->payrolls()->forPeriod($period)->first();

        if ($stored?->details !== null) {
            $details = $stored->details;
            $details['absensis'] = collect($details['absensis'])->map(fn (array $row) => (object) $row);
            $details['jobBonus'] = collect($details['jobBonus'])->map(fn (array $row) => (object) $row);

            return $details;
        }

        return $this->calculate($user, $date, $rules);
    }


    public function summary(User $user, Carbon $date, ?Collection $rules = null): array
    {
        $data = $this->forPeriod($user, $date, $rules);

        return [
            'hari_hadir' => $data['hariKerjaMasuk'],
            'hari_kerja_masuk' => $data['hariKerjaMasuk'],
            'hari_kerja_setara' => $data['hariKerjaSetara'],
            'hari_normal' => $data['hariNormal'],
            'hari_tambahan' => $data['hariTambahan'],
            'hari_telat' => $data['hariTelat'],
            'menit_telat' => $data['menitTerlambat'],
            'hari_tidak_masuk' => $data['offDay'],
            'gaji_pokok' => $data['gajiPokok'],
            'gaji_per_hari' => $data['gajiPerHari'],
            'gaji_bruto' => $data['gajiNormal'],
            'gaji_bonus' => $data['gajiTambahan'],
            ...$data['tunjanganArray'],
            'total_tunjangan' => $data['totalTunjanganMaster'],
            'total_gaji_master' => $data['gajiPokok'] + $data['totalTunjanganMaster'],
            'lembur' => $data['uangLembur'],
            'bonus_job' => $data['totalBonusJob'],
            'potongan_telat' => $data['potonganTelatNominal'],
            'potongan_training' => $data['potonganTrainingNominal'],
            'potongan_izin_pulang_awal' => $data['potonganIzinPulangAwal'],
            'jumlah_izin_pulang_awal' => $data['jumlahIzinPulangAwal'],
            'total_potongan' => $data['totalPotongan'],
            'training_aktif' => (bool) ($data['trainingInfo']['active'] ?? false),
            'training_hari' => (int) ($data['trainingInfo']['overlap_days'] ?? 0),
            'salary_kotor' => $data['salaryKotor'],
            'gaji_diterima' => $data['totalGaji'],
        ];
    }

    public function hasPayroll(User $user, string $period): bool
    {
        if ($user->salary?->aktif) {
            return true;
        }

        return $user->relationLoaded('payrolls')
            ? $user->payrolls->contains(fn (Payroll $record) => $record->details !== null
                && sprintf('%04d-%02d', $record->tahun, $record->bulan) === $period)
            : $user->payrolls()->forPeriod($period)->whereNotNull('details')->exists();
    }

    public function finalizeEmployment(User $user): void
    {
        $date = $user->employment_ended_on->copy()->startOfMonth();
        $period = $date->format('Y-m');
        $stored = $user->payrolls()->forPeriod($period)->first();
        $salary = $user->salary;

        if (!$salary?->aktif || $stored?->status === 'dibayar') {
            return;
        }

        $details = $this->calculate($user, $date);
        $legacyPaid = $salary->is_paid && $salary->payroll_period === $period;
        $this->saveDetails($user, $date, $details, $legacyPaid ? [
            'status' => 'dibayar',
            'paid_at' => $salary->paid_at,
            'paid_by' => $salary->paid_by,
        ] : ['status' => 'draft']);
    }

    public function pay(User $user, Carbon $date, int $payerId): array
    {
        $date = $date->copy()->startOfMonth();
        $period = $date->format('Y-m');

        return DB::transaction(function () use ($user, $date, $period, $payerId) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $salary = $user->salary;
            if (!$user->isKaryawan() || (!$salary || !$this->hasPayroll($user, $period))) {
                throw ValidationException::withMessages(['bulan' => 'Master gaji belum aktif untuk karyawan ini.']);
            }
            if ($user->employment_ended_on?->lt($date)) {
                throw ValidationException::withMessages(['bulan' => 'Periode ini setelah tanggal terakhir kerja.']);
            }
            if ($salary->isPaidFor($period)) {
                throw ValidationException::withMessages(['bulan' => 'Gaji periode ini sudah dibayar.']);
            }

            // Preserve the legacy payment marker before the master is updated to a different period.
            if ($salary->is_paid && $salary->payroll_period) {
                [$year, $month] = explode('-', $salary->payroll_period);
                $user->payrolls()->firstOrCreate(
                    ['tahun' => (int) $year, 'bulan' => (int) $month],
                    ['status' => 'dibayar', 'paid_at' => $salary->paid_at, 'paid_by' => $salary->paid_by],
                );
            }

            $details = $this->forPeriod($user, $date);
            $payment = ['status' => 'dibayar', 'paid_at' => now(), 'paid_by' => $payerId];
            $this->saveDetails($user, $date, $details, $payment);
            $salary->update([
                'is_paid' => true, 'payroll_period' => $period,
                'paid_at' => $payment['paid_at'], 'paid_by' => $payerId,
            ]);

            $end = $user->employment_ended_on?->format('Y-m') === $period
                ? $user->employment_ended_on
                : $date->copy()->endOfMonth();
            $user->absensis()
                ->whereBetween('tanggal', [$date->toDateString(), $end->copy()->endOfDay()->toDateTimeString()])
                ->update(['locked' => true]);

            return $details;
        });
    }

    private function saveDetails(User $user, Carbon $date, array $details, array $payment): Payroll
    {
        $details['totalGaji'] = round($details['totalGaji'], 2);
        $details['absensis'] = $details['absensis']->map(fn ($row) => [
            'tanggal' => Carbon::parse($row->tanggal)->toDateString(),
            'jam_masuk' => $row->jam_masuk,
            'jam_pulang' => $row->jam_pulang,
            'status' => $row->status,
            'menit_terlambat' => $row->menit_terlambat,
        ])->values()->all();
        $details['jobBonus'] = $details['jobBonus']->values()->all();

        return $user->payrolls()->updateOrCreate(
            ['tahun' => $date->year, 'bulan' => $date->month],
            ['total_gaji' => $details['totalGaji'], 'details' => $details] + $payment,
        );
    }

    private function calculate(User $user, Carbon $date, ?Collection $rules = null): array
    {
        $salary = $user->salary;

        $bulan = $date->month;
        $tahun = $date->year;
        $hariKerjaStandar = 26;
        $lastDay = $user->employment_ended_on;
        $end = $date->copy()->endOfMonth();
        $isFinalPeriod = $lastDay?->format('Y-m') === $date->format('Y-m');
        if ($isFinalPeriod) {
            $end = $lastDay->copy()->endOfDay();
        }
        $workedCalendarRatio = $isFinalPeriod ? $end->day / $date->daysInMonth : 1;

        $absensis = Absensi::where('user_id', $user->id)
            ->whereBetween('tanggal', [$date->toDateString(), $end->toDateTimeString()])
            ->get();

        $hariHadir = $absensis->where('status', 'hadir')->count();
        $hariTelat = $absensis->where('status', 'terlambat')->count();

        $presensi = $hariHadir + $hariTelat;
        $hariKerjaMasuk = $presensi;

        $hariNormal     = min($presensi, $hariKerjaStandar);
        $hariTambahan   = max($presensi - $hariKerjaStandar, 0);
        $offDay = max(min($hariKerjaStandar, $end->day) - $hariNormal, 0);

        $menitTerlambat = (int) $absensis
            ->where('status', 'terlambat')
            ->sum('menit_terlambat');

        $tunjanganArray = [
            'tunjangan_umum'      => (float) ($salary->tunjangan_umum ?? 0),
            'tunjangan_transport' => (float) ($salary->tunjangan_transport ?? 0),
            'tunjangan_thr'       => (float) ($salary->tunjangan_thr ?? 0),
            'tunjangan_kesehatan' => (float) ($salary->tunjangan_kesehatan ?? 0),
        ];

        $totalTunjanganMaster = array_sum($tunjanganArray);

        $tunjanganPayroll = $salary->tunjanganUntukPayroll() * $workedCalendarRatio;

        $totalTunjangan = $tunjanganPayroll;
        $tunjanganDibayar = array_map(
            fn (float $nominal) => $salary->include_tunjangan ? $nominal * $workedCalendarRatio : 0.0,
            $tunjanganArray,
        );

        $gajiPerHari = (float) $salary->getGajiHarian($hariKerjaStandar);

        $earlyLeaveSalary = app(EarlyLeaveSalaryService::class)->calculate(
            user: $user,
            absensis: $absensis,
            gajiPerHari: $gajiPerHari,
            bulan: $bulan,
            tahun: $tahun,
            hariKerjaStandar: $hariKerjaStandar
        );

        $gajiNormal = (float) $earlyLeaveSalary['gaji_normal'];
        $gajiTambahan = (float) $earlyLeaveSalary['gaji_tambahan'];
        $gajiBruto = (float) $earlyLeaveSalary['gaji_bruto'];
        $hariKerjaSetara = (float) $earlyLeaveSalary['hari_kerja_setara'];
        $hariNormalSetara = (float) $earlyLeaveSalary['hari_normal_setara'];
        $hariTambahanSetara = (float) $earlyLeaveSalary['hari_tambahan_setara'];
        $jumlahIzinPulangAwal = (int) $earlyLeaveSalary['jumlah_izin_pulang_awal'];
        $potonganIzinPulangAwal = (float) $earlyLeaveSalary['potongan_izin_pulang_awal'];

        $totalJamLembur = Lembur::approvedForPayroll()
            ->where('user_id', $user->id)
            ->whereBetween('tanggal', [$date->toDateString(), $end->toDateTimeString()])
            ->get()
            ->sum(fn ($l) => $l->durasi_jam);

        $uangLembur = $totalJamLembur * (float) ($salary->lembur_per_jam ?? 0);

        $jobBonus = DB::table('job_todo_user')
            ->join('job_todos', 'job_todos.id', '=', 'job_todo_user.job_todo_id')
            ->where('job_todo_user.user_id', $user->id)
            ->where('job_todo_user.status', 'completed')
            ->whereBetween('job_todo_user.completed_at', [$date->toDateTimeString(), $end])
            ->select('job_todos.title', 'job_todos.bonus')
            ->get();

        $totalBonusJob = $jobBonus->sum('bonus');

        $salaryKotor =
            $gajiNormal +
            $gajiTambahan +
            $uangLembur +
            $totalBonusJob +
            $tunjanganPayroll;

        $rules ??= SalaryDeductionRule::where('aktif', true)->get();

        $totalPotongan = 0;
        $potonganTelatNominal = 0;
        $potonganTrainingNominal = 0;

        foreach ($rules as $rule) {

            if (!$rule->isApplicableForPenempatan($user->penempatan)) continue;

            $base = match ($rule->base_source) {

                'gaji_pokok' =>
                    (float) ($salary->gaji_pokok ?? 0),

                'tunjangan' =>
                    collect($rule->tunjangan_items ?? [])
                        ->sum(fn ($item) => $tunjanganArray[$item] ?? 0),

                default =>
                    $salaryKotor,
            };

            if ($base <= 0) continue;

            if ($rule->condition_type === 'terlambat') {

                $trigger = $rule->condition_value ?? 1;

                if ($hariTelat < $trigger) continue;

                if ($rule->max_minutes &&
                    $menitTerlambat < $rule->max_minutes) continue;

                $nilai = $rule->calculate($base);

                $potonganTelatNominal += $nilai;
                $totalPotongan += $nilai;
            }

            if ($rule->condition_type === 'off_day') {

                if ($offDay <= 0) continue;

                $nilai = $rule->calculate($base);
                $totalPotongan += $nilai;
            }
        }

        $trainingInfo = $salary->calculateTrainingDeduction($salaryKotor, $date, $isFinalPeriod ? $end : null);
        $potonganTrainingNominal = (float) ($trainingInfo['deduction_nominal'] ?? 0);
        $totalPotongan += $potonganTrainingNominal;

        $gajiDasar = $gajiBruto;
        $totalLembur = $uangLembur;
        $totalGaji = round(max($salaryKotor - $totalPotongan, 0), 2);

        $gajiPokok = (float) ($salary->gaji_pokok ?? 0);

        return compact(
            'gajiPokok',
            'tunjanganArray',
            'tunjanganDibayar',
            'absensis',
            'jobBonus',

            'hariHadir',
            'hariTelat',
            'hariKerjaMasuk',
            'hariKerjaSetara',
            'hariNormalSetara',
            'hariTambahanSetara',
            'hariNormal',
            'hariTambahan',
            'offDay',
            'menitTerlambat',

            'gajiPerHari',
            'gajiNormal',
            'gajiTambahan',
            'gajiBruto',
            'gajiDasar',
            'jumlahIzinPulangAwal',
            'potonganIzinPulangAwal',

            'totalJamLembur',
            'uangLembur',
            'totalLembur',

            'totalBonusJob',

            'totalTunjanganMaster',
            'tunjanganPayroll',
            'totalTunjangan',

            'salaryKotor',

            'potonganTelatNominal',
            'potonganTrainingNominal',
            'totalPotongan',
            'trainingInfo',

            'totalGaji'
        );
    }

}
