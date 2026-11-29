<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Absensi;
use App\Models\Lembur;
use App\Models\SalaryDeductionRule;
use App\Services\EarlyLeaveSalaryService;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LaporanController extends Controller
{
    public function index(Request $request)
    {
        return view('admin.laporan.index', $this->buildLaporan($request));
    }

    public function absensi(Request $request, ?User $karyawan = null)
    {
        $filter = $request->validate([
            'bulan' => ['nullable', 'integer', 'between:1,12'],
            'tahun' => ['nullable', 'integer', 'between:1900,9999'],
            'penempatan' => ['nullable', 'string', 'max:255'],
            'karyawan' => ['nullable', 'integer', 'min:1'],
        ]);

        $bulan = (int) ($filter['bulan'] ?? now()->month);
        $tahun = (int) ($filter['tahun'] ?? now()->year);
        $penempatanFilter = $filter['penempatan'] ?? null;
        if (!$karyawan && isset($filter['karyawan'])) {
            return redirect()->route('admin.laporan.absensi.karyawan', [
                'karyawan' => $filter['karyawan'],
                'bulan' => $bulan,
                'tahun' => $tahun,
                'penempatan' => $penempatanFilter,
            ]);
        }

        abort_if($karyawan && !$karyawan->isKaryawan(), 404);

        $periode = Carbon::create($tahun, $bulan, 1);
        $penempatanList = collect();
        $karyawanList = collect();

        if (!$karyawan) {
            $penempatanList = User::where('role', User::ROLE_KARYAWAN)
                ->whereNotNull('penempatan')
                ->distinct()
                ->orderBy('penempatan')
                ->pluck('penempatan');

            $karyawanList = User::where('role', User::ROLE_KARYAWAN)
                ->when($penempatanFilter !== null, fn ($query) => $query->where('penempatan', $penempatanFilter))
                ->orderBy('name')
                ->get(['id', 'name', 'penempatan']);
        }
        $absensis = $karyawan
            ? $karyawan->absensis()
                ->whereMonth('tanggal', $bulan)
                ->whereYear('tanggal', $tahun)
                ->orderBy('tanggal')
                ->orderBy('id')
                ->get([
                    'id', 'tanggal', 'jadwal_snapshot', 'jam_masuk', 'jam_pulang',
                    'istirahat_mulai', 'istirahat_selesai', 'status',
                    'menit_terlambat', 'menit_pulang_awal', 'locked',
                ])
            : collect();
        $recordsPerDate = $absensis->countBy(fn (Absensi $record) => $record->tanggal->toDateString());

        return view('admin.laporan.absensi', [
            'bulan' => $bulan,
            'tahun' => $tahun,
            'periode' => $periode,
            'penempatanFilter' => $penempatanFilter,
            'penempatanList' => $penempatanList,
            'karyawanList' => $karyawanList,
            'karyawan' => $karyawan,
            'absensis' => $absensis,
            ...$this->attendanceTotals($absensis),
            'recordsPerDate' => $recordsPerDate,
        ]);
    }

    public function exportPdf(Request $request)
    {
        $data = $this->buildLaporan($request);

        return Pdf::loadView('admin.laporan.gaji-pdf', $data)
            ->setPaper('a4', 'landscape')
            ->stream("Laporan-Gaji-{$data['bulan']}-{$data['tahun']}.pdf");
    }

    /*
    =================================================
    FINAL PAYROLL ENGINE — SAFE VERSION
    + FILTER PENEMPATAN
    =================================================
    */

    private function buildLaporan(Request $request): array
    {
        $bulan = (int) ($request->bulan ?? date('m'));
        $tahun = (int) ($request->tahun ?? date('Y'));
        $hariKerjaStandar = 26;

        // 🔥 FILTER TEMPAT
        $penempatanFilter = $request->penempatan;

        $usersQuery = User::with('salary')
            ->where('role', User::ROLE_KARYAWAN);

        if (!empty($penempatanFilter)) {
            $usersQuery->where('penempatan', $penempatanFilter);
        }

        $users = $usersQuery
            ->orderBy('name')
            ->get();

        // daftar tempat untuk dropdown filter
        $penempatanList = User::whereNotNull('penempatan')
            ->distinct()
            ->pluck('penempatan');

        $rules = SalaryDeductionRule::where('aktif', true)->get();

        $laporan = [];
        $no = 1;

        foreach ($users as $user) {

            $salary = $user->salary;
            if (!$salary || !$salary->aktif) continue;

            /*
            ================= ABSENSI
            */

            $absensis = Absensi::where('user_id', $user->id)
                ->whereMonth('tanggal', $bulan)
                ->whereYear('tanggal', $tahun)
                ->get();

            ['hariHadir' => $presensi, 'hariTelat' => $hariTelat, 'menitTelat' => $menitTerlambat] =
                $this->attendanceTotals($absensis);
            $hariKerjaMasuk = $presensi;

            $hariNormal     = min($presensi, $hariKerjaStandar);
            $hariTambahan   = max($presensi - $hariKerjaStandar, 0);
            $hariTidakMasuk = max($hariKerjaStandar - $hariNormal, 0);

            /*
            ================= TUNJANGAN
            */

            $tunjangan = [
                'tunjangan_umum'      => (float) ($salary->tunjangan_umum ?? 0),
                'tunjangan_transport' => (float) ($salary->tunjangan_transport ?? 0),
                'tunjangan_thr'       => (float) ($salary->tunjangan_thr ?? 0),
                'tunjangan_kesehatan' => (float) ($salary->tunjangan_kesehatan ?? 0),
            ];

            $totalTunjangan = array_sum($tunjangan);
            $totalGajiMaster = (float) ($salary->gaji_pokok ?? 0) + $totalTunjangan;

            /*
            ================= GAJI
            */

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
            $hariKerjaSetara = (float) $earlyLeaveSalary['hari_kerja_setara'];
            $jumlahIzinPulangAwal = (int) $earlyLeaveSalary['jumlah_izin_pulang_awal'];
            $potonganIzinPulangAwal = (float) $earlyLeaveSalary['potongan_izin_pulang_awal'];

            /*
            ================= LEMBUR
            */

            $totalJamLembur = Lembur::approvedForPayroll()
                ->where('user_id', $user->id)
                ->whereMonth('tanggal', $bulan)
                ->whereYear('tanggal', $tahun)
                ->get()
                ->sum(fn ($l) => $l->durasi_jam);

            $uangLembur = $totalJamLembur * (float) ($salary->lembur_per_jam ?? 0);

            /*
            ================= BONUS JOB
            */

            $bonusJob = DB::table('job_todo_user')
                ->join('job_todos', 'job_todos.id', '=', 'job_todo_user.job_todo_id')
                ->where('job_todo_user.user_id', $user->id)
                ->where('job_todo_user.status', 'completed')
                ->whereMonth('job_todo_user.completed_at', $bulan)
                ->whereYear('job_todo_user.completed_at', $tahun)
                ->sum('job_todos.bonus');

            /*
            ================= SALARY KOTOR
            */

            $salaryKotor =
                $gajiNormal +
                $gajiTambahan +
                $uangLembur +
                $bonusJob;

            if ($salary->include_tunjangan) {
                $salaryKotor += $totalTunjangan;
            }

            /*
            ================= RULE ENGINE POTONGAN
            */

            $totalPotongan = 0;
            $potonganTelat = 0;
            $potonganTraining = 0;

            foreach ($rules as $rule) {

                if (!$rule->isApplicableForPenempatan($user->penempatan)) continue;

                $base = match ($rule->base_source) {

                    'gaji_pokok' =>
                        (float) ($salary->gaji_pokok ?? 0),

                    'tunjangan' =>
                        collect($rule->tunjangan_items ?? [])
                            ->sum(fn ($item) => $tunjangan[$item] ?? 0),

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

                    $potonganTelat += $nilai;
                    $totalPotongan += $nilai;
                }

                if ($rule->condition_type === 'off_day') {

                    if ($hariTidakMasuk <= 0) continue;

                    $nilai = $rule->calculate($base);

                    $totalPotongan += $nilai;
                }
            }

            $trainingInfo = $salary->calculateTrainingDeduction(
                $salaryKotor,
                Carbon::create($tahun, $bulan, 1)
            );

            $potonganTraining = (float) ($trainingInfo['deduction_nominal'] ?? 0);
            $totalPotongan += $potonganTraining;

            /*
            ================= FINAL
            */

            $gajiDiterima = max($salaryKotor - $totalPotongan, 0);

            /*
            ================= OUTPUT
            */

            $laporan[] = [

                'no' => $no++,
                'user_id' => $user->id,

                'toko' => $user->penempatan ?? '-',
                'nama' => $user->name,

                'hari_hadir'       => $presensi,
                'hari_kerja_masuk' => $hariKerjaMasuk,
                'hari_kerja_setara'=> $hariKerjaSetara,
                'hari_normal'      => $hariNormal,
                'hari_tambahan'    => $hariTambahan,
                'hari_telat'       => $hariTelat,
                'hari_tidak_masuk' => $hariTidakMasuk,
                'menit_telat'      => $menitTerlambat,

                'gaji_pokok'   => (float) ($salary->gaji_pokok ?? 0),
                'gaji_per_hari'=> $gajiPerHari,
                'total_tunjangan' => $totalTunjangan,
                'total_gaji_master' => $totalGajiMaster,

                'gaji_bruto' => $gajiNormal,
                'gaji_bonus' => $gajiTambahan,

                'tunjangan_umum'      => $tunjangan['tunjangan_umum'],
                'tunjangan_transport' => $tunjangan['tunjangan_transport'],
                'tunjangan_thr'       => $tunjangan['tunjangan_thr'],
                'tunjangan_kesehatan' => $tunjangan['tunjangan_kesehatan'],

                'lembur'    => $uangLembur,
                'bonus_job' => $bonusJob,

                'potongan_telat' => $potonganTelat,
                'potongan_training' => $potonganTraining,
                'potongan_izin_pulang_awal' => $potonganIzinPulangAwal,
                'jumlah_izin_pulang_awal' => $jumlahIzinPulangAwal,
                'total_potongan' => $totalPotongan,
                'training_aktif' => (bool) ($trainingInfo['active'] ?? false),
                'training_hari' => (int) ($trainingInfo['overlap_days'] ?? 0),

                'salary_kotor'  => $salaryKotor,
                'gaji_diterima' => $gajiDiterima,
            ];
        }

        return compact(
            'laporan',
            'bulan',
            'tahun',
            'penempatanFilter',
            'penempatanList'
        );
    }

    /** @return array{hariHadir: int, hariTelat: int, menitTelat: int} */
    private function attendanceTotals(Collection $absensis): array
    {
        $terlambat = $absensis->where('status', 'terlambat');

        return [
            'hariHadir' => $terlambat->count() + $absensis->where('status', 'hadir')->count(),
            'hariTelat' => $terlambat->count(),
            'menitTelat' => (int) $terlambat->sum(fn (Absensi $record) => (int) $record->menit_terlambat),
        ];
    }
}
