<?php

namespace App\Livewire\Quality;

use Carbon\Carbon;
use Livewire\Component;
use App\Helpers\LogHelper;
use App\Models\ProdukJadis;
use Livewire\WithPagination;
use App\Models\Qc1ProdukJadi;
use App\Models\Qc2ProdukJadi;
use Livewire\WithFileUploads;
use Livewire\Attributes\Layout;
use App\Models\QcProdukJadiList;
use App\Models\ProdukJadiDetails;
use App\Models\ProduksiProdukJadi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use App\Models\QcDokumentasiProdukJadi;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Gate;
use Illuminate\Http\Request;

#[Layout('layouts.quality', ['title' => 'QC Produk Jadi'])]
class QcProdukJadiTable extends Component
{
    use WithPagination, WithFileUploads;

    public $grade;
    public $search = '';
    public $laporan_qc;
    public $catatan;
    public $dokumentasi = [];
    public $hapus_dokumentasi = [];

    public $laporan_qc_old, $dokumentasi_lama = [];
    public $serial_number;
    public $deleteId = null;
    public $qc1ProdukJadi, $qc2ProdukJadi,$canAddGudangQCProdukJadi, $canHapusQCProdukJadi, $deleteKodeList;

    public function mount(Request $request)
    {
        $this->qc1ProdukJadi = Gate::allows('qc1-produk-jadi');
        $this->qc2ProdukJadi = Gate::allows('qc2-produk-jadi');
        $this->canAddGudangQCProdukJadi = Gate::allows('addgudang-qc-produk-jadi');
        $this->canHapusQCProdukJadi = Gate::allows('hapus-qc-produk-jadi');
    }

    public function removeDokumentasi($index)
    {
        if (isset($this->dokumentasi[$index])) {
            unset($this->dokumentasi[$index]);
            $this->dokumentasi = array_values($this->dokumentasi);
        }
    }

    public function resetForm()
    {
        $this->reset(['grade', 'laporan_qc', 'catatan', 'dokumentasi', 'dokumentasi_lama', 'laporan_qc_old']);
        $this->resetValidation();
    }

    public function loadQcData($id, $qc)
    {
        $this->resetForm();

        $model = $qc == 1
            ? Qc1ProdukJadi::with('dokumentasi')->find($id)
            : Qc2ProdukJadi::with('dokumentasi')->find($id);

        if (!$model) return;

        $this->grade = $model->grade;
        $this->catatan = $model->catatan;
        $this->laporan_qc_old = $model->laporan_qc;
        $this->dokumentasi_lama = $model->dokumentasi;

        //         dd([
        //     'qc' => $qc,
        //     'model_id' => $model->id,
        //     'data' => $model->dokumentasi,
        // ]);

    }

    public function updateQc($id, $qc)
    {
        try {

            $model = $qc == 1
                ? Qc1ProdukJadi::find($id)
                : Qc2ProdukJadi::find($id);

            $jenisQc = $qc == 1 ? 'QC 1' : 'QC 2';
            $kodeQc  = $model->kode_qc ?? '-';

            if (!$model) {
                $this->dispatch('swal:error', [
                    'title' => 'Error',
                    'text'  => 'Data QC tidak ditemukan'
                ]);
                return;
            }

            $this->validate([
                'grade'         => 'required|in:A,B',
                'laporan_qc'    => 'nullable|file|mimes:pdf|max:2048',
                'catatan'       => 'nullable|string',
                'dokumentasi.*' => 'file|mimes:jpg,jpeg,png,webp|max:4096',
            ]);

            // Upload laporan QC baru (jika ada)
            if ($this->laporan_qc) {
                // Hapus file lama kalau ada
                if ($model->laporan_qc) {
                    Storage::disk('public')->delete($model->laporan_qc);
                }

                $originalName = $this->laporan_qc->getClientOriginalName();
                $fileName = $jenisQc . '-' . $kodeQc . '-' . $originalName;
                $path = $this->laporan_qc->storeAs('laporan-qc', $fileName, 'public');
                $model->laporan_qc = $path;
            }

            $model->grade   = $this->grade;
            $model->catatan = $this->catatan;
            $model->save();

            // Upload dokumentasi baru
            if (!empty($this->dokumentasi)) {
                $foreignKey = $qc == 1 ? 'qc1_id' : 'qc2_id';
                foreach ($this->dokumentasi as $file) {
                    $originalName = $file->getClientOriginalName();
                    $fileName = $jenisQc . '-' . $kodeQc . '-' . $originalName;
                    $path = $file->storeAs('dokumentasi-qc', $fileName, 'public');

                    // $path = $file->store('dokumentasi-qc', 'public');
                    QcDokumentasiProdukJadi::create([
                        $foreignKey => $model->id,
                        'file_path' => $path
                    ]);
                }
            }

            // Hapus dokumentasi lama yang ditandai
            if (!empty($this->hapus_dokumentasi)) {
                foreach ($this->hapus_dokumentasi as $docId) {
                    $doc = QcDokumentasiProdukJadi::find($docId);
                    if ($doc) {
                        Storage::disk('public')->delete($doc->file_path);
                        $doc->delete();
                    }
                }
            }

            $this->resetForm();
            $this->hapus_dokumentasi = [];

            LogHelper::success("{$jenisQc} [{$kodeQc}] berhasil diperbarui");
            $this->dispatch('swal:success', [
                'title' => 'Berhasil',
                'text'  => "{$jenisQc} [{$kodeQc}] berhasil diperbarui"
            ]);
        } catch (\Throwable $e) {
            LogHelper::error('Gagal update data: ' . $e->getMessage());
            $this->dispatch('swal:error', [
                'title' => 'Error',
                'text'  => 'Terjadi kesalahan saat update QC'
            ]);
        }
    }


