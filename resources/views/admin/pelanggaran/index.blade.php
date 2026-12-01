@extends('layouts.app')
@section('title','Log Pelanggaran')

@section('content')
<div class="container-fluid">

<h1 class="mb-3">Log Pelanggaran</h1>

<a href="{{ route('admin.pelanggaran.create') }}" class="btn btn-danger mb-3">
    + Input Pelanggaran
</a>
<a href="{{ route('admin.pelanggaran.produksi.create') }}" class="btn btn-outline-danger mb-3">
    + Input Kesalahan Produksi
</a>

@if (session('success'))
    <div class="alert alert-success">{{ session('success') }}</div>
@endif

<div class="card">
<div class="card-body table-responsive p-0">
<table class="table table-bordered table-hover">
<thead>
<tr>
<th>No</th>
<th>Tanggal</th>
<th>Nama</th>
<th>Jabatan</th>
<th>Lokasi</th>
<th>Kode</th>
<th>Jenis</th>
<th>Kategori</th>
<th>Tindakan</th>
<th>Potongan Produksi</th>
<th>Penanggung Jawab</th>
<th width="80" class="text-center">Aksi</th>
</tr>
</thead>
<tbody>
@foreach($data as $i => $row)
<tr>
<td>{{ $i+1 }}</td>
<td>{{ $row->tanggal }}</td>
<td>{{ $row->user->name }}</td>
<td>{{ $row->jabatan }}</td>
<td>{{ $row->lokasi }}</td>
<td>{{ $row->kode_pelanggaran }}</td>
<td>{{ $row->jenis_pelanggaran }}</td>
<td>{{ $row->kategori }}</td>
<td>{{ $row->tindakan }}</td>
<td class="text-nowrap">{{ $row->potongan_produksi === null ? '–' : 'Rp '.number_format($row->potongan_produksi, 0, ',', '.') }}</td>
<td>{{ $row->penanggung_jawab }}</td>
<td class="text-center">
    <form action="{{ route('admin.pelanggaran.destroy', $row) }}"
          method="POST"
          class="d-inline"
          onsubmit="return confirm('Hapus catatan pelanggaran ini?')">
        @csrf
        @method('DELETE')
        <button class="btn btn-sm btn-danger" title="Hapus">
            <i class="fas fa-trash"></i>
        </button>
    </form>
</td>
</tr>
@endforeach
</tbody>
</table>
</div>
</div>

<div class="mt-3">
    {{ $data->links() }}
</div>

</div>
@endsection
