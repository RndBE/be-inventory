<?php

namespace App\Livewire;

use App\Helpers\SatuanBahanHelper;
use App\Models\Bahan;
use Livewire\Component;
use App\Models\Produksi;
use App\Models\Pengajuan;
use App\Models\BahanRetur;
use App\Models\BahanRusak;
use App\Models\BahanKeluar;
use App\Models\PurchaseDetail;
use App\Models\BahanSetengahjadiDetails;
use App\Models\ProdukJadiDetails;
use Illuminate\Support\Collection;

class EditBahanKeluarCart extends Component
{
    public $cart = [];
    public $qty = [];

    /**
     * Angka qty dalam satuan yang dipakai saat mengajukan, per item.
     *
     * `$qty` selalu satuan ledger — untuk bahan batangan berarti cm — dan itu
     * yang dipakai menghitung subtotal dan mengalokasikan lot. Yang dibaca
     * orang di halaman ini justru satuan pengajuannya: yang diminta 10 batang
     * harus terbaca 10, bukan 6.000. Dua angka itu disimpan terpisah supaya
     * tampilan tidak mengubah angka yang dipakai berhitung.
     */
    public $qtyTampil = [];

    /**
     * Satuan pengajuan per item: 'batang', 'cm', atau null untuk bahan biasa.
     *
     * Diambil dari `bahan_keluar_details.satuan_input` yang direkam saat
     * pengajuan dibuat. Baris lama yang dibuat sebelum kolom itu ada bernilai
     * null, dan angkanya diperlakukan sebagai satuan ledger — sama seperti
     * bagian aplikasi yang lain.
     */
    public $satuanInput = [];
    public $jml_bahan = [];
    public $details = [];
    public $details_raw = [];
    public $subtotals = [];
    public $totalharga = 0;
    public $editingItemId = 0;
    public $bahanKeluarId;
    public $bahanKeluarDetails = [];
    public $bahanRusak = [];
    public $bahanRetur = [];
    public $isFirstTimePengajuan = [];
    public $isBahanReturPending = [];
    public $pendingReturCount = [];
    public $isBahanRusakPending = [];
    public $pendingRusakCount = [];
    public $produksiStatus,$status;

    /**
     * Bahan per id (beserta unit), dimuat sekali per request.
     *
     * Dulu setiap baris memanggil Bahan::find di tiga tempat (mount,
     * loadProduksi, dan view) - pengajuan 214 baris jadi 640 query hanya
     * untuk membaca bahan yang sama. Tidak disimpan sebagai properti publik
     * supaya tidak ikut diserialisasi Livewire.
     *
     * @var array<int, \App\Models\Bahan|null>
     */
    protected $memoBahan = [];

    /**
     * Lot pembelian bersisa per bahan_id, urut FIFO (tgl_masuk), dimuat
     * sekali per request untuk semua bahan di pengajuan ini.
     *
     * @var array<int, \Illuminate\Support\Collection>|null
     */
    protected $memoLotPembelian = null;

    /**
     * Item yang stoknya ada tetapi subtotalnya Rp 0, dikunci per id item.
     *
     * Approval tidak lagi menolak subtotal Rp 0 (lot berharga Rp 0 itu sah,
     * misalnya jasa gratis karena ganti rugi vendor). Daftar ini dipakai untuk
     * menampilkan peringatan supaya harga yang lupa diisi tetap terlihat oleh
     * Purchasing sebelum menyetujui.
     */
    public $itemHargaNol = [];

    protected $listeners = [
        'bahanSelected' => 'addToCart',
        'bahanSetengahJadiSelected' => 'addToCart'
    ];

    public $bahanKeluars = [];

