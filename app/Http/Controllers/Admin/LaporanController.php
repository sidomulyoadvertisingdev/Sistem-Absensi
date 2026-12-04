<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Absensi;

use App\Models\SalaryDeductionRule;
use App\Services\PayrollService;
use App\Services\FinanceLogReport;
use App\Services\ReportDownload;
use Carbon\Carbon;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class LaporanController extends Controller
{
    public function index(Request $request)
    {
        return view('admin.laporan.index', $this->buildLaporan($request));
    }

    public function absensi(Request $request, FinanceLogReport $report, ?User $karyawan = null)
    {
        [$periode, $penempatanFilter, $karyawanId] = $this->logFilters($request, $karyawan?->id, preferAvailableMonth: true);
        $bulan = $periode->month;
        $tahun = $periode->year;
        if (!$karyawan && $karyawanId !== null) {
            return redirect()->route('admin.laporan.absensi.karyawan', [
                'karyawan' => $karyawanId,
                'bulan' => $bulan,
                'tahun' => $tahun,
                'penempatan' => $penempatanFilter,
            ]);
        }

        abort_if($karyawan && !$karyawan->isKaryawan(), 404);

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
        $karyawan?->load($report->relations($periode));
        $absensis = $karyawan?->absensis ?? collect();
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

    public function exportFinance(Request $request, string $format, FinanceLogReport $report, ReportDownload $download): StreamedResponse
    {
        [$periode, $penempatan, $karyawanId] = $this->logFilters($request, preferAvailableMonth: true);
        $employees = User::where('role', User::ROLE_KARYAWAN);
        $scope = $penempatan ?? 'Semua penempatan';
        if ($karyawanId !== null) {
            $scope = $employees->whereKey($karyawanId)->firstOrFail(['id', 'name'])->name;
        } elseif ($penempatan !== null) {
            $employees->where('penempatan', $penempatan);
        }

        $employees = $employees->select(['id', 'name', 'penempatan'])
            ->with($report->relations($periode))
            ->lazyById(200);

        return $download->make(
            $format,
            'laporan-keuangan-'.$periode->format('Y-m'),
            'Laporan Keuangan Karyawan',
            $periode->locale('id')->translatedFormat('F Y').' | '.$scope,
            $report->tables($employees),
        );
    }

    private function logFilters(Request $request, ?int $employeeId = null, bool $preferAvailableMonth = false): array
    {
        $filter = $request->validate([
            'bulan' => ['nullable', 'integer', 'between:1,12'],
            'tahun' => ['nullable', 'integer', 'between:1900,9999'],
            'penempatan' => ['nullable', 'string', 'max:255'],
            'karyawan' => ['nullable', 'integer', 'min:1'],
        ]);

        $penempatan = filled($filter['penempatan'] ?? null) ? $filter['penempatan'] : null;
        $karyawanId = $employeeId ?? (filled($filter['karyawan'] ?? null) ? (int) $filter['karyawan'] : null);
        $today = now(config('app.attendance_timezone'));
        $period = Carbon::create((int) ($filter['tahun'] ?? $today->year), (int) ($filter['bulan'] ?? $today->month), 1);

        if ($preferAvailableMonth && !isset($filter['bulan']) && !isset($filter['tahun'])) {
            $latest = Absensi::where('tanggal', '<', $today->copy()->addDay()->toDateString())
                ->whereHas('user', fn ($query) => $query->where('role', User::ROLE_KARYAWAN)
                    ->when($karyawanId !== null, fn ($query) => $query->whereKey($karyawanId))
                    ->when($karyawanId === null && $penempatan !== null, fn ($query) => $query->where('penempatan', $penempatan)))
                ->max('tanggal');
            if ($latest) {
                $period = Carbon::parse($latest)->startOfMonth();
            }
        }

        return [$period, $penempatan, $karyawanId];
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
        [$period, $penempatanFilter] = $this->logFilters($request);
        $bulan = $period->month;
        $tahun = $period->year;
        $payroll = app(PayrollService::class);
        $periodYm = $period->format('Y-m');
        $users = User::with(['salary', 'payrolls' => fn ($query) => $query->forPeriod($periodYm)])
            ->where('role', User::ROLE_KARYAWAN)
            ->employedDuring($period)
            ->when($penempatanFilter !== null, fn ($query) => $query->where('penempatan', $penempatanFilter))
            ->orderBy('name')
            ->get();
        $penempatanList = User::whereNotNull('penempatan')->distinct()->pluck('penempatan');
        $rules = SalaryDeductionRule::where('aktif', true)->get();
        $laporan = [];

        foreach ($users as $user) {
            if (!$payroll->hasPayroll($user, $periodYm)) {
                continue;
            }

            $laporan[] = [
                'no' => count($laporan) + 1,
                'user_id' => $user->id,
                'toko' => $user->penempatan ?? '-',
                'nama' => $user->name,
                'employment_ended_on' => $user->employment_ended_on,
                'is_paid' => $user->payrolls->first()?->status === 'dibayar'
                    || ($user->salary?->is_paid && $user->salary->payroll_period === $periodYm),
                ...$payroll->summary($user, $period, $rules),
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
