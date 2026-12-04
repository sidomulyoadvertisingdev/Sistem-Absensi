<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserSalary;
use App\Services\PayrollService;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendancePayrollIntegrationController extends Controller
{
    public function __construct(private PayrollService $payroll)
    {
    }

    public function index(Request $request): JsonResponse
    {
        if ($response = $this->ensureAuthorized($request, 'integration.attendance.payroll.read')) {
            return $response;
        }

        $validated = $request->validate([
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'year' => ['nullable', 'integer', 'min:2020', 'max:2100'],
            'search' => ['nullable', 'string', 'max:100'],
            'penempatan' => ['nullable', 'string', 'max:100'],
            'outlet_name' => ['nullable', 'string', 'max:100'],
            'outlet' => ['nullable', 'string', 'max:100'],
        ]);

        $month = (int) ($validated['month'] ?? now()->month);
        $year = (int) ($validated['year'] ?? now()->year);
        $search = trim((string) ($validated['search'] ?? ''));
        $penempatanFilter = $this->resolvePenempatanFilter($request);
        $periodDate = Carbon::create($year, $month, 1)->startOfMonth();
        $periodYm = $periodDate->format('Y-m');

        $query = User::query()
            ->with(['salary', 'payrolls' => fn ($query) => $query->forPeriod($periodYm)])
            ->employedDuring($periodDate)
            ->where('role', User::ROLE_KARYAWAN);

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder->where('name', 'like', '%' . $search . '%')
                    ->orWhere('email', 'like', '%' . $search . '%')
                    ->orWhere('nik', 'like', '%' . $search . '%')
                    ->orWhere('jabatan', 'like', '%' . $search . '%')
                    ->orWhere('penempatan', 'like', '%' . $search . '%');
            });
        }

        if ($penempatanFilter !== '') {
            $query->where('penempatan', 'like', '%' . $penempatanFilter . '%');
        }

        $users = $query->orderBy('name')->get();

        $rows = $users->values()->map(function (User $user, int $index) use ($periodDate, $periodYm) {
            $salary = $user->salary;
            $payroll = $this->calculatePayrollSummary($user, $periodDate);

            $record = $user->payrolls->first();
            $isPaidForPeriod = $record?->status === 'dibayar' || ($salary?->is_paid && $salary->payroll_period === $periodYm);
            $paidAt = $record ? $record->paid_at : ($isPaidForPeriod ? $salary?->paid_at : null);

            return array_merge([
                'no' => $index + 1,
                'employee_id' => (int) $user->id,
                'employee_name' => (string) ($user->name ?? '-'),
                'position_name' => (string) ($user->jabatan ?? '-'),
                'outlet_name' => (string) ($user->penempatan ?? '-'),
                'salary_exists' => (bool) $salary,
                'salary_active' => (bool) ($salary->aktif ?? false),
                'is_paid' => $isPaidForPeriod,
                'payroll_period' => $periodYm,
                'paid_at' => $paidAt?->toDateTimeString(),
                'employment_ended_on' => $user->employment_ended_on?->toDateString(),
                'can_pay' => $this->payroll->hasPayroll($user, $periodYm) && !$isPaidForPeriod,
                'salary' => [
                    'gaji_pokok' => (float) ($salary->gaji_pokok ?? 0),
                    'gaji_harian' => (float) ($salary->gaji_harian ?? 0),
                    'gaji_harian_mode' => (string) ($salary->gaji_harian_mode ?? 'manual'),
                    'include_tunjangan' => (bool) ($salary->include_tunjangan ?? false),
                    'tunjangan_umum' => (float) ($salary->tunjangan_umum ?? 0),
                    'tunjangan_transport' => (float) ($salary->tunjangan_transport ?? 0),
                    'tunjangan_thr' => (float) ($salary->tunjangan_thr ?? 0),
                    'tunjangan_kesehatan' => (float) ($salary->tunjangan_kesehatan ?? 0),
                    'lembur_per_jam' => (float) ($salary->lembur_per_jam ?? 0),
                    'aktif' => (bool) ($salary->aktif ?? false),
                    'training_enabled' => (bool) ($salary->training_enabled ?? false),
                    'training_start_date' => !empty($salary?->training_start_date)
                        ? Carbon::parse($salary->training_start_date)->toDateString()
                        : null,
                    'training_duration_days' => (int) ($salary->training_duration_days ?? 0),
                    'training_deduction_type' => (string) ($salary->training_deduction_type ?? 'percentage'),
                    'training_deduction_value' => (float) ($salary->training_deduction_value ?? 0),
                ],
            ], $payroll);
        });

        return response()->json([
            'status' => 'ok',
            'message' => 'Data gaji berhasil diambil.',
            'data' => [
                'period' => [
                    'month' => $month,
                    'year' => $year,
                    'ym' => $periodYm,
                ],
                'summary' => [
                    'employee_count' => $rows->count(),
                    'salary_active_count' => (int) $rows->where('salary_active', true)->count(),
                    'paid_count' => (int) $rows->where('is_paid', true)->count(),
                    'payroll_total' => (float) $rows->sum('gaji_diterima'),
                ],
                'rows' => $rows->values(),
            ],
        ]);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        if ($response = $this->ensureAuthorized($request, 'integration.attendance.payroll.write')) {
            return $response;
        }

        if (!$user->isKaryawan()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Karyawan tidak valid.',
            ], 422);
        }

        $request->validate([
            'gaji_pokok' => ['required', 'numeric', 'min:0'],
            'gaji_harian' => ['nullable', 'numeric', 'min:0'],
            'gaji_harian_mode' => ['nullable', 'in:manual,pokok,pokok_plus_tunjangan'],
            'tunjangan_umum' => ['nullable', 'numeric', 'min:0'],
            'tunjangan_transport' => ['nullable', 'numeric', 'min:0'],
            'tunjangan_thr' => ['nullable', 'numeric', 'min:0'],
            'tunjangan_kesehatan' => ['nullable', 'numeric', 'min:0'],
            'lembur_per_jam' => ['nullable', 'numeric', 'min:0'],
            'include_tunjangan' => ['nullable', 'boolean'],
            'aktif' => ['nullable', 'boolean'],
            'training_enabled' => ['nullable', 'boolean'],
            'training_start_date' => ['nullable', 'required_if:training_enabled,1', 'date'],
            'training_duration_days' => ['nullable', 'required_if:training_enabled,1', 'integer', 'min:1', 'max:365'],
            'training_deduction_type' => ['nullable', 'required_if:training_enabled,1', 'in:percentage,fixed'],
            'training_deduction_value' => ['nullable', 'required_if:training_enabled,1', 'numeric', 'min:0'],
        ]);

        $gajiPokok = (float) $request->input('gaji_pokok', 0);
        $mode = (string) ($request->input('gaji_harian_mode') ?: 'manual');
        $hariKerjaStandar = 26;

        $tunjanganUmum = (float) $request->input('tunjangan_umum', 0);
        $tunjanganTransport = (float) $request->input('tunjangan_transport', 0);
        $tunjanganThr = (float) $request->input('tunjangan_thr', 0);
        $tunjanganKesehatan = (float) $request->input('tunjangan_kesehatan', 0);
        $tunjanganTotal = $tunjanganUmum + $tunjanganTransport + $tunjanganThr + $tunjanganKesehatan;

        if ($mode === 'pokok') {
            $gajiHarian = $gajiPokok / $hariKerjaStandar;
        } elseif ($mode === 'pokok_plus_tunjangan') {
            $gajiHarian = ($gajiPokok + $tunjanganTotal) / $hariKerjaStandar;
        } else {
            $gajiHarian = (float) $request->input('gaji_harian', 0);
        }

        $trainingEnabled = $request->boolean('training_enabled');

        $salary = UserSalary::updateOrCreate(
            ['user_id' => $user->id],
            [
                'gaji_pokok' => $gajiPokok,
                'gaji_harian' => round($gajiHarian, 2),
                'gaji_harian_mode' => $mode,
                'auto_generate_harian' => $mode !== 'manual',
                'tunjangan_umum' => $tunjanganUmum,
                'tunjangan_transport' => $tunjanganTransport,
                'tunjangan_thr' => $tunjanganThr,
                'tunjangan_kesehatan' => $tunjanganKesehatan,
                'lembur_per_jam' => (float) $request->input('lembur_per_jam', 0),
                'include_tunjangan' => $request->boolean('include_tunjangan'),
                'aktif' => $request->boolean('aktif'),
                'training_enabled' => $trainingEnabled,
                'training_start_date' => $trainingEnabled ? $request->input('training_start_date') : null,
                'training_duration_days' => $trainingEnabled ? (int) $request->input('training_duration_days', 0) : 0,
                'training_deduction_type' => $trainingEnabled ? (string) ($request->input('training_deduction_type') ?: 'percentage') : 'percentage',
                'training_deduction_value' => $trainingEnabled ? (float) $request->input('training_deduction_value', 0) : 0,
            ]
        );

        return response()->json([
            'status' => 'ok',
            'message' => 'Master gaji berhasil disimpan.',
            'data' => [
                'employee_id' => (int) $user->id,
                'employee_name' => (string) ($user->name ?? '-'),
                'salary' => $salary,
            ],
        ]);
    }

    public function pay(Request $request, User $user): JsonResponse
    {
        if ($response = $this->ensureAuthorized($request, 'integration.attendance.payroll.write')) {
            return $response;
        }

        if (!$user->isKaryawan()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Karyawan tidak valid.',
            ], 422);
        }

        $validated = $request->validate([
            'period' => ['nullable', 'date_format:Y-m'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'year' => ['nullable', 'integer', 'min:2020', 'max:2100'],
        ]);

        $periodYm = (string) ($validated['period'] ?? '');
        if ($periodYm === '') {
            $month = (int) ($validated['month'] ?? now()->month);
            $year = (int) ($validated['year'] ?? now()->year);
            $periodYm = sprintf('%04d-%02d', $year, $month);
        }

        $date = Carbon::createFromFormat('!Y-m', $periodYm);
        try {
            $this->payroll->pay($user, $date, $request->user()->id);
        } catch (ValidationException $exception) {
            return response()->json(['status' => 'error', 'message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'status' => 'ok',
            'message' => 'Pembayaran gaji berhasil diproses.',
            'data' => [
                'employee_id' => (int) $user->id,
                'period' => $periodYm,
                'paid_at' => now()->toDateTimeString(),
            ],
        ]);
    }

    private function ensureAuthorized(Request $request, string $ability): ?JsonResponse
    {
        $user = $request->user();

        if (!$user || !$user->isPanelAdmin()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akses ditolak.',
            ], 403);
        }

        $token = $user->currentAccessToken();
        if ($request->bearerToken() && $token && !$token->can($ability)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Token tidak memiliki izin untuk endpoint ini.',
            ], 403);
        }

        return null;
    }

    private function resolvePenempatanFilter(Request $request): string
    {
        $candidates = [
            (string) $request->input('penempatan', ''),
            (string) $request->input('outlet_name', ''),
            (string) $request->input('outlet', ''),
        ];

        foreach ($candidates as $candidate) {
            $value = trim($candidate);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function calculatePayrollSummary(User $user, Carbon $date): array
    {
        if (!$this->payroll->hasPayroll($user, $date->format('Y-m'))) {
            return [
                'hari_hadir' => 0,
                'hari_normal' => 0,
                'hari_tambahan' => 0,
                'hari_telat' => 0,
                'menit_telat' => 0,
                'hari_tidak_masuk' => 0,
                'gaji_per_hari' => 0.0,
                'gaji_bruto' => 0.0,
                'gaji_bonus' => 0.0,
                'tunjangan_umum' => 0.0,
                'tunjangan_transport' => 0.0,
                'tunjangan_thr' => 0.0,
                'tunjangan_kesehatan' => 0.0,
                'total_tunjangan' => 0.0,
                'total_gaji_master' => 0.0,
                'lembur' => 0.0,
                'bonus_job' => 0.0,
                'potongan_training' => 0.0,
                'total_potongan' => 0.0,
                'salary_kotor' => 0.0,
                'gaji_diterima' => 0.0,
            ];
        }

        $summary = $this->payroll->summary($user, $date);

        return array_intersect_key($summary, array_flip([
            'hari_hadir', 'hari_normal', 'hari_tambahan', 'hari_telat', 'menit_telat', 'hari_tidak_masuk',
            'gaji_per_hari', 'gaji_bruto', 'gaji_bonus', 'tunjangan_umum', 'tunjangan_transport',
            'tunjangan_thr', 'tunjangan_kesehatan', 'total_tunjangan', 'total_gaji_master', 'lembur', 'bonus_job',
            'potongan_training', 'total_potongan', 'salary_kotor', 'gaji_diterima',
        ]));
    }
}