    public function mount($bahanKeluarId)
    {
        $this->bahanKeluarId = $bahanKeluarId;
        $bahanKeluar = BahanKeluar::findOrFail($bahanKeluarId);
        $this->status = $bahanKeluar->status;
        $this->loadProduksi();

        foreach ($this->bahanKeluarDetails as $detail) {
            $bahanId = $detail['bahan_id'] ?? null;
            $produkId = $detail['produk_id'] ?? null;
            $produkJadisId = $detail['produk_jadis_id'] ?? null;
            $requestedQty = $detail['qty'] ?? 0;

            // Tentukan apakah menggunakan bahan_id atau produk_id
            $finalId = $bahanId ?? $produkId ?? $produkJadisId;
            if (!$finalId) {
                continue; // Lewati jika tidak ada ID yang valid
            }

            $panjangStandar = SatuanBahanHelper::panjangStandar($detail['panjang_standar'] ?? null);
            $satuanInput = $detail['satuan_input'] ?? null;

            // Baris yang dibuat sebelum bahannya jadi bahan batangan menyimpan
            // jumlah barang, bukan cm - waktu itu memang belum ada satuan cm,
            // dan `satuan_input`-nya kosong karena kolomnya belum dipakai.
            // Angkanya dinaikkan ke cm di sini supaya sisa stok, subtotal, dan
            // alokasi lot memakai satuan yang sama dengan ledger. Tanpa ini,
            // permintaan 10 batang akan memotong stok 10 cm saja.
            //
            // Hanya untuk baris lama. Pengajuan dari halaman Edit (proyek,
            // produksi, dst.) sudah menyimpan cm tetapi `satuan_input`-nya ikut
            // kosong; kalau dikalikan lagi, 824 cm terbaca 824 batang dan
            // dipotong ke seluruh sisa stok (kasus KBK-02733, 11 Des 2026).
            if ($panjangStandar && $satuanInput === null && $this->barisSebelumSatuanCm($detail)) {
                $requestedQty = SatuanBahanHelper::keSatuanDasar(
                    $requestedQty,
                    SatuanBahanHelper::SATUAN_BATANG,
                    $panjangStandar
                );
                $satuanInput = SatuanBahanHelper::SATUAN_BATANG;
            }

            if ($produkId !== null) {
                $bahanSetengahjadiDetails = BahanSetengahjadiDetails::where('id', $produkId)
                    ->where('sisa', '>', 0)
                    ->with(['bahanSetengahjadi' => function ($query) {
                        $query->orderBy('tgl_masuk', 'asc');
                    }])->get();

                if ($bahanSetengahjadiDetails->isNotEmpty()) {
                    $totalAvailable = $bahanSetengahjadiDetails->sum('sisa');
                    $this->qty[$produkId] = $totalAvailable > 0 ? min($requestedQty, $totalAvailable) : $requestedQty;
                    $this->updateUnitPriceAndSubtotalBahanSetengahJadi($produkId, $this->qty[$produkId], $bahanSetengahjadiDetails);
                }
            }elseif ($produkJadisId !== null) {
                $produkJadisDetails = ProdukJadiDetails::where('id', $produkJadisId)
                    ->where('sisa', '>', 0)
                    ->with(['ProdukJadis' => function ($query) {
                        $query->orderBy('tgl_masuk', 'asc');
                    }])->get();

                if ($produkJadisDetails->isNotEmpty()) {
                    $totalAvailable = $produkJadisDetails->sum('sisa');
                    $this->qty[$produkJadisId] = $totalAvailable > 0 ? min($requestedQty, $totalAvailable) : $requestedQty;
                    $this->updateUnitPriceAndSubtotalProdukJadi($produkJadisId, $this->qty[$produkJadisId], $produkJadisDetails);
                }
            } else {
                // Cek stok di purchase details jika bahan_id digunakan
                $item = $this->bahanById($bahanId);

                if ($item) {
                    $purchaseDetails = $this->lotPembelian($bahanId);

                    $totalAvailable = $purchaseDetails->sum('sisa');
                    $this->qty[$finalId] = $totalAvailable > 0 ? min($requestedQty, $totalAvailable) : $requestedQty;
                    $this->updateUnitPriceAndSubtotal($finalId, $this->qty[$finalId], $purchaseDetails);
                }
            }

            // Dihitung dari qty yang sudah dipotong sisa stok, bukan dari
            // `qty_input` yang tersimpan: kalau permintaannya dipangkas karena
            // stok kurang, angka yang tampil harus ikut turun.
            $this->satuanInput[$finalId] = $satuanInput;
            $this->qtyTampil[$finalId] = SatuanBahanHelper::dariSatuanDasar(
                $this->qty[$finalId] ?? 0,
                $satuanInput,
                $panjangStandar
            );

            if (($this->qty[$finalId] ?? 0) > 0
                && !empty($this->details[$finalId])
                && (float) ($this->subtotals[$finalId] ?? 0) == 0.0
            ) {
                $namaItem = $detail['bahan']->nama_bahan ?? $detail['bahan']->nama_produk ?? 'Item #' . $finalId;
                if (!empty($detail['serial_number'])) {
                    $namaItem .= ' (' . $detail['serial_number'] . ')';
                }
                $this->itemHargaNol[$finalId] = $namaItem;
            }
        }

        $this->calculateTotalHarga();
    }



