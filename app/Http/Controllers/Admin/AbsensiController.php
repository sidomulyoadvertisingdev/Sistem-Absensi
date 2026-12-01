<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Absensi;
use App\Models\User;
use App\Services\AttendanceRecorder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AbsensiController extends Controller
{
    public function index()
    {
        $data = Absensi::with('user')
            ->orderBy('tanggal', 'desc')
            ->orderBy('id', 'desc')
            ->paginate(20);

        return view('admin.absensi.index', compact('data'));
    }

    public function exportReportCsv(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, [
                'Nama Karyawan',
                'Tanggal',
                'Jam Masuk',
                'Mulai Istirahat',
                'Selesai Istirahat',
                'Jam Pulang',
                'Status Keterlambatan',
            ], escape: '');

            $rows = Absensi::join('users', 'users.id', '=', 'absensis.user_id')
                ->where('users.role', User::ROLE_KARYAWAN)
                ->select([
                    'absensis.id',
                    'absensis.tanggal',
                    'absensis.jam_masuk',
                    'absensis.istirahat_mulai',
                    'absensis.istirahat_selesai',
                    'absensis.jam_pulang',
                    'absensis.status',
                    'absensis.terlambat',
                    'users.name as nama',
                ])
                ->lazyByIdDesc(1000, 'absensis.id', 'id');

            foreach ($rows as $absen) {
                $nama = $absen->nama;
                // Cegah nama dibaca sebagai formula saat CSV dibuka di spreadsheet.
                if (preg_match('/^\s*[=+@-]|^[\t\r\n]/', $nama)) {
                    $nama = "'" . $nama;
                }

                $status = match (true) {
                    $absen->terlambat || $absen->status === 'terlambat' => 'Terlambat',
                    filled($absen->jam_masuk) => 'Tidak Terlambat',
                    default => '',
                };

                fputcsv($handle, [
                    $nama,
                    $absen->tanggal->toDateString(),
                    $absen->jam_masuk,
                    $absen->istirahat_mulai,
                    $absen->istirahat_selesai,
                    $absen->jam_pulang,
                    $status,
                ], escape: '');
            }

            fclose($handle);
        }, 'laporan-absensi-' . now()->format('Y-m-d') . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function create()
    {
        $users = User::orderBy('name')->get();
        return view('admin.absensi.create', compact('users'));
    }

    /**
     * =================================================
     * HAPUS ABSENSI + FILE FOTO
     * =================================================
     */
    public function destroy(Absensi $absensi)
    {
        if ($absensi->foto && \Illuminate\Support\Facades\Storage::disk('public')->exists($absensi->foto)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($absensi->foto);
        }

        $absensi->delete();

        return redirect()
            ->route('admin.absensi')
            ->with('success', 'Data absensi berhasil dihapus');
    }

    /**
     * =================================================
     * INPUT ABSENSI MANUAL — SYNC TELAT JADWAL
     * =================================================
     */
    public function store(Request $request, AttendanceRecorder $recorder)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'tanggal' => 'required|date',
            'aksi'    => 'required|in:masuk,istirahat_mulai,istirahat_selesai,pulang',
            'jam'     => 'required|date_format:H:i',
            'foto'    => 'nullable|image|max:2048',
        ]);

        $user = User::findOrFail($request->user_id);

        // Shift lintas-tengah-malam (mis. masuk 14:00 pulang 00:00): pulang /
        // istirahat di dini hari tetap menempel ke tanggal awal shift, bukan
        // membuat record baru tanggal yang dipilih admin (pola aplikasi mobile).
        $tanggal = $recorder->resolveAbsensiDate(
            $user,
            Carbon::createFromFormat('!Y-m-d H:i', $request->tanggal . ' ' . $request->jam, config('app.attendance_timezone')),
            $request->aksi
        );

        $absensi = Absensi::findOrNewForDate($user->id, $tanggal);

        if ($request->hasFile('foto')) {
            $absensi->foto = $request->file('foto')->store('absensi', 'public');
        }

        $field = match ($request->aksi) {
            'masuk' => 'jam_masuk',
            'pulang' => 'jam_pulang',
            default => $request->aksi,
        };
        $absensi->$field = $request->jam;
        $recorder->applySchedule($user, $absensi);
        $absensi->save();

        return redirect()
            ->route('admin.absensi')
            ->with('success', 'Absensi berhasil diperbarui');
    }

    /**
     * =================================================
     * IMPORT CSV
     * =================================================
     */
    public function importCsv(Request $request, AttendanceRecorder $recorder)
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt',
        ]);

        $file = fopen($request->file('file')->getRealPath(), 'r');
        fgetcsv($file);

        DB::beginTransaction();

        $berhasil = 0;
        $gagal = 0;

        try {
            while (($row = fgetcsv($file)) !== false) {

                if (count($row) < 2) {
                    $gagal++;
                    continue;
                }

                try {
                    $tanggal = Carbon::parse(trim($row[0]))->format('Y-m-d');
                } catch (\Exception $e) {
                    $gagal++;
                    continue;
                }

                $nama = trim(preg_replace('/\s+/', ' ', $row[1]));

                $jamMasuk = $row[2] ?? null;
                $istirahatMulai = $row[3] ?? null;
                $istirahatSelesai = $row[4] ?? null;
                $jamPulang = $row[5] ?? null;

                $user = User::where('role', User::ROLE_KARYAWAN)
                    ->where('name', 'LIKE', $nama)
                    ->first();

                if (!$user) {
                    $gagal++;
                    continue;
                }

                $absensi = Absensi::findOrNewForDate($user->id, $tanggal);
                $absensi->fill([
                    'jam_masuk' => $jamMasuk,
                    'istirahat_mulai' => $istirahatMulai,
                    'istirahat_selesai' => $istirahatSelesai,
                    'jam_pulang' => $jamPulang,
                    'locked' => false,
                ]);
                $recorder->applySchedule($user, $absensi);
                $absensi->save();

                $berhasil++;
            }

            fclose($file);

            if ($berhasil === 0) {
                DB::rollBack();
                return back()->with('error', 'Import gagal: data tidak cocok.');
            }

            DB::commit();

            return redirect()
                ->route('admin.absensi')
                ->with('success', "Import berhasil: {$berhasil}, dilewati: {$gagal}");

        } catch (\Throwable $e) {
            DB::rollBack();
            return back()->with('error', 'Import gagal: '.$e->getMessage());
        }
    }

    /**
     * =================================================
     * TEMPLATE CSV
     * =================================================
     */
    public function exportTemplateCsv(): StreamedResponse
    {
        $filename = 'template-absensi.csv';

        return response()->stream(function () {

            $handle = fopen('php://output', 'w');

            fputcsv($handle, [
                'tanggal',
                'nama',
                'jam_masuk',
                'istirahat_mulai',
                'istirahat_selesai',
                'jam_pulang',
            ]);

            fputcsv($handle, [
                '2026-01-27',
                'Albiatun',
                '08:10',
                '12:00',
                '13:00',
                '17:00',
            ]);

            fclose($handle);

        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename={$filename}",
        ]);
    }
}
