<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use App\Models\Absensi;
use App\Models\User;
use App\Services\AttendanceRecorder;
use App\Services\ReportDownload;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AbsensiController extends Controller
{
    public function index(Request $request)
    {
        $periode = $this->reportMonth($request);
        $data = $this->attendanceInMonth($this->employeeAttendance(), $periode)
            ->select('absensis.*')
            ->with('user')
            ->orderByDesc('absensis.tanggal')
            ->orderByDesc('absensis.id')
            ->paginate(20)
            ->appends(['periode' => $periode->format('Y-m')]);

        $hasExportRows = $data->total() > 0;

        return view('admin.absensi.index', compact('data', 'periode', 'hasExportRows'));
    }

    public function exportReport(Request $request, string $format, ReportDownload $download): StreamedResponse
    {
        $periode = $this->reportMonth($request);

        $rows = $this->attendanceInMonth($this->employeeAttendance(), $periode)
            ->orderByDesc('absensis.tanggal')
            ->orderByDesc('absensis.id')
            ->select([
                'absensis.tanggal', 'absensis.jam_masuk', 'absensis.istirahat_mulai',
                'absensis.istirahat_selesai', 'absensis.jam_pulang',
                'absensis.status', 'absensis.terlambat', 'users.name as nama',
            ])
            ->cursor()
            ->map(fn (Absensi $record) => [
                $record->nama, $record->tanggal->toDateString(), $record->jam_masuk,
                $record->istirahat_mulai, $record->istirahat_selesai, $record->jam_pulang,
                match (true) {
                    $record->terlambat || $record->status === 'terlambat' => 'Terlambat',
                    filled($record->jam_masuk) => 'Tidak Terlambat',
                    default => null,
                },
            ]);

        return $download->make(
            $format,
            'laporan-absensi-'.$periode->format('Y-m'),
            'Laporan Absensi',
            $periode->locale('id')->translatedFormat('F Y').' | Semua karyawan',
            ['Absensi' => [
                'columns' => [
                    'Nama Karyawan' => 30, 'Tanggal' => 15, 'Jam Masuk' => 14,
                    'Mulai Istirahat' => 17, 'Selesai Istirahat' => 18,
                    'Jam Pulang' => 14, 'Status Keterlambatan' => 25,
                ],
                'rows' => $rows,
            ]],
        );
    }

    private function reportMonth(Request $request): Carbon
    {
        $filter = $request->validate(
            ['periode' => ['sometimes', 'required', 'date_format:Y-m']],
            ['periode.required' => 'Pilih bulan laporan.', 'periode.date_format' => 'Masukkan bulan dan tahun yang valid.'],
        );

        if (isset($filter['periode'])) {
            return Carbon::createFromFormat('!Y-m', $filter['periode']);
        }

        $today = now(config('app.attendance_timezone'));
        $latest = $this->employeeAttendance()
            ->where('absensis.tanggal', '<', $today->copy()->addDay()->toDateString())
            ->max('absensis.tanggal');

        return $latest ? Carbon::parse($latest)->startOfMonth() : $today->startOfMonth();
    }

    private function employeeAttendance(): Builder
    {
        return Absensi::join('users', 'users.id', '=', 'absensis.user_id')
            ->where('users.role', User::ROLE_KARYAWAN);
    }

    private function attendanceInMonth(Builder $query, Carbon $periode): Builder
    {
        return $query->where('absensis.tanggal', '>=', $periode->toDateString())
            ->where('absensis.tanggal', '<', $periode->copy()->addMonth()->toDateString());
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

        if ($user->employment_ended_on?->lt(Carbon::parse($tanggal)->startOfDay())) {
            return back()->withInput()->withErrors(['tanggal' => 'Tanggal absensi melewati tanggal terakhir kerja karyawan.']);
        }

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

                if (!$user || $user->employment_ended_on?->lt(Carbon::parse($tanggal)->startOfDay())) {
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