    /**
     * Batas waktu pengajuan yang angkanya masih jumlah batang.
     *
     * Bahan batangan dikonversi ke cm mulai 20 Okt 2026 (UTC, sama dengan
     * kolom created_at). Pengajuan setelah itu selalu menyimpan cm.
     */
    public const BATAS_PENGAJUAN_SATUAN_BATANG = '2026-10-20 00:00:00';

    protected function barisSebelumSatuanCm(array $detail): bool
    {
        $dibuat = $detail['created_at'] ?? null;

        // Tanpa tanggal tidak bisa dipastikan; anggap cm supaya stok tidak
        // pernah terkuras karena salah kali.
        return $dibuat !== null && $dibuat < self::BATAS_PENGAJUAN_SATUAN_BATANG;
    }

    public function loadProduksi()
    {
        $produksi = BahanKeluar::with('bahanKeluarDetails')->find($this->bahanKeluarId);

        if ($produksi) {
            $this->produksiStatus = $produksi->status;
            $this->muatBahan($produksi->bahanKeluarDetails->pluck('bahan_id')->filter()->all());
            $stokPerBahan = $this->stokPembelianPerBahan(
                $produksi->bahanKeluarDetails->pluck('bahan_id')->filter()->all()
            );
            foreach ($produksi->bahanKeluarDetails as $detail) {
                $bahan = null;
                $bahanId = $detail->bahan_id;
                $produkId = $detail->produk_id;
                $produkJadisId = $detail->produk_jadis_id;
                $stok = 0;
                if (!empty($detail->bahan_id)) {
                    // Jika bahan_id tersedia, cari di tabel Bahan
                    $bahan = $this->bahanById($detail->bahan_id);
                    $stok = $stokPerBahan[$detail->bahan_id] ?? 0;
                } elseif (!empty($detail->produk_id)) {
                    // Jika produk_id tersedia, cari di bahanSetengahjadiDetails
                    $bahan = BahanSetengahjadiDetails::find($detail->produk_id);
                    $stok = BahanSetengahjadiDetails::where('id', $detail->produk_id)->sum('sisa');
                }elseif (!empty($detail->produk_jadis_id)) {
                    // Jika produk_id tersedia, cari di bahanSetengahjadiDetails
                    $bahan = ProdukJadiDetails::find($detail->produk_jadis_id);
                    $stok = ProdukJadiDetails::where('id', $detail->produk_jadis_id)->sum('sisa');
                }

                $this->bahanKeluarDetails[] = [
                    'bahan' => $bahan,
                    'bahan_id' => $bahanId,  // Simpan bahan_id agar tidak hilang
                    'produk_id' => $produkId, // Simpan produk_id agar tidak hilang
                    'produk_jadis_id' => $produkJadisId,
                    'qty' => $detail->qty,
                    // Satuan pengajuan dan panjang standar ikut dibawa ke view
                    // supaya kolom qty bisa ditampilkan dalam satuan yang dipakai
                    // saat mengajukan, lengkap dengan panjang cm-nya.
                    'satuan_input' => $detail->satuan_input,
                    'created_at' => $detail->created_at ? $detail->created_at->toDateTimeString() : null,
                    'panjang_standar' => $bahan?->panjang_standar,
                    'stok' => $stok,
                    'jml_bahan' => $detail->jml_bahan,
                    'used_materials' => $detail->used_materials ?? 0,
                    'sub_total' => $detail->sub_total,
                    'serial_number' => $detail->serial_number,
                    'details' => json_decode($detail->details, true),
                ];
            }
        }
    }

