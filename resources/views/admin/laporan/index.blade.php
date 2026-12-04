@extends('layouts.app')

@section('title','Laporan Gaji Bulanan')

@section('content')
<div class="container-fluid">

<style>
.table-nowrap th,
.table-nowrap td {
    white-space: nowrap;
    vertical-align: middle;
}
.col-nama {
    max-width: 220px;
    overflow: hidden;
    text-overflow: ellipsis;
}
</style>

<h4 class="mb-4 text-center font-weight-bold">
LAPORAN GAJI KARYAWAN BULAN
{{ \Carbon\Carbon::create($tahun, $bulan)->translatedFormat('F Y') }}
</h4>

{{-- ================= TOTAL PERIODE ================= --}}
@php
$totalGajiPeriode = collect($laporan ?? [])->sum('gaji_diterima');
@endphp

<div class="alert alert-success font-weight-bold text-center">
TOTAL GAJI KELUAR PERIODE:
Rp {{ number_format($totalGajiPeriode,0,',','.') }}
</div>

{{-- ================= FILTER ================= --}}
<form method="GET" class="row mb-3 align-items-end">

<div class="col-md-3">
<label>Bulan</label>
<select name="bulan" class="form-control">
@for($i=1;$i<=12;$i++)
<option value="{{ $i }}" {{ (int)$bulan === $i ? 'selected' : '' }}>
{{ \Carbon\Carbon::create()->month($i)->translatedFormat('F') }}
</option>
@endfor
</select>
</div>

<div class="col-md-3">
<label>Tahun</label>
<select name="tahun" class="form-control">
@for($y=date('Y')-3;$y<=date('Y');$y++)
<option value="{{ $y }}" {{ (int)$tahun === $y ? 'selected' : '' }}>
{{ $y }}
</option>
@endfor
</select>
</div>

{{-- FILTER TEMPAT --}}
<div class="col-md-3">
<label>Tempat</label>
<select name="penempatan" class="form-control">
<option value="">Semua</option>

@foreach(($penempatanList ?? []) as $tempat)
<option value="{{ $tempat }}"
{{ ($penempatanFilter ?? '') === $tempat ? 'selected' : '' }}>
{{ $tempat }}
</option>
@endforeach

</select>
</div>

<div class="col-md-3 text-right">
<button class="btn btn-primary mr-2">
<i class="fas fa-search"></i> Tampilkan
</button>

<a href="{{ route('admin.laporan.gaji.pdf',[
    'bulan'=>$bulan,
    'tahun'=>$tahun,
    'penempatan'=>$penempatanFilter ?? null
]) }}"
target="_blank"
class="btn btn-danger">
<i class="fas fa-file-pdf"></i> PDF Rekap Gaji
</a>
</div>

</form>

<div class="d-flex flex-wrap justify-content-end mb-3">
    @include('admin.laporan.export-options', [
        'name' => 'admin.laporan.keuangan.export',
        'label' => 'Log Keuangan',
        'filters' => ['bulan' => $bulan, 'tahun' => $tahun, 'penempatan' => $penempatanFilter],
    ])
    <a class="btn btn-outline-primary mb-2"
       href="{{ route('admin.laporan.absensi', [
           'bulan' => $bulan,
           'tahun' => $tahun,
           'penempatan' => $penempatanFilter,
       ]) }}">
        <i class="fas fa-clipboard-list mr-1" aria-hidden="true"></i> Cari Log Karyawan
    </a>
</div>

{{-- ================= TABLE ================= --}}
<div class="card">
<div class="card-body table-responsive p-0">

<table class="table table-bordered table-sm text-center table-nowrap">

<thead class="thead-dark">
<tr>

<th>No</th>
<th>Toko</th>
<th>Karyawan</th>

<th>Hadir</th>
<th>Normal</th>
<th>Tambahan</th>
<th>Telat</th>
<th>Menit Telat</th>
<th>Tidak Masuk</th>

<th>Gaji/Hari</th>
<th>Gaji Normal</th>
<th>Bonus Hari</th>

<th>Umum</th>
<th>Transport</th>
<th>THR</th>
<th>Kesehatan</th>
<th>Total Tunjangan</th>
<th>Gaji Master</th>

<th>Lembur</th>
<th>Bonus Tugas</th>

<th>Pot. Pelatihan</th>
<th>Potongan</th>
<th>Salary Kotor</th>
<th>Gaji Diterima</th>

</tr>
</thead>

