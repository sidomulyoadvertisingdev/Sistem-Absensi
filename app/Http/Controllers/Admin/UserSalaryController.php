<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserSalary;
use Illuminate\Http\Request;
use Carbon\Carbon;

class UserSalaryController extends Controller
{
    public function index(Request $request)
    {
        $filter = $request->validate(['bulan' => ['nullable', 'date_format:Y-m']]);
        $bulan = $filter['bulan'] ?? now()->format('Y-m');
        $date = Carbon::createFromFormat('!Y-m', $bulan);

        $users = User::with(['salary', 'payrolls' => fn ($query) => $query->forPeriod($bulan)])
            ->where('role', User::ROLE_KARYAWAN)
            ->employedDuring($date)
            ->orderBy('name')
            ->get();

        return view('admin.gaji.index', compact('users', 'bulan'));
    }

    public function edit(User $user)
    {
        abort_if(!$user->isKaryawan(), 403);

        return view('admin.gaji.edit', compact('user'));
    }

    /*
    ===============================================
    UPDATE MASTER GAJI USER (TIDAK DIUBAH)
    ===============================================
    */
    public function update(Request $request, User $user)
    {
        abort_if(!$user->isKaryawan(), 403);

        $request->validate([
            'gaji_pokok'          => 'required|numeric|min:0',
            'gaji_harian'         => 'nullable|numeric|min:0',

            'tunjangan_umum'      => 'nullable|numeric|min:0',
            'tunjangan_transport' => 'nullable|numeric|min:0',
            'tunjangan_thr'       => 'nullable|numeric|min:0',
            'tunjangan_kesehatan' => 'nullable|numeric|min:0',

            'lembur_per_jam'      => 'nullable|numeric|min:0',

            'gaji_harian_mode'    => 'nullable|in:manual,pokok,pokok_plus_tunjangan',

            'training_enabled'         => 'nullable|boolean',
            'training_start_date'      => 'nullable|required_if:training_enabled,1|date',
            'training_duration_days'   => 'nullable|required_if:training_enabled,1|integer|min:1|max:365',
            'training_deduction_type'  => 'nullable|required_if:training_enabled,1|in:percentage,fixed',
            'training_deduction_value' => 'nullable|required_if:training_enabled,1|numeric|min:0',
        ]);

        $hariKerjaStandar = 26;

        $gajiPokok = (float) $request->gaji_pokok;

        $tunjanganTotal =
            (float) ($request->tunjangan_umum ?? 0) +
            (float) ($request->tunjangan_transport ?? 0) +
            (float) ($request->tunjangan_thr ?? 0) +
            (float) ($request->tunjangan_kesehatan ?? 0);

        $mode = $request->gaji_harian_mode ?? 'manual';
        $trainingEnabled = $request->boolean('training_enabled');

        if ($mode === 'pokok') {

            $gajiHarian = $gajiPokok / $hariKerjaStandar;

        } elseif ($mode === 'pokok_plus_tunjangan') {

            $gajiHarian = ($gajiPokok + $tunjanganTotal) / $hariKerjaStandar;

        } else {

            $gajiHarian = (float) ($request->gaji_harian ?? 0);
        }

        UserSalary::updateOrCreate(
            ['user_id' => $user->id],
            [

                'gaji_pokok'  => $gajiPokok,
                'gaji_harian' => round($gajiHarian, 2),

                'gaji_harian_mode'     => $mode,
                'auto_generate_harian' => $mode !== 'manual',

                'tunjangan_umum'      => (float) ($request->tunjangan_umum ?? 0),
                'tunjangan_transport' => (float) ($request->tunjangan_transport ?? 0),
                'tunjangan_thr'       => (float) ($request->tunjangan_thr ?? 0),
                'tunjangan_kesehatan' => (float) ($request->tunjangan_kesehatan ?? 0),

                'lembur_per_jam' => (float) ($request->lembur_per_jam ?? 0),

                'include_tunjangan' => $request->boolean('include_tunjangan'),
                'aktif'             => $request->boolean('aktif'),

                'training_enabled'         => $trainingEnabled,
                'training_start_date'      => $trainingEnabled
                    ? $request->training_start_date
                    : null,
                'training_duration_days'   => $trainingEnabled
                    ? (int) ($request->training_duration_days ?? 0)
                    : 0,
                'training_deduction_type'  => $trainingEnabled
                    ? ($request->training_deduction_type ?? 'percentage')
                    : 'percentage',
                'training_deduction_value' => $trainingEnabled
                    ? (float) ($request->training_deduction_value ?? 0)
                    : 0,
            ]
        );

        return redirect()
            ->route('admin.gaji')
            ->with('success', 'Master gaji berhasil disimpan.');
    }
}