    protected function saveCartToSession()
    {
        session()->put('cartItems', $this->getCartItemsForStorage());
    }

    public function calculateSubTotal($itemId)
    {
        $unitPrice = isset($this->details[$itemId]) ? intval($this->details[$itemId]) : 0;
        $qty = isset($this->qty[$itemId]) ? intval($this->qty[$itemId]) : 0;
        $this->subtotals[$itemId] = $unitPrice * $qty;
        $this->calculateTotalHarga();
    }


    public function calculateTotalHarga()
    {
        $this->totalharga = array_sum($this->subtotals);
    }

    public function formatToRupiah($itemId)
    {
        $this->details[$itemId] = intval(str_replace(['.', ' '], '', $this->details_raw[$itemId]));
        $this->details_raw[$itemId] = $this->details[$itemId];
        $this->calculateSubTotal($itemId);
        $this->editingItemId = null;
    }

    protected function updateUnitPriceAndSubtotalBahanSetengahJadi($itemId, $qty, $bahanSetengahjadiDetails)
    {
        $remainingQty = $qty;
        $totalPrice = 0;
        $this->details[$itemId] = [];

        foreach ($bahanSetengahjadiDetails as $bahanSetengahjadiDetail) {
            if ($remainingQty <= 0) break;

            $availableQty = $bahanSetengahjadiDetail->sisa;

            if ($availableQty > 0) {
                $toTake = min($availableQty, $remainingQty);
                $totalPrice += $toTake * $bahanSetengahjadiDetail->unit_price;

                $this->details[$itemId][] = [
                    'kode_transaksi' => $bahanSetengahjadiDetail->kode_transaksi,
                    'qty' => $toTake,
                    'unit_price' => $bahanSetengahjadiDetail->unit_price
                ];
                $remainingQty -= $toTake;
            }
        }

        $this->subtotals[$itemId] = $totalPrice;
    }

    protected function updateUnitPriceAndSubtotalProdukJadi($itemId, $qty, $produkJadisDetails)
    {
        $remainingQty = $qty;
        $totalPrice = 0;
        $this->details[$itemId] = [];

        foreach ($produkJadisDetails as $produkJadisDetail) {
            if ($remainingQty <= 0) break;

            $availableQty = $produkJadisDetail->sisa;

            if ($availableQty > 0) {
                $toTake = min($availableQty, $remainingQty);
                $totalPrice += $toTake * $produkJadisDetail->unit_price;

                $this->details[$itemId][] = [
                    'kode_transaksi' => $produkJadisDetail->kode_transaksi,
                    'qty' => $toTake,
                    'unit_price' => $produkJadisDetail->unit_price
                ];
                $remainingQty -= $toTake;
            }
        }

        $this->subtotals[$itemId] = $totalPrice;
    }

    protected function updateUnitPriceAndSubtotal($itemId, $qty, $purchaseDetails)
    {
        $remainingQty = $qty;
        $totalPrice = 0;
        $this->details[$itemId] = [];

        foreach ($purchaseDetails as $purchaseDetail) {
            if ($remainingQty <= 0) break;

            $availableQty = $purchaseDetail->sisa;

            if ($availableQty > 0) {
                $toTake = min($availableQty, $remainingQty);
                $totalPrice += $toTake * $purchaseDetail->unit_price;

                $this->details[$itemId][] = [
                    'kode_transaksi' => $purchaseDetail->purchase->kode_transaksi,
                    'qty' => $toTake,
                    'unit_price' => $purchaseDetail->unit_price
                ];
                $remainingQty -= $toTake;
            }
        }

        $this->subtotals[$itemId] = $totalPrice;
    }

