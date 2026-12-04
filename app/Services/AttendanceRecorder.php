<?php

namespace App\Services;

use App\Models\Absensi;
use App\Models\AttendanceLocation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;

class AttendanceRecorder
{
    /**
     * Normalisasi input jam (anti duplikasi tanggal, samakan pemisah waktu).
     */
    public function normalizeJamInput(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $jamInput = trim((string) $value);

        if ($jamInput === '') {
            return null;
        }

        // normalisasi input jam: hapus duplikasi tanggal dan samakan pemisah waktu
        $jamNormalized = preg_replace(
            '/^(\d{4}-\d{2}-\d{2})\s+\1\s+/',
            '$1 ',
            str_replace('.', ':', $jamInput)
        );

        try {
            return Carbon::parse($jamNormalized)->format('H:i:s');
        } catch (\Exception $e) {
            // fallback: ambil bagian jam saja bila string mengandung tanggal ganda/format tidak umum
            if (preg_match('/\b(\d{2}:\d{2}(?::\d{2})?)\b/', $jamNormalized, $matches)) {
                $format = strlen($matches[1]) === 5 ? 'H:i' : 'H:i:s';
                return Carbon::createFromFormat($format, $matches[1])->format('H:i:s');
            }
        }

        return null;
    }

    /**
     * Tentukan tanggal absen yang "aktif" untuk sebuah aksi pada suatu waktu.
     *
     * Kasus khusus shift lintas-tengah-malam (mis. masuk 14:00 pulang 00:00 —
     * ditandai jam_pulang <= jam_masuk). Setelah tengah malam, aksi pulang /
     * istirahat di dini hari masih tercatat ke tanggal shift dimulai (kemarin),
     * bukan membuat record baru tanggal hari itu. Jendela berlaku sampai
     * jam_pulang efektif (hari berikutnya) + 3 jam, dan hanya bila shift
     * kemarin benar-benar berjalan (sudah jam_masuk & belum jam_pulang).
     *
     * @return string tanggal Y-m-d tempat record absen disimpan.
     */
    public function resolveAbsensiDate(User $user, Carbon $now, string $aksi): string
    {
        $today = $now->copy()->toDateString();

        if (in_array($aksi, ['pulang', 'istirahat_mulai', 'istirahat_selesai'], true)) {
            $kemarin = $now->copy()->subDay()->toDateString();
            $absensiKemarin = Absensi::where('user_id', $user->id)
                ->whereDate('tanggal', $kemarin)
                ->first();

            if ($absensiKemarin?->jam_masuk && !$absensiKemarin->jam_pulang) {
                $jadwal = $this->scheduleFor($user, $kemarin, $absensiKemarin);
                if ($this->isOvernightShift($jadwal)) {
                    $batasAkhir = Carbon::parse($kemarin . ' ' . $jadwal['jam_pulang'], $now->getTimezone())
                        ->addDay()
                        ->addHours(3);

                    if ($now->lessThan($batasAkhir)) {
                        return $kemarin;
                    }
                }
            }
        }

        return $today;
    }

