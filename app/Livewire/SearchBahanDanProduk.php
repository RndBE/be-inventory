<?php

namespace App\Livewire;

use App\Models\Bahan;
use Livewire\Component;
use Livewire\WithPagination;
use App\Models\ProdukJadiDetails;
use Illuminate\Support\Collection;
use Illuminate\Pagination\Paginator;
use App\Models\BahanSetengahjadiDetails;
use App\Models\ProdukJadis;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Models\ProdukJadi;

class SearchBahanDanProduk extends Component
{
    use WithPagination;

    public $query = '';
    public $search_results;
    public $how_many;
    public $selectedIndex = -1;
    protected $queryString = ['query'];
    public $perPage = 12;

    public function mount()
    {
        $this->search_results = collect();  // Lebih baik menggunakan collect() untuk koleksi kosong
    }

    public function updatedSearch()
    {
        $this->resetPage();
    }

    public function selectBahan($bahanId, $type)
    {
        if ($type === 'setengahjadi') {
            $bahanSetengahJadiDetail = BahanSetengahjadiDetails::with('bahanSetengahjadi')
                ->find($bahanId);

            if ($bahanSetengahJadiDetail) {
                $bahanSetengahJadiData = (object) [
                    'produk_id' => $bahanSetengahJadiDetail->id,
                    'nama' => $bahanSetengahJadiDetail->nama_bahan,
                    'serial_number' => $bahanSetengahJadiDetail->serial_number,
                    'stok' => $bahanSetengahJadiDetail->sisa,
                    'unit' => 'Pcs',
                    'type' => 'setengahjadi',
                    'bahan_setengahjadi_details_id' => $bahanSetengahJadiDetail->id,
                ];

                // dd($bahanSetengahJadiDetail);

                $this->dispatch('bahanSetengahJadiSelected', $bahanSetengahJadiData);
            }
        } elseif ($type === 'jadi') {
            $produkJadiDetail = ProdukJadiDetails::with('dataProduk')
                ->find($bahanId);

            if ($produkJadiDetail) {
                $produkJadiData = (object) [
                    'produk_jadis_id' => $produkJadiDetail->id,
                    'nama' => $produkJadiDetail->nama_produk,
                    'serial_number' => $produkJadiDetail->serial_number,
                    'stok' => $produkJadiDetail->sisa,
                    'unit' => 'Pcs',
                    'type' => 'jadi',
                    'produk_jadi_details_id' => $produkJadiDetail->id,
                ];

                $this->dispatch('produkJadiSelected', $produkJadiData);
            }
        } else {
            $bahan = Bahan::with('dataUnit', 'purchaseDetails')
                ->find($bahanId);

            if ($bahan) {
                $bahanData = (object) [
                    'bahan_id' => $bahan->id,
                    'nama' => $bahan->nama_bahan,
                    'kode' => $bahan->kode_bahan,
                    'stok' => $bahan->purchaseDetails->sum('sisa'),
                    // Bahan batangan menyimpan stoknya dalam cm, jadi angka
                    // mentahnya menyesatkan kalau dibaca sebagai jumlah barang.
                    // Null berarti bahan biasa dan tampilannya tidak berubah.
                    'stok_label' => $bahan->panjang_standar
                        ? $bahan->formatQty($bahan->purchaseDetails->sum('sisa'))
                        : null,
                    'unit' => $bahan->dataUnit->nama ?? 'N/A',
                    'type' => 'bahan',
                ];

                $this->dispatch('bahanSelected', $bahanData);
            }
        }
    }

