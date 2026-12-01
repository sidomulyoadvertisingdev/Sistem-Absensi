<div class="card">
    <div class="card-header">
        <h5 class="mb-0">Log Lembur</h5>
    </div>
    <div class="card-body table-responsive p-0">
        <table class="table table-sm table-bordered mb-0">
            <thead class="thead-light">
                <tr>
                    <th scope="col">Tanggal</th>
                    <th scope="col">Mulai</th>
                    <th scope="col">Selesai</th>
                    <th scope="col">Durasi (menit)</th>
                    <th scope="col">Status</th>
                    <th scope="col">Dihitung ke Gaji</th>
                    <th scope="col">Keterangan</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($karyawan->lemburs as $lembur)
                    <tr>
                        <td class="text-nowrap">{{ $lembur->tanggal }}</td>
                        <td>{{ $lembur->jam_mulai ?: '–' }}</td>
                        <td>{{ $lembur->jam_selesai ?: '–' }}</td>
                        <td>{{ $lembur->jam_selesai ? \App\Models\Lembur::durationMinutes($lembur->jam_mulai, $lembur->jam_selesai) : '–' }}</td>
                        <td>{{ $lembur->status }}</td>
                        <td>{{ $lembur->isApprovedForPayroll() ? 'Ya' : 'Tidak' }}</td>
                        <td>{{ $lembur->keterangan ?: '–' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-center text-muted py-3">Belum ada lembur pada periode ini.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center">
        <h5 class="mb-0">Log Kesalahan Produksi</h5>
        <span>Total Potongan Tercatat <strong>Rp {{ number_format($karyawan->kesalahanProduksi->sum('potongan_produksi'), 0, ',', '.') }}</strong></span>
    </div>
    <div class="card-body table-responsive p-0">
        <table class="table table-sm table-bordered mb-0">
            <thead class="thead-light">
                <tr>
                    <th scope="col">Tanggal</th>
                    <th scope="col">Lokasi Kejadian</th>
                    <th scope="col">Rincian Kesalahan</th>
                    <th scope="col">Dicatat Oleh</th>
                    <th scope="col" class="text-right">Potongan (Rp)</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($karyawan->kesalahanProduksi as $kesalahan)
                    <tr>
                        <td class="text-nowrap">{{ $kesalahan->tanggal }}</td>
                        <td>{{ $kesalahan->lokasi }}</td>
                        <td>{{ $kesalahan->kronologi }}</td>
                        <td>{{ $kesalahan->penanggung_jawab }}</td>
                        <td class="text-right">{{ number_format($kesalahan->potongan_produksi, 0, ',', '.') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-muted py-3">Belum ada kesalahan produksi pada periode ini.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
