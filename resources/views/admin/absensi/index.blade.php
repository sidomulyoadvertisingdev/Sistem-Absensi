@extends('layouts.app')

@section('title','Daftar Absensi')

@section('content')
<div class="container-fluid">

    {{-- HEADER --}}
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        <h1 class="mb-0">Daftar Absensi</h1>

        <div class="d-flex flex-wrap align-items-start gap-2">
            {{-- INPUT ABSENSI --}}
            <a href="{{ route('admin.absensi.create') }}" class="btn btn-primary">
                <i class="fas fa-plus"></i> Input Absensi
            </a>

            {{-- 🔥 DOWNLOAD TEMPLATE CSV --}}
            <a href="{{ route('admin.absensi.template.csv') }}"
               class="btn btn-success">
                <i class="fas fa-file-csv"></i> Template CSV
            </a>

            {{-- 🔥 IMPORT ABSENSI CSV --}}
            <button type="button"
                    class="btn btn-info"
                    data-toggle="modal"
                    data-target="#importAbsensiModal">
                <i class="fas fa-file-upload"></i> Import CSV
            </button>

            {{-- INPUT LEMBUR --}}
            <a href="{{ route('admin.lembur.create') }}" class="btn btn-warning">
                <i class="fas fa-clock"></i> Input Lembur
            </a>
        </div>
    </div>

    {{-- ALERT --}}
    @if(session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif

    @if(session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    <div class="card">
        <div class="card-body py-3">
            <form method="GET" action="{{ route('admin.absensi.export', ['format' => 'xlsx']) }}">
                <label for="periode-ekspor" class="mb-2">Bulan Laporan Absensi</label>
                <div class="d-flex flex-wrap align-items-center">
                    <input id="periode-ekspor" name="periode" type="month" class="form-control w-auto mr-2 mb-2 @error('periode') is-invalid @enderror"
                           value="{{ old('periode', $periode->format('Y-m')) }}" required>
                    <button type="submit" class="btn btn-primary mr-2 mb-2"
                            formaction="{{ route('admin.absensi') }}">Tampilkan</button>
                    <button type="submit" class="btn btn-outline-success mr-2 mb-2">
                        <i class="fas fa-file-excel mr-1" aria-hidden="true"></i> Ekspor Excel
                    </button>
                    <button type="submit" class="btn btn-outline-danger mb-2"
                            formaction="{{ route('admin.absensi.export', ['format' => 'pdf']) }}">
                        <i class="fas fa-file-pdf mr-1" aria-hidden="true"></i> Ekspor PDF
                    </button>
                </div>
                @unless($hasExportRows)
                    <p class="text-muted small mb-0">Tidak ada catatan absensi karyawan di bulan yang sedang ditampilkan.</p>
                @endunless
                @error('periode')
                    <p class="text-danger small mb-0" role="alert">{{ $message }}</p>
                @enderror
            </form>
        </div>
    </div>

    {{-- TABLE --}}
    <div class="card">
        <div class="card-body table-responsive p-0">
            <table class="table table-bordered table-hover mb-0">
                <thead class="thead-light">
                    <tr>
                        <th>Nama</th>
                        <th>Tanggal</th>
                        <th>Jam Masuk</th>
                        <th>Jam Pulang</th>
                        <th>Istirahat</th>
                        <th>Foto</th>
                        <th>Status</th>
                        <th width="80" class="text-center">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($data as $absen)
                    <tr>
                        {{-- NAMA --}}
                        <td>{{ $absen->user?->name ?? '-' }}</td>

                        {{-- TANGGAL --}}
                        <td>{{ \Carbon\Carbon::parse($absen->tanggal)->format('d-m-Y') }}</td>

                        {{-- JAM MASUK --}}
                        <td>
                            {{ $absen->jam_masuk
                                ? \Carbon\Carbon::parse($absen->jam_masuk)->format('H:i')
                                : '-' }}
                        </td>

                        {{-- JAM PULANG --}}
                        <td>
                            {{ $absen->jam_pulang
                                ? \Carbon\Carbon::parse($absen->jam_pulang)->format('H:i')
                                : '-' }}
                        </td>

                        {{-- ISTIRAHAT --}}
                        <td>
                            @if($absen->istirahat_mulai || $absen->istirahat_selesai)
                                <div class="small">
                                    <div>
                                        <strong>Mulai:</strong>
                                        <span class="badge badge-warning">
                                            {{ $absen->istirahat_mulai
                                                ? \Carbon\Carbon::parse($absen->istirahat_mulai)->format('H:i')
                                                : '-' }}
                                        </span>
                                    </div>
                                    <div class="mt-1">
                                        <strong>Selesai:</strong>
                                        <span class="badge badge-success">
                                            {{ $absen->istirahat_selesai
                                                ? \Carbon\Carbon::parse($absen->istirahat_selesai)->format('H:i')
                                                : '-' }}
                                        </span>
                                    </div>
                                </div>
                            @else
                                <span class="text-muted">-</span>
                            @endif
                        </td>

                        {{-- FOTO --}}
                        <td class="text-center">
                            @if($absen->foto)
                                @php
                                    $fotoSrc = \Illuminate\Support\Str::startsWith($absen->foto, ['http://', 'https://'])
                                        ? $absen->foto
                                        : '/storage/' . ltrim(\Illuminate\Support\Str::after($absen->foto, 'storage/'), '/');
                                @endphp
                                <a href="{{ $fotoSrc }}" target="_blank">
                                    <img src="{{ $fotoSrc }}"
                                         width="60"
                                         loading="lazy"
                                         class="img-thumbnail">
                                </a>
                            @else
                                <span class="text-muted">-</span>
                            @endif
                        </td>

                        {{-- STATUS --}}
                        <td>
                            @switch($absen->status)
                                @case('hadir')
                                    <span class="badge badge-success">Hadir</span>
                                    @break
                                @case('terlambat')
                                    <span class="badge badge-warning">Terlambat</span>
                                    @break
                                @case('izin')
                                    <span class="badge badge-info">Izin</span>
                                    @break
                                @case('sakit')
                                    <span class="badge badge-primary">Sakit</span>
                                    @break
                                @default
                                    <span class="badge badge-secondary">
                                        {{ ucfirst($absen->status) }}
                                    </span>
                            @endswitch
                            @if($absen->menit_pulang_awal > 0)
                                <span class="badge badge-info">Pulang awal {{ $absen->menit_pulang_awal }} menit</span>
                            @endif
                        </td>

                        {{-- AKSI --}}
                        <td class="text-center">
                            <form action="{{ route('admin.absensi.destroy', $absen) }}"
                                  method="POST"
                                  class="d-inline"
                                  onsubmit="return confirm('Hapus absensi ini?')">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-danger btn-sm" title="Hapus">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="text-center text-muted">
                            Belum ada data absensi
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- PAGINATION --}}
    <div class="mt-3">
        {{ $data->links() }}
    </div>

</div>
<div class="modal fade" id="importAbsensiModal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <form method="POST"
              action="{{ route('admin.absensi.import.csv') }}"
              enctype="multipart/form-data"
              class="modal-content">
            @csrf

            <div class="modal-header">
                <h5 class="modal-title">Import Absensi (CSV)</h5>
                <button type="button"
                        class="close"
                        data-dismiss="modal">
                    <span>&times;</span>
                </button>
            </div>

            <div class="modal-body">
                <input type="file"
                       name="file"
                       class="form-control"
                       accept=".csv"
                       required>

                <div class="alert alert-info mt-3">
                    <strong>Format CSV:</strong><br>
                    <code>tanggal,nama,jam_masuk,istirahat_mulai,istirahat_selesai,jam_pulang</code>
                    <br><br>
                    <strong>Contoh:</strong><br>
                    <code>2026-01-27,Albiatun,08:10,12:00,13:00,17:00</code>
                </div>
            </div>

            <div class="modal-footer">
                <button class="btn btn-secondary" data-dismiss="modal">Batal</button>
                <button class="btn btn-primary">
                    <i class="fas fa-upload"></i> Import
                </button>
            </div>
        </form>
    </div>
</div>
@endsection