    /**
     * Mencatat satu aksi absensi untuk user pada tanggal tertentu.
     *
     * @param  User            $user        Karyawan yang diabsen.
     * @param  string          $tanggal     Tanggal (Y-m-d).
     * @param  string          $aksi        masuk|istirahat_mulai|istirahat_selesai|pulang.
     * @param  string|null     $jam        Waktu aksi (bisa berupa time saja atau datetime).
     * @param  UploadedFile|null $foto      Foto opsional.
     * @param  bool            $requireFoto true untuk endpoint mobile, false untuk integrasi.
     * @param  float|null      $latitude    Koordinat GPS aplikasi (untuk geofence).
     * @param  float|null      $longitude   Koordinat GPS aplikasi (untuk geofence).
     * @param  bool            $enforceGeofence true untuk endpoint mobile karyawan.
     * @return Absensi
     *
     * @throws \Illuminate\Validation\ValidationException
     * @throws \Illuminate\Http\Exceptions\HttpResponseException
     */
    public function record(
        User $user,
        string $tanggal,
        string $aksi,
        ?string $jam,
        ?UploadedFile $foto = null,
        bool $requireFoto = true,
        ?float $latitude = null,
        ?float $longitude = null,
        bool $enforceGeofence = false,
        ?float $accuracy = null
    ): Absensi {
        if ($user->employment_ended_on?->lt(Carbon::parse($tanggal)->startOfDay())) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'tanggal' => 'Tanggal absensi melewati tanggal terakhir kerja karyawan.',
            ]);
        }

        $jamNormalized = $this->normalizeJamInput($jam);

        if (!$jamNormalized) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'jam' => 'Format jam tidak valid',
            ]);
        }

        // ============================================================
        // GEOFENCE — absensi hanya boleh dari dalam radius lokasi
        // yang sudah ditentukan admin (khusus aplikasi karyawan).
        // ============================================================
        $matchedLocation = $enforceGeofence
            ? $this->resolveGeofenceLocation($user, $latitude, $longitude, $accuracy)
            : null;

        $absensi = Absensi::findOrNewForDate($user->id, $tanggal);

        if ($absensi->locked) {
            abort(423, 'Absensi pada tanggal tersebut sudah ditutup dan tidak bisa diubah.');
        }

        $fotoWajib = ['masuk', 'istirahat_mulai', 'istirahat_selesai', 'pulang'];

        if (in_array($aksi, $fotoWajib, true)) {
            if ($requireFoto && $foto === null && empty($absensi->foto)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'foto' => 'Foto wajib untuk aksi ini',
                ]);
            }

            if ($foto !== null) {
                validator(['foto' => $foto], [
                    'foto' => 'image|mimes:jpg,jpeg,png|max:2048',
                ])->validate();

                $absensi->foto = $foto->store('absensi', 'public');
            }
        }

        match ($aksi) {
            'masuk' => $absensi->jam_masuk = $jamNormalized,
            'istirahat_mulai' => $absensi->istirahat_mulai = $jamNormalized,
            'istirahat_selesai' => $absensi->istirahat_selesai = $jamNormalized,
            'pulang' => $absensi->jam_pulang = $jamNormalized,
        };

        if ($matchedLocation) {
            $absensi->attendance_location_id = $matchedLocation->id;

            if ($aksi === 'masuk') {
                $absensi->lat_masuk = $latitude;
                $absensi->lng_masuk = $longitude;
            } elseif ($aksi === 'pulang') {
                $absensi->lat_pulang = $latitude;
                $absensi->lng_pulang = $longitude;
            }
        }

        $this->applySchedule($user, $absensi);
        $absensi->save();

        return $absensi;
    }

    /**
     * Use the schedule captured for this attendance whenever it is available.
     *
     * @return array{jam_masuk: ?string, jam_pulang: ?string, toleransi_masuk: int}
     */
    public function scheduleFor(User $user, string $tanggal, ?Absensi $absensi = null): array
    {
        if ($absensi?->jadwal_snapshot !== null) {
            return $absensi->jadwal_snapshot;
        }

        $jadwal = $user->resolveWorkSchedule($tanggal);

        return [
            'jam_masuk' => $this->normalizeJamInput($jadwal?->jam_masuk),
            'jam_pulang' => $this->normalizeJamInput($jadwal?->jam_pulang),
            'toleransi_masuk' => (int) ($jadwal?->toleransi_masuk ?? 0),
        ];
    }

    public function applySchedule(User $user, Absensi $absensi): void
    {
        $tanggal = $absensi->tanggal->toDateString();
        $jadwal = $this->scheduleFor($user, $tanggal, $absensi);
        $absensi->jadwal_snapshot = $jadwal;

        $jamMasuk = $this->normalizeJamInput($absensi->jam_masuk);
        $jamPulang = $this->normalizeJamInput($absensi->jam_pulang);
        $at = fn (string $jam) => Carbon::parse($tanggal . ' ' . $jam, config('app.attendance_timezone'));
        $menitTerlambat = 0;
        $menitPulangAwal = null;

        if ($jamMasuk && $jadwal['jam_masuk']) {
            // Compare at the same minute precision shown in the attendance UI.
            $batasMasuk = $at($jadwal['jam_masuk'])->startOfMinute()->addMinutes($jadwal['toleransi_masuk']);
            $menitTerlambat = max(0, (int) $batasMasuk->diffInMinutes($at($jamMasuk)->startOfMinute()));
        }

        if ($jamPulang && $jadwal['jam_pulang']) {
            $pulang = $at($jamPulang)->startOfMinute();
            $batasPulang = $at($jadwal['jam_pulang'])->startOfMinute();

            if ($this->isOvernightShift($jadwal)) {
                $batasPulang->addDay();
                if ($jamPulang < ($jamMasuk ?? $jadwal['jam_masuk'])) {
                    $pulang->addDay();
                }
            }

            $menitPulangAwal = max(0, (int) $pulang->diffInMinutes($batasPulang));
        }

        $absensi->menit_terlambat = $menitTerlambat;
        $absensi->menit_pulang_awal = $menitPulangAwal;
        $absensi->terlambat = $menitTerlambat > 0;
        $absensi->status = $absensi->terlambat ? 'terlambat' : 'hadir';
    }

    private function isOvernightShift(array $jadwal): bool
    {
        return $jadwal['jam_masuk'] !== null
            && $jadwal['jam_pulang'] !== null
            && $jadwal['jam_pulang'] <= $jadwal['jam_masuk'];
    }

    /**
     * Pastikan koordinat GPS berada dalam radius salah satu lokasi
     * absensi yang di-assign ke user. Melempar ValidationException
     * bila GPS kosong, user belum punya lokasi, atau di luar radius.
     */
    private function resolveGeofenceLocation(
        User $user,
        ?float $latitude,
        ?float $longitude,
        ?float $accuracy = null
    ): AttendanceLocation {
        if ($latitude === null || $longitude === null) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'lokasi' => 'Lokasi GPS tidak terbaca. Aktifkan izin lokasi di HP lalu coba lagi.',
            ]);
        }

        $locations = $user->attendanceLocations()
            ->where('aktif', true)
            ->get();

        if ($locations->isEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'lokasi' => 'Anda belum ditugaskan ke lokasi absensi manapun. Hubungi admin.',
            ]);
        }

        /** @var AttendanceLocation|null $nearest */
        $nearest = null;
        $nearestDistance = null;

        foreach ($locations as $location) {
            $distance = $location->distanceFrom($latitude, $longitude);

            if ($nearestDistance === null || $distance < $nearestDistance) {
                $nearestDistance = $distance;
                $nearest = $location;
            }
        }

        // Toleransi akurasi GPS (maks 50 m) supaya pembacaan GPS yang kurang
        // presisi — umum di perangkat desktop / dalam ruangan — tidak menolak
        // karyawan yang benar-benar berada di lokasi.
        $accuracyAllowance = 0.0;
        if ($accuracy !== null && $accuracy > 0) {
            $accuracyAllowance = min($accuracy, 50);
        }

        if ($nearestDistance > $nearest->radius + $accuracyAllowance) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'lokasi' => sprintf(
                    'Anda berada %s m dari lokasi "%s". Absensi hanya bisa dalam radius %d m.',
                    number_format($nearestDistance, 0, ',', '.'),
                    $nearest->nama,
                    $nearest->radius
                ),
            ]);
        }

        return $nearest;
    }
}
