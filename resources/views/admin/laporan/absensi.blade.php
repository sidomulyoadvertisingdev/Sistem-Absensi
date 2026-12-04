@extends('layouts.app')

@section('title', 'Log Karyawan')

@section('content')
<div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
        <h4 class="mb-2">Log Karyawan</h4>
        <div class="d-flex flex-wrap">
            @include('admin.laporan.export-options', [
                'name' => 'admin.laporan.keuangan.export',
                'label' => 'Log Keuangan',
                'filters' => [
                    'bulan' => $bulan, 'tahun' => $tahun, 'penempatan' => $penempatanFilter,
                    'karyawan' => $karyawan?->id,
                ],
            ])
            <a class="btn btn-outline-secondary mb-2" href="{{ route('admin.laporan', [
                'bulan' => $bulan,
                'tahun' => $tahun,
                'penempatan' => $penempatanFilter,
            ]) }}">
                <i class="fas fa-arrow-left mr-1" aria-hidden="true"></i> Kembali ke Laporan Gaji
            </a>
        </div>
    </div>

    @if (!$karyawan)
        <form method="GET" action="{{ route('admin.laporan.absensi') }}" class="form-row align-items-end mb-3">
            <div class="form-group col-sm-6 col-lg-2">
                <label for="bulan">Bulan</label>
                <select id="bulan" name="bulan" class="form-control">
                    @for ($i = 1; $i <= 12; $i++)
                        <option value="{{ $i }}" @selected($bulan === $i)>
                            {{ $periode->copy()->month($i)->translatedFormat('F') }}
                        </option>
                    @endfor
                </select>
            </div>
            <div class="form-group col-sm-6 col-lg-2">
                <label for="tahun">Tahun</label>
                <input id="tahun" name="tahun" type="number" min="1900" max="9999" value="{{ $tahun }}" class="form-control" required>
            </div>
            <div class="form-group col-sm-6 col-lg-3">
                <label for="penempatan">Penempatan</label>
                <select id="penempatan" name="penempatan" class="form-control">
                    <option value="">Semua penempatan</option>
                    @foreach ($penempatanList as $tempat)
                        <option value="{{ $tempat }}" @selected($penempatanFilter === $tempat)>{{ $tempat }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group col-sm-6 col-lg-3">
                <label for="karyawan">Karyawan</label>
                <select id="karyawan" name="karyawan" class="form-control">
                    <option value="">Pilih karyawan</option>
                    @foreach ($karyawanList as $person)
                        <option value="{{ $person->id }}">
                            {{ $person->name }}{{ $person->penempatan ? ' · '.$person->penempatan : '' }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="form-group col-lg-2">
                <button type="submit" class="btn btn-primary btn-block">Tampilkan</button>
            </div>
            @if ($errors->any())
                <p class="text-danger col-12 mb-0" role="alert">{{ $errors->first() }}</p>
            @endif
        </form>

        <div class="alert alert-light border">
            {{ $karyawanList->isEmpty() ? 'Tidak ada karyawan di penempatan ini.' : 'Pilih karyawan untuk melihat log pada periode ini.' }}
        </div>
    @else
        <div class="card">
            <div class="card-header">
                <h5 class="mb-1">{{ $karyawan->name }}</h5>
                <div class="text-muted small">{{ $periode->translatedFormat('F Y') }} · {{ $karyawan->penempatan ?: 'Tanpa penempatan' }}</div>
                @if($karyawan->employmentEnded())
                    <div class="text-muted small">Terakhir kerja {{ $karyawan->employment_ended_on->format('d-m-Y') }}</div>
                @endif
                <dl class="d-flex flex-wrap mb-0 mt-3 small">
                    <div class="mr-4 mb-1">
                        <dt>Hadir di rekap</dt>
                        <dd class="mb-0">{{ $hariHadir }} hari</dd>
                    </div>
                    <div class="mr-4 mb-1">
                        <dt>Terlambat di rekap</dt>
                        <dd class="mb-0">{{ $hariTelat }} hari</dd>
                    </div>
                    <div class="mb-1">
                        <dt>Menit telat di rekap</dt>
                        <dd class="mb-0">{{ $menitTelat }} menit</dd>
                    </div>
                </dl>
            </div>
            <div class="card-body table-responsive p-0">
                <h6 class="px-3 pt-3">Absensi dan Keterlambatan</h6>
                <table class="table table-sm table-bordered mb-0">
                    <thead class="thead-light">
                        <tr>
                            <th scope="col">Tanggal</th>
                            <th scope="col">Jadwal tercatat</th>
                            <th scope="col">Masuk</th>
                            <th scope="col">Istirahat</th>
                            <th scope="col">Pulang</th>
                            <th scope="col">Status</th>
                            <th scope="col" class="text-right">Telat (menit)</th>
                            <th scope="col" class="text-right">Pulang awal (menit)</th>
                            <th scope="col">Catatan</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($absensis as $record)
                            @php
                                $jadwal = $record->jadwal_snapshot;
                                $tanggal = $record->tanggal->toDateString();
                                $dihitungHadir = in_array($record->status, ['hadir', 'terlambat'], true);
                            @endphp
                            <tr>
                                <td class="text-nowrap">{{ $record->tanggal->translatedFormat('d M Y') }}</td>
                                <td class="text-nowrap">
                                    @if ($jadwal === null)
                                        <span class="text-muted">Belum tersimpan</span>
                                    @elseif (empty($jadwal['jam_masuk']) && empty($jadwal['jam_pulang']))
                                        <span class="text-muted">Tanpa jadwal aktif</span>
                                    @else
                                        {{ $jadwal['jam_masuk'] ?? '–' }} – {{ $jadwal['jam_pulang'] ?? '–' }}
                                        @if (!empty($jadwal['toleransi_masuk']))
                                            <div class="small text-muted">Toleransi masuk {{ $jadwal['toleransi_masuk'] }} menit</div>
                                        @endif
                                    @endif
                                </td>
                                <td class="text-nowrap">{{ $record->jam_masuk ?: '–' }}</td>
                                <td class="text-nowrap">
                                    @if ($record->istirahat_mulai || $record->istirahat_selesai)
                                        {{ $record->istirahat_mulai ?: '–' }} – {{ $record->istirahat_selesai ?: '–' }}
                                    @else
                                        –
                                    @endif
                                </td>
                                <td class="text-nowrap">{{ $record->jam_pulang ?: '–' }}</td>
                                <td>{{ ucfirst($record->status) }}</td>
                                <td class="text-right">{{ $record->menit_terlambat ?? '–' }}</td>
                                <td class="text-right">{{ $record->menit_pulang_awal ?? '–' }}</td>
                                <td>
                                    @if ($dihitungHadir && (!$record->jam_masuk || !$record->jam_pulang))
                                        <span class="badge badge-warning">Jam absen belum lengkap</span>
                                    @endif
                                    @if ($recordsPerDate[$tanggal] > 1)
                                        <span class="badge badge-warning">Lebih dari satu catatan</span>
                                    @endif
                                    @if ($dihitungHadir && (($record->status === 'terlambat') !== ((int) $record->menit_terlambat > 0)))
                                        <span class="badge badge-warning">Status dan menit telat berbeda</span>
                                    @endif
                                    @if ($record->locked)
                                        <span class="badge badge-secondary">Terkunci</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="text-center text-muted py-3">Belum ada catatan absensi pada periode ini.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        @include('admin.laporan.log-lembur-produksi')
    @endif
</div>
@endsection
