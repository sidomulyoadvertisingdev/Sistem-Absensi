@extends('layouts.app')
@section('title', 'Input Kesalahan Produksi')

@section('content')
<div class="container-fluid">
    <h1 class="mb-3">Input Kesalahan Produksi</h1>

    <form method="POST" action="{{ route('admin.pelanggaran.produksi.store') }}" class="card card-body">
        @csrf

        @if ($errors->any())
            <div class="alert alert-danger" role="alert">
                <ul class="mb-0">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="form-row">
            <div class="form-group col-md-4">
                <label for="tanggal">Tanggal Kejadian</label>
                <input id="tanggal" name="tanggal" type="date" class="form-control"
                       value="{{ old('tanggal', now()->toDateString()) }}" required>
            </div>
            <div class="form-group col-md-4">
                <label for="user_id">Karyawan</label>
                <select id="user_id" name="user_id" class="form-control" required>
                    <option value="">Pilih karyawan</option>
                    @foreach ($users as $user)
                        <option value="{{ $user->id }}" @selected((string) old('user_id') === (string) $user->id)>
                            {{ $user->name }}{{ $user->penempatan ? ' · '.$user->penempatan : '' }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="form-group col-md-4">
                <label for="lokasi">Lokasi Kejadian</label>
                <input id="lokasi" name="lokasi" class="form-control" maxlength="255" value="{{ old('lokasi') }}">
                <small class="form-text text-muted">Jika kosong, lokasi mengikuti penempatan karyawan.</small>
            </div>
        </div>

        <div class="form-group">
            <label for="kronologi">Rincian Kesalahan</label>
            <textarea id="kronologi" name="kronologi" class="form-control" rows="3" maxlength="1000" required>{{ old('kronologi') }}</textarea>
        </div>
        <div class="form-group">
            <label for="potongan_produksi">Nominal Potongan (Rp)</label>
            <input id="potongan_produksi" name="potongan_produksi" type="number" class="form-control"
                   min="0" max="4294967295" step="1" value="{{ old('potongan_produksi') }}" required>
            <small class="form-text text-muted">Isi 0 jika tidak ada potongan. Nominal akan tercantum pada laporan Keuangan.</small>
        </div>
        <div>
            <button type="submit" class="btn btn-primary">Simpan Kesalahan Produksi</button>
            <a href="{{ route('admin.pelanggaran.index') }}" class="btn btn-outline-secondary">Kembali</a>
        </div>
    </form>
</div>
@endsection
