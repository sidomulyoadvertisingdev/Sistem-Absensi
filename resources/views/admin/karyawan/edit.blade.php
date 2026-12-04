@extends('layouts.app')

@section('title','Edit Karyawan')

@section('content')
<div class="container-fluid">

    <h1 class="mb-4">Edit Karyawan</h1>

    {{-- ERROR VALIDATION --}}
    @if ($errors->any())
        <div class="alert alert-danger">
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form method="POST" action="{{ route('admin.karyawan.update', $user->id) }}">
        @csrf
        @method('PUT')

        {{-- NAMA --}}
        <div class="mb-3">
            <label>Nama Lengkap</label>
            <input
                type="text"
                name="name"
                class="form-control"
                value="{{ old('name', $user->name) }}"
                required
            >
        </div>

        {{-- NIK --}}
        <div class="mb-3">
            <label>NIK KTP</label>
            <input
                type="text"
                name="nik"
                class="form-control"
                value="{{ old('nik', $user->nik) }}"
                required
            >
        </div>

        {{-- EMAIL --}}
        <div class="mb-3">
            <label>Email Aktif</label>
            <input
                type="email"
                name="email"
                class="form-control"
                value="{{ old('email', $user->email) }}"
                required
            >
        </div>

        {{-- NO HP --}}
        <div class="mb-3">
            <label>No. Handphone</label>
            <input
                type="text"
                name="phone"
                class="form-control"
                value="{{ old('phone', $user->phone) }}"
                required
            >
        </div>

        {{-- ALAMAT --}}
        <div class="mb-3">
            <label>Alamat Lengkap</label>
            <textarea
                name="address"
                class="form-control"
                rows="3"
                required
            >{{ old('address', $user->address) }}</textarea>
        </div>

        {{-- JABATAN --}}
        <div class="mb-3">
            <label>Jabatan</label>
            <input
                type="text"
                name="jabatan"
                class="form-control"
                value="{{ old('jabatan', $user->jabatan) }}"
                required
            >
        </div>

        {{-- PENEMPATAN --}}
        <div class="mb-3">
            <label>Penempatan Kerja</label>
            <select name="penempatan" class="form-control" required>
                <option value="">-- Pilih Penempatan --</option>

                <option value="SM Lecy"
                    {{ old('penempatan', $user->penempatan) === 'SM Lecy' ? 'selected' : '' }}>
                    SM Lecy
                </option>

                <option value="SM Percetakan"
                    {{ old('penempatan', $user->penempatan) === 'SM Percetakan' ? 'selected' : '' }}>
                    SM Percetakan
                </option>

                <option value="SM Gudang"
                    {{ old('penempatan', $user->penempatan) === 'SM Gudang' ? 'selected' : '' }}>
                    SM Gudang
                </option>
            </select>
        </div>

        {{-- PRODUKSI (BROADCAST JOB) --}}
        <div class="mb-3">
            <label>Outlet ERP (Produksi)</label>
            <input
                type="number"
                name="erp_outlet_id"
                class="form-control"
                min="1"
                value="{{ old('erp_outlet_id', $user->erp_outlet_id) }}"
                placeholder="ID outlet di ERP, mis. 2"
            >
            <small class="text-muted">Wajib diisi jika karyawan ini menutup produksi dari aplikasi absensi.</small>
        </div>

        <div class="mb-4 form-check">
            <input type="hidden" name="can_close_production" value="0">
            <input
                type="checkbox"
                class="form-check-input"
                id="can_close_production"
                name="can_close_production"
                value="1"
                {{ old('can_close_production', $user->can_close_production) ? 'checked' : '' }}
            >
            <label class="form-check-label" for="can_close_production">
                Boleh mengambil &amp; menutup job produksi (helper produksi)
            </label>
        </div>

        {{-- PASSWORD --}}
        <div class="mb-4">
            <label>Kata Sandi Akun <small class="text-muted">(Kosongkan jika tidak diubah)</small></label>
            <input
                type="password"
                name="password"
                class="form-control"
            >
        </div>

        {{-- BUTTON --}}
        <button type="submit" class="btn btn-primary">
            Update Karyawan
        </button>

        <a href="{{ route('admin.karyawan.index') }}" class="btn btn-secondary">
            Kembali
        </a>

    </form>

    @unless($user->employmentEnded())
        <div class="card border-danger mt-4" id="akhiri-kerja">
            <div class="card-body">
                <h5 class="card-title float-none">Akhiri Masa Kerja</h5>
                <p>Akses login langsung dinonaktifkan. Tanggal terakhir kerja masih dihitung dalam gaji akhir dan riwayat absensi tetap tersedia.</p>
                <form action="{{ route('admin.karyawan.end-employment', $user->id) }}" method="POST"
                      onsubmit="return confirm('Akhiri masa kerja dan nonaktifkan akses login karyawan ini?')">
                    @csrf
                    <div class="form-row">
                        <div class="form-group col-md-4">
                            <label for="employment_ended_on">Tanggal terakhir kerja</label>
                            <input type="date" id="employment_ended_on" name="employment_ended_on" class="form-control"
                                   value="{{ old('employment_ended_on', now(config('app.attendance_timezone'))->toDateString()) }}"
                                   max="{{ now(config('app.attendance_timezone'))->toDateString() }}" required>
                            @error('employment_ended_on') <small class="text-danger">{{ $message }}</small> @enderror
                        </div>
                        <div class="form-group col-md-4">
                            <label for="employment_end_reason">Alasan</label>
                            <select id="employment_end_reason" name="employment_end_reason" class="form-control" required>
                                <option value="">Pilih alasan</option>
                                <option value="resign" @selected(old('employment_end_reason') === 'resign')>Mengundurkan diri</option>
                                <option value="diberhentikan" @selected(old('employment_end_reason') === 'diberhentikan')>Diberhentikan</option>
                            </select>
                            @error('employment_end_reason') <small class="text-danger">{{ $message }}</small> @enderror
                        </div>
                    </div>
                    <button type="submit" class="btn btn-danger">Akhiri Masa Kerja</button>
                </form>
            </div>
        </div>
    @endunless

</div>
@endsection