    public function saveUnitPrice($itemId)
    {
        $this->formatToRupiah($itemId);
    }


    public function getCartItemsForStorage()
    {
        $grandTotal = 0;
        $bahanKeluarDetails = [];

        foreach ($this->bahanKeluarDetails as $item) {
            $bahanId = $item['bahan_id'] ?? null;
            $produkId = $item['produk_id'] ?? null;
            $produkJadisId = $item['produk_jadis_id'] ?? null;
            $finalId = $bahanId ?? $produkId ?? $produkJadisId;

            if (!$finalId) {
                continue; // Lewati jika tidak ada ID yang valid
            }

            $usedMaterials = $this->qty[$finalId] ?? 0;
            if ($usedMaterials <= 0) {
                continue;
            }

            $totalPrice = 0;
            $details = [];
            $serialNumber = $item['serial_number'] ?? null; // Ambil serial number

            if ($produkId !== null) {
                // Ambil stok dari bahan setengah jadi
                $bahanSetengahjadiDetails = BahanSetengahjadiDetails::where('id', $produkId)
                    ->where('sisa', '>', 0)
                    ->with(['bahanSetengahjadi' => function ($query) {
                        $query->orderBy('tgl_masuk', 'asc');
                    }])->get();

                foreach ($bahanSetengahjadiDetails as $detail) {
                    if ($usedMaterials <= 0) break;

                    $availableQty = $detail->sisa;
                    if ($availableQty > 0) {
                        $toTake = min($availableQty, $usedMaterials);
                        $details[] = [
                            'kode_transaksi' => $detail->bahanSetengahjadi->kode_transaksi,
                            'serial_number' => $serialNumber, // Tambahkan serial number
                            'qty' => $toTake,
                            'unit_price' => $detail->unit_price,
                        ];

                        $totalPrice += $toTake * $detail->unit_price;
                        $usedMaterials -= $toTake;
                    }
                }
            }elseif ($produkJadisId !== null) {
                // Ambil stok dari bahan setengah jadi
                $produkJadisDetails = ProdukJadiDetails::where('id', $produkJadisId)
                    ->where('sisa', '>', 0)
                    ->with(['ProdukJadis' => function ($query) {
                        $query->orderBy('tgl_masuk', 'asc');
                    }])->get();

                foreach ($produkJadisDetails as $detail) {
                    if ($usedMaterials <= 0) break;

                    $availableQty = $detail->sisa;
                    if ($availableQty > 0) {
                        $toTake = min($availableQty, $usedMaterials);
                        $details[] = [
                            'kode_transaksi' => $detail->ProdukJadis->kode_transaksi,
                            'serial_number' => $serialNumber, // Tambahkan serial number
                            'qty' => $toTake,
                            'unit_price' => $detail->unit_price,
                        ];

                        $totalPrice += $toTake * $detail->unit_price;
                        $usedMaterials -= $toTake;
                    }
                }
            } else {
                // Ambil stok dari purchase details
                $purchaseDetails = $this->lotPembelian($bahanId);

                foreach ($purchaseDetails as $detail) {
                    if ($usedMaterials <= 0) break;

                    $availableQty = $detail->sisa;
                    if ($availableQty > 0) {
                        $toTake = min($availableQty, $usedMaterials);
                        $details[] = [
                            'kode_transaksi' => $detail->purchase->kode_transaksi,
                            'serial_number' => $serialNumber, // Tambahkan serial number
                            'qty' => $toTake,
                            'unit_price' => $detail->unit_price,
                        ];
                        $totalPrice += $toTake * $detail->unit_price;
                        $usedMaterials -= $toTake;
                    }
                }
            }

            // Tambahkan ke array bahan keluar
            $bahanKeluarDetails[] = [
                'bahan_id' => $bahanId,
                'produk_id' => $produkId,
                'produk_jadis_id' => $produkJadisId,
                'serial_number' => $serialNumber, // Tambahkan serial number
                'qty' => $this->qty[$finalId] ?? 0,
                'jml_bahan' => $item['jml_bahan'],
                'details' => $details,
                'sub_total' => $totalPrice,
            ];
        }

        return $bahanKeluarDetails;
    }




