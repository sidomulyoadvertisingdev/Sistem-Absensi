<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PelanggaranLog;
use App\Models\User;
use App\Models\MasterPelanggaran;
use App\Models\MasterLokasi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class PelanggaranController extends Controller
{
    public function index()
    {
        $data = PelanggaranLog::with('user')
            ->orderBy('tanggal','desc')
            ->paginate(20);

        return view('admin.pelanggaran.index', compact('data'));
    }

    public function create()
    {
        return view('admin.pelanggaran.create', [
            'users' => User::orderBy('name')->get(),
            'pelanggaran' => MasterPelanggaran::all(),
            'lokasi' => MasterLokasi::all(),
        ]);
    }

    public function createProductionError()
    {
        return view('admin.pelanggaran.kesalahan-produksi', [
            'users' => User::where('role', User::ROLE_KARYAWAN)->orderBy('name')->get(['id', 'name', 'penempatan']),
        ]);
    }

    public function storeProductionError(Request $request)
    {
        $input = $request->validate([
            'tanggal' => ['required', 'date_format:Y-m-d'],
            'user_id' => ['required', 'integer'],
            'lokasi' => ['nullable', 'string', 'max:255'],
            'kronologi' => ['required', 'string', 'max:1000'],
            'potongan_produksi' => ['required', 'integer', 'min:0', 'max:4294967295'],
        ]);

        $user = User::where('role', User::ROLE_KARYAWAN)->find($input['user_id']);
        if (!$user) {
            return back()->withErrors(['user_id' => 'Pilih karyawan yang terdaftar.'])->withInput();
        }

        $user->kesalahanProduksi()->create([
            'tanggal' => $input['tanggal'],
            'jabatan' => $user->jabatan ?: '-',
            'lokasi' => $input['lokasi'] ?? ($user->penempatan ?: '-'),
            'kode_pelanggaran' => 'KESALAHAN_PRODUKSI',
            'jenis_pelanggaran' => 'Kesalahan Produksi',
            'kategori' => 'Produksi',
            'kronologi' => $input['kronologi'],
            'potongan_produksi' => $input['potongan_produksi'],
            'penanggung_jawab' => $request->user()->name,
        ]);

        return redirect()->route('admin.pelanggaran.index')->with('success', 'Kesalahan produksi berhasil dicatat.');
    }

    public function store(Request $request)
    {
        $request->validate([
            'tanggal' => 'required|date',
            'user_id' => 'required',
            'kode_pelanggaran' => 'required',
            'lokasi' => 'required',
            'kronologi' => 'nullable|string',
            'bukti' => 'nullable|file|max:2048',
            'tindakan' => 'nullable|string',
        ]);

        $user = User::findOrFail($request->user_id);
        $pelanggaran = MasterPelanggaran::where('kode', $request->kode_pelanggaran)->firstOrFail();

        $buktiPath = null;
        if ($request->hasFile('bukti')) {
            $buktiPath = $request->file('bukti')->store('bukti-pelanggaran', 'public');
        }

        PelanggaranLog::create([
            'tanggal' => $request->tanggal,
            'user_id' => $user->id,
            'jabatan' => $user->jabatan,
            'lokasi' => $request->lokasi,
            'kode_pelanggaran' => $pelanggaran->kode,
            'jenis_pelanggaran' => $pelanggaran->nama,
            'kategori' => $pelanggaran->kategori,
            'kronologi' => $request->kronologi,
            'bukti' => $buktiPath,
            'tindakan' => $request->tindakan,
            'catatan' => $request->catatan,
            'penanggung_jawab' => auth()->user()->name,
        ]);

        return redirect()
            ->route('admin.pelanggaran.index')
            ->with('success','Pelanggaran berhasil dicatat');
    }

    public function show(User $user)
    {
        $data = PelanggaranLog::where('user_id',$user->id)->get();
        return view('admin.pelanggaran.riwayat', compact('user','data'));
    }

    public function destroy(PelanggaranLog $pelanggaran)
    {
        if ($pelanggaran->bukti && Storage::disk('public')->exists($pelanggaran->bukti)) {
            Storage::disk('public')->delete($pelanggaran->bukti);
        }

        $pelanggaran->delete();

        return redirect()
            ->route('admin.pelanggaran.index')
            ->with('success','Pelanggaran berhasil dihapus');
    }
}