    public function hapusDokumentasi($id)
    {
        // Tambahkan ke list hapus
        $this->hapus_dokumentasi[] = $id;

        // Hapus dari array tampilan sementara (supaya hilang di UI)
        $this->dokumentasi_lama = collect($this->dokumentasi_lama)
        ->reject(fn($doc) => $doc->id == $id)
        ->values();

        // dd($this->dokumentasi_lama);

    }

    public function simpanQc($id, $qc)
    {
        try {
            $this->validate([
                'grade'       => 'required|in:A,B',
                'laporan_qc'  => 'nullable|file|mimes:pdf|max:2048',
                'catatan'     => 'nullable|string',
                'dokumentasi' => 'nullable|array',
                'dokumentasi.*' => 'file|mimes:jpg,jpeg,png,webp|max:4096',
            ]);

            $kodeQc = 'QC-' . now('Asia/Jakarta')->format('YmdHis') . '-PRDJD';
            $jenisQc = $qc == 1 ? 'QC 1' : 'QC 2';

            // Simpan laporan QC (PDF) dengan nama custom
            $laporanPath = null;
            if ($this->laporan_qc) {
                $originalName = $this->laporan_qc->getClientOriginalName();
                $fileName = $jenisQc . '-' . $kodeQc . '-' . $originalName;
                $laporanPath = $this->laporan_qc->storeAs('laporan-qc', $fileName, 'public');
            }

            // Tentukan model QC
            $model = $qc === 1
                ? new Qc1ProdukJadi()
                : new Qc2ProdukJadi();



            $model->id_produk_jadi_list = $id;
            $model->kode_qc        = $kodeQc;
            $model->tgl_qc        = now('Asia/Jakarta');
            $model->petugas_qc        = Auth::user()->name;
            $model->grade        = $this->grade;
            $model->laporan_qc   = $laporanPath;
            $model->catatan      = $this->catatan;
            $model->save();

            // Simpan dokumentasi di tabel terpisah
            if ($this->dokumentasi && count($this->dokumentasi) > 0) {
                foreach ($this->dokumentasi as $file) {
                    $originalName = $file->getClientOriginalName();
                    $fileName = $jenisQc . '-' . $kodeQc . '-' . $originalName;
                    $path = $file->storeAs('dokumentasi-qc', $fileName, 'public');

                    $data = [
                        'file_path' => $path,
                    ];
                    if ($qc === 1) {
                        $data['qc1_id'] = $model->id;
                    } else {
                        $data['qc2_id'] = $model->id;
                    }

                    QcDokumentasiProdukJadi::create($data);
                }
            }

            // Reset form
            $this->resetForm();

            LogHelper::success("{$jenisQc} [{$kodeQc}] Produk Jadi berhasil disimpan!");
            $this->dispatch('swal:success', [
                'title' => 'Berhasil',
                'text'  => "{$jenisQc} [{$kodeQc}] Produk Jadi berhasil disimpan!"
            ]);
            return redirect()->route('quality-page.qc-produk-jadi.index');
        } catch (\Throwable $th) {
            // dd($th->getMessage());
            LogHelper::error('Gagal menyimpan data: ' . $th->getMessage());
            $this->dispatch('swal:error', [
                'title' => 'Error',
                'text'  => 'Gagal menyimpan data',
            ]);
        }
    }