    /**
     * Bahan untuk satu baris, dari peta yang dimuat sekali per request.
     */
    public function bahanById($bahanId)
    {
        if (!$bahanId) {
            return null;
        }

        if (!array_key_exists($bahanId, $this->memoBahan)) {
            $this->muatBahan([$bahanId]);
        }

        return $this->memoBahan[$bahanId] ?? null;
    }

    /**
     * Muat bahan (dengan unit) yang belum ada di peta dalam satu query.
     */
    protected function muatBahan(array $bahanIds): void
    {
        $belum = array_values(array_diff(array_unique(array_map('intval', $bahanIds)), array_keys($this->memoBahan)));
        if (empty($belum)) {
            return;
        }

        $ditemukan = Bahan::with('dataUnit')->whereIn('id', $belum)->get()->keyBy('id');
        foreach ($belum as $id) {
            $this->memoBahan[$id] = $ditemukan->get($id);
        }
    }

    /**
     * Total sisa stok pembelian per bahan, satu query untuk semua bahan.
     *
     * @return array<int, int|float>
     */
    protected function stokPembelianPerBahan(array $bahanIds): array
    {
        $bahanIds = array_values(array_unique($bahanIds));
        if (empty($bahanIds)) {
            return [];
        }

        return PurchaseDetail::whereIn('bahan_id', $bahanIds)
            ->groupBy('bahan_id')
            ->selectRaw('bahan_id, SUM(sisa) as total_sisa')
            ->pluck('total_sisa', 'bahan_id')
            ->all();
    }

    /**
     * Lot pembelian bersisa untuk satu bahan, urut FIFO.
     *
     * Query dan urutannya sama dengan yang dulu dijalankan per baris; bedanya
     * semua bahan di pengajuan ini dimuat sekaligus, beserta transaksinya
     * (kode_transaksi), lalu dipakai bersama oleh mount dan isi form.
     */
    public function lotPembelian($bahanId): Collection
    {
        if ($this->memoLotPembelian === null) {
            $bahanIds = collect($this->bahanKeluarDetails)->pluck('bahan_id')->filter()->unique()->values()->all();
            $this->memoLotPembelian = [];

            if (!empty($bahanIds)) {
                $this->memoLotPembelian = PurchaseDetail::whereIn('bahan_id', $bahanIds)
                    ->where('sisa', '>', 0)
                    ->join('purchases', 'purchase_details.purchase_id', '=', 'purchases.id')
                    ->orderBy('purchases.tgl_masuk', 'asc')
                    ->orderBy('purchase_details.id', 'asc')
                    ->select('purchase_details.*', 'purchases.tgl_masuk')
                    ->with('purchase')
                    ->get()
                    ->groupBy('bahan_id')
                    ->all();
            }
        }

        if (!isset($this->memoLotPembelian[$bahanId])) {
            // Bahan yang tidak ada di daftar awal (mis. baris baru): pakai
            // query satu bahan seperti sebelumnya.
            $this->memoLotPembelian[$bahanId] = PurchaseDetail::where('bahan_id', $bahanId)
                ->where('sisa', '>', 0)
                ->join('purchases', 'purchase_details.purchase_id', '=', 'purchases.id')
                ->orderBy('purchases.tgl_masuk', 'asc')
                ->orderBy('purchase_details.id', 'asc')
                ->select('purchase_details.*', 'purchases.tgl_masuk')
                ->with('purchase')
                ->get();
        }

        return $this->memoLotPembelian[$bahanId];
    }

    public function render()
    {
        $produksiTotal = array_sum(array_column($this->bahanKeluarDetails, 'sub_total'));

        return view('livewire.edit-bahan-keluar-cart', [
            'cartItems' => $this->cart,
            'bahanKeluarDetails' => $this->bahanKeluarDetails,
            'produksiTotal' => $produksiTotal,
        ]);
    }
}