<tbody>

@forelse($laporan as $row)

<tr>

<td>{{ $row['no'] ?? 0 }}</td>
<td>{{ $row['toko'] ?? '-' }}</td>

<td class="text-left col-nama">
    <a href="{{ route('admin.laporan.absensi.karyawan', [
        'karyawan' => $row['user_id'],
        'bulan' => $bulan,
        'tahun' => $tahun,
        'penempatan' => $penempatanFilter,
    ]) }}" aria-label="Lihat log karyawan {{ $row['nama'] }}">
        {{ $row['nama'] }}
        <span class="d-block small">Lihat log karyawan <i class="fas fa-angle-right" aria-hidden="true"></i></span>
    </a>
    @if($row['employment_ended_on']?->format('Y-m') === sprintf('%04d-%02d', $tahun, $bulan))
        <small class="d-block">Gaji akhir · {{ $row['is_paid'] ? 'Sudah dibayar' : 'Belum dibayar' }}</small>
        <small class="d-block text-muted">Terakhir kerja {{ $row['employment_ended_on']->format('d-m-Y') }}</small>
    @endif
</td>

<td>{{ $row['hari_hadir'] ?? 0 }}</td>
<td>{{ $row['hari_normal'] ?? 0 }}</td>

<td>
@if(($row['hari_tambahan'] ?? 0) > 0)
<span class="badge badge-success">
+{{ $row['hari_tambahan'] }}
</span>
@else 0 @endif
</td>

<td>
@if(($row['hari_telat'] ?? 0) > 0)
<span class="badge badge-danger">
{{ $row['hari_telat'] }}
</span>
@else 0 @endif
</td>

<td>
@if(($row['menit_telat'] ?? 0) > 0)
<span class="badge badge-warning">
{{ $row['menit_telat'] }} menit
</span>
@else 0 @endif
</td>

<td>
@if(($row['hari_tidak_masuk'] ?? 0) > 0)
<span class="badge badge-secondary">
{{ $row['hari_tidak_masuk'] }}
</span>
@else 0 @endif
</td>

<td class="text-right">
{{ number_format($row['gaji_per_hari'] ?? 0,0,',','.') }}
</td>

<td class="text-right font-weight-bold">
{{ number_format($row['gaji_bruto'] ?? 0,0,',','.') }}
</td>

<td class="text-right text-primary">
{{ number_format($row['gaji_bonus'] ?? 0,0,',','.') }}
</td>

<td class="text-right">
{{ number_format($row['tunjangan_umum'] ?? 0,0,',','.') }}
</td>

<td class="text-right">
{{ number_format($row['tunjangan_transport'] ?? 0,0,',','.') }}
</td>

<td class="text-right">
{{ number_format($row['tunjangan_thr'] ?? 0,0,',','.') }}
</td>

<td class="text-right">
{{ number_format($row['tunjangan_kesehatan'] ?? 0,0,',','.') }}
</td>

<td class="text-right font-weight-bold">
{{ number_format($row['total_tunjangan'] ?? 0,0,',','.') }}
</td>

<td class="text-right font-weight-bold text-primary">
{{ number_format($row['total_gaji_master'] ?? 0,0,',','.') }}
</td>

<td class="text-right">
{{ number_format($row['lembur'] ?? 0,0,',','.') }}
</td>

<td class="text-right text-info">
{{ number_format($row['bonus_job'] ?? 0,0,',','.') }}
</td>

<td class="text-right text-danger">
{{ number_format($row['potongan_training'] ?? 0,0,',','.') }}
</td>

<td class="text-right text-danger">
{{ number_format($row['total_potongan'] ?? 0,0,',','.') }}
</td>

<td class="text-right">
{{ number_format($row['salary_kotor'] ?? 0,0,',','.') }}
</td>

<td class="text-right font-weight-bold text-success">
{{ number_format($row['gaji_diterima'] ?? 0,0,',','.') }}
</td>

</tr>

@empty
<tr>
<td colspan="24" class="text-center text-muted">
Tidak ada data laporan
</td>
</tr>
@endforelse

</tbody>

<tfoot class="bg-light font-weight-bold">
<tr>
<td colspan="23" class="text-right">
TOTAL GAJI KELUAR PERIODE:
</td>

<td class="text-right text-success">
Rp {{ number_format($totalGajiPeriode,0,',','.') }}
</td>
</tr>
</tfoot>

</table>

</div>
</div>

</div>
@endsection