    public function render()
    {
        // Ambil data dari tabel Bahan
        $bahanResults = Bahan::with('dataUnit', 'purchaseDetails', 'suppliers')
            ->where('status', 'Digunakan')
            ->whereHas('jenisBahan', function ($query) {
                $query->where('nama', '!=', 'Produksi');
            })
            ->when($this->query, function ($query) {
                $query->where('nama_bahan', 'like', '%' . $this->query . '%')
                    ->orWhere('kode_bahan', 'like', '%' . $this->query . '%');
            })
            ->get()
            ->map(function ($bahan) {
                return [
                    'type' => 'bahan',
                    'id' => $bahan->id,
                    'nama' => $bahan->nama_bahan,
                    'gambar' => $bahan->gambar,
                    'kode' => $bahan->kode_bahan,
                    'penempatan' => $bahan->penempatan ?? '-',
                    'supplier' => $bahan->suppliers->isNotEmpty() ? $bahan->suppliers->pluck('nama')->implode(', ') : '-',
                    'stok' => $bahan->purchaseDetails->sum('sisa'),
                    // Bahan batangan menyimpan stoknya dalam cm, jadi angka
                    // mentahnya menyesatkan kalau dibaca sebagai jumlah barang.
                    // Null berarti bahan biasa dan tampilannya tidak berubah.
                    // Dipakai kartu hasil pencarian untuk memisahkan jumlah
                    // batang dari sisa potongan; lihat komponen chip-stok.
                    'panjang_standar' => $bahan->panjang_standar,
                    'stok_label' => $bahan->panjang_standar
                        ? $bahan->formatQty($bahan->purchaseDetails->sum('sisa'))
                        : null,
                    'unit' => optional($bahan->dataUnit)->nama ?? '-',
                ];
            });

        // Bahan Setengah Jadi
        // Kode dan gambar diambil dari master bahan yang namanya sama. Dulu
        // itu dua query per baris; sekarang dua subquery di query yang sama,
        // dengan kondisi yang persis sama (`nama_bahan = ...` limit 1).
        $bahanSetengahJadiResults = BahanSetengahjadiDetails::with('bahanSetengahjadi', 'dataBahan.dataUnit')
            ->addSelect([
                'kode_bahan_master' => Bahan::select('kode_bahan')
                    ->whereColumn('bahan.nama_bahan', 'bahan_setengahjadi_details.nama_bahan')
                    ->limit(1),
                'gambar_bahan_master' => Bahan::select('gambar')
                    ->whereColumn('bahan.nama_bahan', 'bahan_setengahjadi_details.nama_bahan')
                    ->limit(1),
            ])
            ->where('sisa', '>', 0)
            ->when($this->query, function ($query) {
                $query->where('nama_bahan', 'like', '%' . $this->query . '%')
                    ->orWhere('serial_number', 'like', '%' . $this->query . '%')
                    ->orWhereIn('nama_bahan', function ($sub) {
                        $sub->select('nama_bahan')
                            ->from('bahan')
                            ->where('kode_bahan', 'like', '%' . $this->query . '%');
                    });
            })
            ->get()
            ->map(function ($bahanSetengahJadiDetail) {

                $kodeBahan = $bahanSetengahJadiDetail->kode_bahan_master;
                $gambarBahan = $bahanSetengahJadiDetail->gambar_bahan_master;

                return [
                    'type' => 'setengahjadi',
                    'id' => $bahanSetengahJadiDetail->id,
                    'nama' => $bahanSetengahJadiDetail->nama_bahan,
                    'gambar' => $gambarBahan ?? null,
                    'serial_number' => $bahanSetengahJadiDetail->serial_number ?? '-',
                    'kode' => $kodeBahan ?? '-',
                    'stok' => $bahanSetengahJadiDetail->sisa,
                    'unit' => 'Pcs',
                ];
            });

        // Produk Jadi
        // Sama seperti di atas: kode dari master produk jadi lewat subquery,
        // dan rantai relasi untuk gambar dimuat sekaligus, bukan per baris.
        $produkJadiResults = ProdukJadiDetails::with('dataProduk', 'ProdukJadis.qcProdukJadi.produkJadi')
            ->addSelect([
                'kode_bahan_master' => ProdukJadi::select('kode_bahan')
                    ->whereColumn('produk_jadi.nama_produk', 'produk_jadi_details.nama_produk')
                    ->limit(1),
            ])
            ->where('sisa', '>', 0)
            ->when($this->query, function ($query) {
                $query->where('nama_produk', 'like', '%' . $this->query . '%')
                    ->orWhere('serial_number', 'like', '%' . $this->query . '%')
                    ->orWhereIn('nama_produk', function ($sub) {
                        $sub->select('nama_produk')
                            ->from('produk_jadi')
                            ->where('kode_bahan', 'like', '%' . $this->query . '%');
                    });
            })
            ->get()
            ->map(function ($produkJadiDetail) {

                $kodeBahan = $produkJadiDetail->kode_bahan_master;

                return [
                    'type' => 'jadi',
                    'id' => $produkJadiDetail->id,
                    'nama' => $produkJadiDetail->nama_produk,
                    'gambar' => $produkJadiDetail->ProdukJadis->qcProdukJadi->produkJadi->gambar ?? null,
                    'serial_number' => $produkJadiDetail->serial_number ?? '-',
                    'kode' => $kodeBahan ?? '-',
                    'stok' => $produkJadiDetail->sisa,
                    'unit' => 'Pcs',
                ];
            });

        // Gabungkan semua hasil
        $merged = collect()
            ->merge($bahanResults)
            ->merge($bahanSetengahJadiResults)
            ->merge($produkJadiResults)
            ->sortBy('nama')
            ->values();

        // Manual pagination
        $currentPage = LengthAwarePaginator::resolveCurrentPage();
        $totalPages = ceil($merged->count() / $this->perPage);

        if ($currentPage > $totalPages && $totalPages > 0) {
            $currentPage = $totalPages;
        }

        $items = $merged->slice(($currentPage - 1) * $this->perPage, $this->perPage)->all();

        $paginated = new LengthAwarePaginator(
            $items,
            $merged->count(),
            $this->perPage,
            $currentPage,
            ['path' => request()->url(), 'query' => request()->query()]
        );

        return view('livewire.search-bahan-dan-produk', [
            'bahanList' => $paginated,
        ]);
    }

}