    private function generateSerialNumber($qc)
    {
        // Ambil tanggal selesai produksi (fallback ke now kalau null)
        $tanggalSelesai = $qc->selesai_produksi ?: Carbon::now('Asia/Jakarta');

        // Hitung urutan tahunan (reset tiap tahun, dan per produk_jadi_id)
        $lastTahunan = QcProdukJadiList::whereYear('selesai_produksi', $tanggalSelesai->year)
            ->where('produk_jadi_id', $qc->produk_jadi_id) // hanya produk dengan bahan yang sama
            ->whereNotNull('serial_number')
            ->selectRaw("MAX(CAST(RIGHT(serial_number, 3) AS UNSIGNED)) as last_no")
            ->value('last_no');

        $urutanTahunan = ($lastTahunan ?? 0) + 1;


        // Jumlah unit batch produksi produk jadi (UT). Produk sample dihitung sebagai 1 unit.
        $jumlahUnitBatch = ProduksiProdukJadi::find($qc->produksi_produk_jadi_id)?->jml_produksi
            ?? (int) ($qc->qty ?: 1);

        // Default bluetooth 000 jika kosong
        $idLogger = $qc->id_logger ?: '';

        // Format tanggal
        $yy = $tanggalSelesai->format('y');
        $mm = $tanggalSelesai->format('m');
        $dd = $tanggalSelesai->format('d');

        // Format serial number (YYYY-MM-DD-Harian-IDTim-Tahunan)
        return sprintf(
            "%s%s%s%02d%02s%03s%03d",
            $yy,                       // Tahun 2 digit
            $mm,                       // Bulan 2 digit
            $dd,                          // Hari 2 digit
            $jumlahUnitBatch,          // UT (2 digit)
            $qc->produkJadi?->kode_bahan ?? '00',      // PR (2 digit)
            str_pad($qc->id_logger, 5, '0', STR_PAD_LEFT), // PRO (5 digit)
            $urutanTahunan
        );
    }




    public function generateSerialNumberLive($id)
    {
        $qc = QcProdukJadiList::findOrFail($id);
        return $this->generateSerialNumber($qc);
    }

    public function prosesKeGudang($id, $serial)
    {
        try {
            $qc = QcProdukJadiList::with([
                'produksiProdukJadi.dataProdukJadi',
                'produkJadi',
                'produkSample',
            ])->findOrFail($id);

            if (!$serial) {
                $serial = $this->generateSerialNumber($qc);
            }

            DB::transaction(function () use ($qc, $serial) {
                $produkJadi = $qc->produkJadi ?? $qc->produksiProdukJadi?->dataProdukJadi;

                if (!$produkJadi) {
                    throw new \Exception('Master Produk Jadi untuk QC ini tidak ditemukan.');
                }

                $produk_jadis = ProdukJadis::create([
                    'kode_transaksi' => $qc->kode_list,
                    'tgl_masuk'      => Carbon::now('Asia/Jakarta'),
                    'id_qc_produk_jadi' => $qc->id,
                    'produksi_produk_jadi_id' => $qc->produksi_produk_jadi_id,
                    'produk_sample_id' => $qc->produk_sample_id,
                ]);

                ProdukJadiDetails::create([
                    'produk_jadis_id' => $produk_jadis->id,
                    'produk_id'      => $produkJadi->id,
                    'qty'           => $qc->qty,
                    'sisa'          => $qc->qty,
                    'unit_price'    => $qc->unit_price ?? 0,
                    'sub_total'     => $qc->unit_price ? $qc->unit_price * $qc->qty : 0,
                    'serial_number' => $serial,
                    'nama_produk'    => $produkJadi->nama_produk,
                ]);

                $qc->update([
                    'tanggal_masuk_gudang' => Carbon::now('Asia/Jakarta'),
                    'serial_number' => $serial,
                ]);
            });

            LogHelper::success('Berhasil Menambahkan Produk Di QC Produk Jadi Ke Gudang!');
            session()->flash('success', 'Berhasil Menambahkan Produk Di QC Produk Jadi Ke Gudang!');
        } catch (\Exception $e) {
            LogHelper::error('Gagal memproses ke gudang: ' . $e->getMessage());
            session()->flash('error', 'Terjadi kesalahan saat memproses ke gudang: ' . $e->getMessage());
        }

        return redirect()->route('quality-page.qc-produk-jadi.index');
    }

