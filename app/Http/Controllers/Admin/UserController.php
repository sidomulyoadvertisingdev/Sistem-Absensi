<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PayrollService;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UserController extends Controller
{
    /*
    |----------------------------------------------------------------------
    | KARYAWAN CRUD
    |----------------------------------------------------------------------
    */

    public function index(Request $request)
    {
        $search = $request->query('search');

        $users = User::where('role', User::ROLE_KARYAWAN)
            ->when($search, function ($q) use ($search) {
                $q->where(function ($qq) use ($search) {
                    $qq->where('name', 'like', "%{$search}%")
                       ->orWhere('nik', 'like', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->get();

        return view('admin.karyawan.index', compact('users', 'search'));
    }

    public function create()
    {
        return view('admin.karyawan.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'       => 'required|string|max:255',
            'nik'        => 'required|string|max:30|unique:users,nik',
            'email'      => 'required|email|unique:users,email',
            'phone'      => 'required|string|max:20',
            'address'    => 'required|string',
            'jabatan'    => 'required|string|max:100',
            'penempatan' => 'required|string|max:100',
            'erp_outlet_id'        => 'nullable|integer|min:1',
            'can_close_production' => 'nullable|boolean',
            'password'   => 'required|string|min:6',
        ]);

        User::create([
            'name'       => $validated['name'],
            'nik'        => $validated['nik'],
            'email'      => $validated['email'],
            'phone'      => $validated['phone'],
            'address'    => $validated['address'],
            'jabatan'    => $validated['jabatan'],
            'penempatan' => $validated['penempatan'],
            'erp_outlet_id'        => filled($validated['erp_outlet_id'] ?? null) ? $validated['erp_outlet_id'] : null,
            'can_close_production' => $request->boolean('can_close_production'),
            'role'       => User::ROLE_KARYAWAN,
            'password'   => Hash::make($validated['password']),
        ]);

        return redirect()
            ->route('admin.karyawan.index')
            ->with('success', 'Karyawan berhasil ditambahkan');
    }

    public function edit($id)
    {
        $user = User::where('role', User::ROLE_KARYAWAN)->findOrFail($id);
        return view('admin.karyawan.edit', compact('user'));
    }

    public function update(Request $request, $id)
    {
        $user = User::where('role', User::ROLE_KARYAWAN)->findOrFail($id);

        $validated = $request->validate([
            'name'       => 'required|string|max:255',
            'nik'        => 'required|string|max:30|unique:users,nik,' . $user->id,
            'email'      => 'required|email|unique:users,email,' . $user->id,
            'phone'      => 'required|string|max:20',
            'address'    => 'required|string',
            'jabatan'    => 'required|string|max:100',
            'penempatan' => 'required|string|max:100',
            'erp_outlet_id'        => 'nullable|integer|min:1',
            'can_close_production' => 'nullable|boolean',
            'password'   => 'nullable|string|min:6',
        ]);

        $data = collect($validated)->except('password')->toArray();
        $data['erp_outlet_id'] = filled($validated['erp_outlet_id'] ?? null) ? $validated['erp_outlet_id'] : null;
        $data['can_close_production'] = $request->boolean('can_close_production');

        if (!empty($validated['password'])) {
            $data['password'] = Hash::make($validated['password']);
        }

        $user->update($data);

        return redirect()
            ->route('admin.karyawan.index')
            ->with('success', 'Data karyawan berhasil diperbarui');
    }

    public function endEmployment(Request $request, int $id, PayrollService $payroll)
    {
        $today = now(config('app.attendance_timezone'))->toDateString();
        $data = $request->validate([
            'employment_ended_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'employment_end_reason' => ['required', 'in:resign,diberhentikan'],
        ]);

        $ended = DB::transaction(function () use ($id, $data, $payroll) {
            $user = User::where('role', User::ROLE_KARYAWAN)->lockForUpdate()->findOrFail($id);
            if ($user->employmentEnded()) {
                return false;
            }

            $user->forceFill($data)->setRememberToken(null);
            $user->save();
            $user->tokens()->delete();
            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))->table(config('session.table'))
                    ->where('user_id', $user->id)->delete();
            }

            $payroll->finalizeEmployment($user);

            return true;
        });

        return redirect()->route('admin.karyawan.index')->with(
            $ended ? 'success' : 'warning',
            $ended ? 'Masa kerja diakhiri dan akses karyawan dinonaktifkan.' : 'Masa kerja karyawan sudah diakhiri.'
        );
    }

    /*
    |----------------------------------------------------------------------
    | EXPORT CSV
    |----------------------------------------------------------------------
    */

    public function exportCsv(): StreamedResponse
    {
        $filename = 'data-karyawan-' . now()->format('Ymd_His') . '.csv';

        return response()->stream(function () {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, [
                'Nama',
                'NIK',
                'Email',
                'No HP',
                'Alamat',
                'Jabatan',
                'Penempatan',
            ]);

            User::where('role', User::ROLE_KARYAWAN)
                ->orderBy('name')
                ->chunk(500, function ($users) use ($handle) {
                    foreach ($users as $user) {
                        fputcsv($handle, [
                            $user->name,
                            $user->nik,
                            $user->email,
                            $user->phone,
                            $user->address,
                            $user->jabatan,
                            $user->penempatan,
                        ]);
                    }
                });

            fclose($handle);
        }, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename={$filename}",
        ]);
    }

    /*
    |----------------------------------------------------------------------
    | 🔥 IMPORT CSV (FIX EXCEL SCIENTIFIC NOTATION)
    |----------------------------------------------------------------------
    */

    public function importCsv(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt',
        ]);

        $file = fopen($request->file('file')->getRealPath(), 'r');

        // skip header
        fgetcsv($file);

        while (($row = fgetcsv($file)) !== false) {

            if (count($row) < 7) {
                continue;
            }

            $email = trim($row[2]);
            if (!$email) {
                continue;
            }

            // 🔥 FIX NIK DARI EXCEL (3.32202E+15 → 3322020000000000)
            $nikRaw = trim($row[1]);
            $nik = is_numeric($nikRaw)
                ? number_format($nikRaw, 0, '', '')
                : $nikRaw;

            User::updateOrCreate(
                ['email' => $email],
                [
                    'name'       => trim($row[0]),
                    'nik'        => $nik,
                    'phone'      => trim($row[3]),
                    'address'    => trim($row[4]),
                    'jabatan'    => trim($row[5]),
                    'penempatan' => trim($row[6]),
                    'role'       => User::ROLE_KARYAWAN,
                    'password'   => Hash::make('password123'),
                ]
            );
        }

        fclose($file);

        return redirect()
            ->route('admin.karyawan.index')
            ->with('success', 'Import CSV berhasil');
    }

    /*
    |----------------------------------------------------------------------
    | ROLE MANAGEMENT
    |----------------------------------------------------------------------
    */

    public function allUsers()
    {
        $users = User::orderBy('created_at', 'desc')->get();
        return view('admin.users.index', compact('users'));
    }

    public function promoteToKaryawan(User $user)
    {
        if ($user->isAdmin()) {
            return back()->with('warning', 'Admin tidak bisa diubah');
        }

        if ($user->isKaryawan()) {
            return back()->with('warning', 'User sudah menjadi karyawan');
        }

        $user->update(['role' => User::ROLE_KARYAWAN]);

        return back()->with('success', 'User berhasil dipromosikan menjadi Karyawan');
    }

    public function demoteToUser(User $user)
    {
        if ($user->employmentEnded()) {
            return back()->with('warning', 'Riwayat karyawan yang sudah keluar tetap disimpan.');
        }

        if ($user->isAdmin()) {
            return back()->with('error', 'Admin tidak bisa diturunkan');
        }

        if ($user->isUser()) {
            return back()->with('warning', 'User sudah user biasa');
        }

        $user->update([
            'role'       => User::ROLE_USER,
            'nik'        => null,
            'jabatan'    => null,
            'penempatan' => null,
        ]);

        return back()->with('success', 'Karyawan berhasil diturunkan menjadi User');
    }
}