    public function confirmDelete($id)
    {
        $qc = QcProdukJadiList::find($id);
        $this->deleteId = $id;
        $this->deleteKodeList = $qc ? $qc->kode_list : '-';
        $this->dispatch('open-delete-modal', id: $id, kodeList: $this->deleteKodeList);
    }

    public function deleteItem($id)
    {
        try {
            $kodeList = null;
            DB::transaction(function () use ($id, &$kodeList) {
                $qc = QcProdukJadiList::findOrFail($id);
                $kodeList = $qc->kode_list;

                // Hapus QC1 dan file-file terkait
                if ($qc->qc1) {
                    if ($qc->qc1->laporan_qc) {
                        Storage::disk('public')->delete($qc->qc1->laporan_qc);
                    }
                    foreach ($qc->qc1->dokumentasi as $doc) {
                        Storage::disk('public')->delete($doc->file_path);
                        $doc->delete();
                    }
                    $qc->qc1->delete();
                }

                // Hapus QC2 dan file-file terkait
                if ($qc->qc2) {
                    if ($qc->qc2->laporan_qc) {
                        Storage::disk('public')->delete($qc->qc2->laporan_qc);
                    }
                    foreach ($qc->qc2->dokumentasi as $doc) {
                        Storage::disk('public')->delete($doc->file_path);
                        $doc->delete();
                    }
                    $qc->qc2->delete();
                }

                // Terakhir hapus list utamanya
                $qc->delete();
            });

            LogHelper::success("Data dengan kode list [$kodeList] berhasil dihapus beserta file-file QC");
            return redirect()->route('quality-page.qc-produk-jadi.index');
            $this->dispatch('swal:success', [
                'title' => 'Berhasil',
                'text'  => "Data dengan kode list [$kodeList] berhasil dihapus beserta file-file QC"
            ]);
        } catch (\Throwable $e) {
            LogHelper::error("Gagal hapus data [$kodeList]: " . $e->getMessage());
            $this->dispatch('swal:error', [
                'title' => 'Error',
                'text'  => 'Gagal menghapus data'
            ]);
        }
    }

    public function render()
    {
        $qcList = QcProdukJadiList::with(['produksiProdukJadi','produksiProdukJadi.dataProdukJadi','produkJadi','produkSample','qc1','qc2'])
            ->where(function ($query) {
                $query->where('kode_list', 'like', '%' . $this->search . '%')
                    ->orWhere('mulai_produksi', 'like', '%' . $this->search . '%')
                    ->orWhere('selesai_produksi', 'like', '%' . $this->search . '%')
                    ->orWhere('serial_number', 'like', '%' . $this->search . '%')
                    ->orWhere('id_logger', 'like', '%' . $this->search . '%')
                    ->orWhere('tanggal_masuk_gudang', 'like', '%' . $this->search . '%')
                    ->orWhereHas('produksiProdukJadi.dataProdukJadi', fn($q) => $q->where('nama_produk', 'like', '%' . $this->search . '%'))
                    ->orWhereHas('produkJadi', fn($q) => $q->where('nama_produk', 'like', '%' . $this->search . '%'))
                    ->orWhereHas('produkSample', fn($q) => $q->where('nama_produk_sample', 'like', '%' . $this->search . '%')
                        ->orWhere('kode_produk_sample', 'like', '%' . $this->search . '%'))
                    ->orWhereHas('qc1', fn($q) => $q->where('kode_qc', 'like', '%' . $this->search . '%'))
                    ->orWhereHas('qc2', fn($q) => $q->where('kode_qc', 'like', '%' . $this->search . '%'));
            })
            ->orderBy('created_at', 'desc')
            // Unit yang disimpan bersamaan waktunya sama; tanpa id urutannya acak.
            ->orderBy('id')
            ->paginate(10);

        return view('livewire.quality.qc-produk-jadi-table', [
            'qcList' => $qcList,
        ]);
    }
}
