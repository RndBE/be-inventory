<?php

namespace App\Livewire;

use App\Helpers\SatuanBahanHelper;
use App\Livewire\Concerns\MemilihSatuanBahan;
use App\Livewire\Concerns\MemilihSatuanReturRusak;
use App\Models\Bahan;
use App\Models\Projek;
use Livewire\Component;
use App\Models\Produksi;
use App\Models\ProjekRnd;
use App\Models\BahanRetur;
use App\Models\BahanRusak;
use App\Models\BahanKeluar;
use App\Models\PurchaseDetail;
use App\Models\BahanSetengahjadiDetails;
use App\Models\ProjekRndDetails;

class EditBahanProjekRndCart extends Component
{
    use MemilihSatuanReturRusak;

    // Nama asli dari trait disimpan supaya versi di kelas ini bisa memakainya
    // sebagai cadangan, setelah peta panjang standar diperiksa lebih dulu.
    use MemilihSatuanBahan {
        panjangStandarUntuk as panjangStandarDariKeranjang;
    }

    public $cart = [];
    public $qty = [];
    public $jml_bahan = [];
    public $details = [];
    public $details_raw = [];
    public $subtotals = [];
    public $pendingDetails = [];
    public $pendingSubtotals = [];
    public $keterangan_penanggungjawab = [];
    public $totalharga = 0;
    public $editingItemId = 0;
    public $projekId;
    public $projekRndDetails = [];
    public $bahanRusak = [];
    public $bahanRetur = [];
    public $isFirstTimePengajuan = [];
    public $isBahanReturPending = [];
    public $pendingReturCount = [];
    public $isBahanRusakPending = [];
    public $pendingRusakCount = [];
    public $projekRndStatus;

    /**
     * Panjang standar per item, termasuk baris yang sudah tersimpan.
     *
     * Trait MemilihSatuanBahan membaca panjang standar dari `$cart`, sedangkan
     * di halaman edit `$cart` hanya berisi baris yang baru ditambahkan pada
     * sesi ini — baris lama datang dari `$projekRndDetails`. Peta ini menutup
     * selisih itu supaya baris lama juga dapat pilihan satuan.
     */
    public $panjangStandarItem = [];

    protected $listeners = [
        'bahanSelected' => 'addToCart',
        'bahanSetengahJadiSelected' => 'addToCart'
    ];

    public $bahanKeluars = [];

    public function mount($projekId)
    {
        $this->projekId = $projekId;
        $this->loadProduksi();
        $this->loadBahanKeluar();

        foreach ($this->projekRndDetails as $detail) {
            // Input qty tidak lagi memakai atribut value, jadi nilai awalnya
            // harus ada di state supaya kolom tetap menampilkan 0 dan lolos
            // validasi `required` seperti sebelumnya.
            $idBaris = $detail['bahan_id'] ?? $detail['produk_id'] ?? null;
            if ($idBaris && ! isset($this->qty[$idBaris])) {
                $this->qty[$idBaris] = 0;
            }

            // Simpan bahan_id jika tersedia
            if (!empty($detail['bahan_id'])) {
                $this->jml_bahan[$detail['bahan_id']] = $detail['jml_bahan'] ?? 0;
            }

            // Simpan produk_id jika tersedia
            if (!empty($detail['produk_id'])) {
                $this->jml_bahan[$detail['produk_id']] = $detail['jml_bahan'] ?? 0;
            }
        }


        $details = ProjekRndDetails::where('projek_rnd_id', $this->projekId)->get();

        foreach ($details as $d) {
            if (!empty($d->bahan_id)) {
                $this->keterangan_penanggungjawab[$d->bahan_id] = $d->keterangan_penanggungjawab;
                // $this->qty[$d->bahan_id] = $d->qty;
            }

            if (!empty($d->produk_id)) {
                $this->keterangan_penanggungjawab[$d->produk_id] = $d->keterangan_penanggungjawab;
                // $this->qty[$d->produk_id] = $d->qty;
            }
        }
    }

    /**
     * Panjang standar item: peta dulu, keranjang sebagai cadangan.
     */
    public function panjangStandarUntuk($itemId): ?int
    {
        if (array_key_exists($itemId, $this->panjangStandarItem)) {
            return SatuanBahanHelper::panjangStandar($this->panjangStandarItem[$itemId]);
        }

        return $this->panjangStandarDariKeranjang($itemId);
    }

    /**
     * Isi peta panjang standar untuk semua baris bahan yang sudah tersimpan.
     *
     * Satu query untuk semua baris, bukan satu query per baris. Satuan awalnya
     * batang sama seperti baris baru, karena pemakaian satu batang utuh jauh
     * lebih sering daripada potongan.
     */
    protected function muatPanjangStandar(): void
    {
        $bahanIds = collect($this->projekRndDetails)
            ->pluck('bahan_id')
            ->filter()
            ->unique();

        if ($bahanIds->isEmpty()) {
            return;
        }

        foreach (Bahan::whereIn('id', $bahanIds)->pluck('panjang_standar', 'id') as $bahanId => $panjang) {
            $panjangStandar = SatuanBahanHelper::panjangStandar($panjang);
            $this->panjangStandarItem[$bahanId] = $panjangStandar;

            if (! isset($this->satuan[$bahanId])) {
                $this->setelSatuanAwal($bahanId, $panjangStandar);
            }
        }
    }

    public function loadProduksi()
    {
        $projekRnd = ProjekRnd::with('projekRndDetails')->find($this->projekId);

        if ($projekRnd) {
            $this->projekRndStatus = $projekRnd->status;

            foreach ($projekRnd->projekRndDetails as $detail) {

                $this->projekRndDetails[] = [
                    'bahan_id' => $detail->bahan_id ?? null,
                    'produk_id' => $detail->produk_id ?? null,
                    'jml_bahan' => $detail->jml_bahan,
                    'used_materials' => $detail->used_materials ?? 0,
                    'sub_total' => $detail->sub_total,
                    'serial_number' => $detail->serial_number ?? null,
                    'details' => json_decode($detail->details, true),
                    'keterangan_penanggungjawab' => $detail->keterangan_penanggungjawab ?? '',
                ];

                $id = $detail->bahan_id ?? $detail->produk_id;
                $this->keterangan_penanggungjawab[$id] =
                    $detail->keterangan_penanggungjawab ?? '';
            }

            $this->muatPanjangStandar();
        }
    }

    public function loadBahanKeluar()
    {
        $existingBahanKeluar = BahanKeluar::where('projek_rnd_id', $this->projekId)->exists();
        $this->isFirstTimePengajuan = !$existingBahanKeluar;

        $this->bahanKeluars = BahanKeluar::with('bahanKeluarDetails.dataBahan')
            ->where('status', 'Belum disetujui')
            ->where('projek_rnd_id', $this->projekId)
            ->get();

        $this->pendingReturCount = BahanRetur::where('projek_rnd_id', $this->projekId)
            ->where('status', 'Belum disetujui')
            ->count();

        $this->pendingRusakCount = BahanRusak::where('projek_rnd_id', $this->projekId)
            ->where('status', 'Belum disetujui')
            ->count();

        $this->isBahanReturPending = $this->pendingReturCount > 0;
        $this->isBahanRusakPending = $this->pendingRusakCount > 0;
    }

    public function addToCart($bahan)
    {
        if (is_array($bahan)) {
            $bahan = (object)$bahan;
        }

        // Tentukan ID yang akan digunakan
        $itemId = !empty($bahan->produk_id) ? $bahan->produk_id : $bahan->bahan_id;
        if (!$itemId) {
            session()->flash('error', 'ID bahan atau produk tidak ditemukan.');
            return;
        }

        $existingApprovedItem = collect($this->projekRndDetails)->first(function ($item) use ($bahan) {
            return empty($item['newly_added']) &&
                ($item['bahan_id'] ?? null) === ($bahan->bahan_id ?? null) &&
                ($item['produk_id'] ?? null) === ($bahan->produk_id ?? null);
        });

        if ($existingApprovedItem) {
            session()->flash('error', 'Bahan sudah ada. Isi qty tambahan pada baris bahan tersebut.');
            return;
        }

        // Cek duplikat hanya untuk bahan yang baru ditambahkan di sesi edit ini.
        $itemExists = collect($this->projekRndDetails)->first(function ($item) use ($bahan) {
            return !empty($item['newly_added']) &&
                ($item['bahan_id'] ?? null) === ($bahan->bahan_id ?? null) &&
                ($item['produk_id'] ?? null) === ($bahan->produk_id ?? null);
        });

        if ($itemExists) {
            session()->flash('error', 'Bahan atau produk sudah ada di keranjang.');
            return;
        }

        // Periksa ketersediaan bahan
        $totalAvailable = 0;
        if (!empty($bahan->produk_id)) {
            // Cek di bahan setengah jadi details
            $bahanSetengahjadiDetails = BahanSetengahjadiDetails::where('id', $bahan->produk_id)
                ->where('sisa', '>', 0)
                ->with(['bahanSetengahjadi' => function ($query) {
                    $query->orderBy('tgl_masuk', 'asc');
                }])->get();
            $totalAvailable = $bahanSetengahjadiDetails->sum('sisa');
        } else {
            // Cek di purchase details untuk bahan biasa
            $purchaseDetails = PurchaseDetail::where('bahan_id', $bahan->bahan_id)
                ->where('sisa', '>', 0)
                ->with(['purchase' => function ($query) {
                    $query->orderBy('tgl_masuk', 'asc');
                }])->get();
            $totalAvailable = $purchaseDetails->sum('sisa');
        }

        if ($totalAvailable <= 0) {
            session()->flash('error', 'Sisa bahan tidak tersedia.');
            return;
        }

        // Bahan setengah jadi tidak punya konsep batang, jadi panjang standar
        // hanya dibaca untuk bahan biasa. Nilainya dilekatkan di item keranjang
        // supaya baris tabel bisa memutuskan perlu tidaknya pilihan satuan
        // tanpa query ulang tiap render.
        $panjangStandar = empty($bahan->produk_id)
            ? SatuanBahanHelper::panjangStandar(Bahan::find($bahan->bahan_id ?? null))
            : null;
        $this->panjangStandarItem[$itemId] = $panjangStandar;

        // Tambahkan bahan ke keranjang
        $this->cart[] = (object)[
            'id' => $itemId,
            'panjang_standar' => $panjangStandar,
            'stok_label' => SatuanBahanHelper::format($totalAvailable, $panjangStandar, $bahan->unit ?? null),
            'bahan_id' => $bahan->bahan_id ?? null,
            'produk_id' => $bahan->produk_id ?? null,
            'serial_number' => $bahan->serial_number ?? null,
            'nama_bahan' => $bahan->nama,
            'stok' => $bahan->stok,
            'unit' => $bahan->unit,
            'newly_added' => true
        ];
        $this->qty[$itemId] = null;
        $this->setelSatuanAwal($itemId, $panjangStandar);
        $this->subtotals[$itemId] = property_exists($bahan, 'unit_price') ? $bahan->unit_price : 0;

        // Tambahkan bahan ke `projekRndDetails`
        $this->projekRndDetails[] = [
            'bahan_id' => $bahan->bahan_id ?? null,
            'produk_id' => $bahan->produk_id ?? null,
            'serial_number' => $bahan->serial_number ?? null,
            'qty' => null,
            'jml_bahan' => 0,
            'sub_total' => 0,
            'details' => [],
            'newly_added' => true,
        ];

        // Hitung total harga
        $this->totalharga = array_sum($this->subtotals);
        $this->saveCartToSession();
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

    /**
     * Dipanggil Livewire setiap qty.* berubah (lewat debounce di input),
     * menggantikan wire:keyup yang mengirim request di setiap ketukan.
     */
    public function updatedQty($value, $key)
    {
        $itemId = (int) $key;
        $adalahBahan = collect($this->projekRndDetails)
            ->contains(fn ($d) => (int) ($d['bahan_id'] ?? 0) === $itemId);

        $this->updateQuantity($adalahBahan ? 'bahan' : 'produk', $itemId);
    }

    public function updateQuantity($type, $itemId)
    {
        $requestedQty = $this->qty[$itemId] ?? 0;
        if ($type === 'produk') {
            // Cek di bahan setengah jadi details
            $bahanSetengahjadiDetails = BahanSetengahjadiDetails::where('id', $itemId)
                ->where('sisa', '>', 0)
                ->with(['bahanSetengahjadi' => function ($query) {
                    $query->orderBy('tgl_masuk', 'asc');
                }])
                ->orderByRaw('(select tgl_masuk from bahan_setengahjadis where bahan_setengahjadis.id = bahan_setengahjadi_details.bahan_setengahjadi_id) ASC')
                ->get();

            $totalAvailable = $bahanSetengahjadiDetails->sum('sisa');
            $this->qty[$itemId] = $this->batasiQtyInput($itemId, $requestedQty, $totalAvailable);
            // Alokasi lot memotong `sisa` yang tersimpan dalam satuan dasar,
            // jadi yang dikirim ke sini angka hasil konversinya.
            $this->updateDetailPrice($itemId, $this->qtyDasar($itemId), $bahanSetengahjadiDetails);
        } else {
            // Cek di purchase details untuk bahan biasa
            $purchaseDetails = PurchaseDetail::where('bahan_id', $itemId)
                ->where('sisa', '>', 0)
                ->with(['purchase' => function ($query) {
                    $query->orderBy('tgl_masuk', 'asc');
                }])
                ->orderByRaw('(select tgl_masuk from purchases where purchases.id = purchase_details.purchase_id) ASC')
                ->get();

            $totalAvailable = $purchaseDetails->sum('sisa');
            // Pembatasan dilakukan di satuan dasar: sisa stok tersimpan dalam
            // cm, sedangkan yang diketik bisa jadi jumlah batang.
            $this->qty[$itemId] = $this->batasiQtyInput($itemId, $requestedQty, $totalAvailable);
            $this->updateDetailPrice($itemId, $this->qtyDasar($itemId), $purchaseDetails);
        }
    }

    protected function updateDetailPrice($itemId, $qty, $stockDetails)
    {
        $remainingQty = (float) $qty;
        $totalPrice = 0;
        $details = [];

        foreach ($stockDetails as $stockDetail) {
            if ($remainingQty <= 0) {
                break;
            }

            $availableQty = (float) ($stockDetail->sisa ?? 0);
            if ($availableQty <= 0) {
                continue;
            }

            $toTake = min($availableQty, $remainingQty);
            $unitPrice = (float) ($stockDetail->unit_price ?? 0);
            $totalPrice += $toTake * $unitPrice;

            $details[] = [
                'kode_transaksi' => $stockDetail->purchase->kode_transaksi
                    ?? $stockDetail->bahanSetengahjadi->kode_transaksi
                    ?? null,
                'qty' => $toTake,
                'unit_price' => $unitPrice,
                'serial_number' => $stockDetail->serial_number ?? null,
            ];

            $remainingQty -= $toTake;
        }

        foreach ($this->projekRndDetails as &$detail) {
            $currentId = $detail['bahan_id'] ?? $detail['produk_id'] ?? null;
            if ($currentId != $itemId) {
                continue;
            }

            if (!empty($detail['newly_added'])) {
                $detail['qty'] = $qty;
                $detail['details'] = $details;
                $detail['sub_total'] = $totalPrice;
            }
            break;
        }

        unset($detail);
        $this->pendingDetails[$itemId] = $details;
        $this->pendingSubtotals[$itemId] = $totalPrice;
        $this->subtotals[$itemId] = $totalPrice;
        $this->calculateTotalHarga();
    }

    public function saveUnitPrice($itemId)
    {
        $this->formatToRupiah($itemId);
    }

    public function removeItem($itemId)
    {
        // Hapus dari cart
        $this->cart = array_filter($this->cart, function ($item) use ($itemId) {
            return $item->id != $itemId;
        });

        // Hapus dari projekRndDetails
        $this->projekRndDetails = array_filter($this->projekRndDetails, function ($detail) use ($itemId) {
            return ($detail['bahan_id'] ?? $detail['produk_id']) != $itemId;
        });

        // Reset array index
        $this->cart = array_values($this->cart);
        $this->projekRndDetails = array_values($this->projekRndDetails);

        session()->flash('message', 'Item berhasil dihapus.');
    }



    // public function decreaseQuantityPerPrice($type, $itemId, $unitPrice)
    // {
    //     foreach ($this->projekRndDetails as &$detail) {
    //         $bahanId = $detail['bahan_id'] ?? null;
    //         $produkId = $detail['produk_id'] ?? null;

    //         // Tentukan ID berdasarkan tipe (bahan atau produk)
    //         $currentId = ($type === 'bahan') ? $bahanId : (($type === 'produk') ? $produkId : null);
    //         // dd($currentId);
    //         // Jika tidak ada ID yang cocok, lanjutkan ke iterasi berikutnya
    //         if ($currentId !== $itemId) {
    //             continue;
    //         }

    //         foreach ($detail['details'] as &$d) {
    //             if ($d['unit_price'] === $unitPrice && $d['qty'] > 0) {
    //                 $found = false;

    //                 // Cek apakah item sudah ada dalam bahanRusak atau produkRusak
    //                 foreach ($this->bahanRusak as &$rusak) {
    //                     if (
    //                         (($type === 'bahan' && isset($rusak['bahan_id']) && $rusak['bahan_id'] === $itemId) ||
    //                             ($type === 'produk' && isset($rusak['produk_id']) && $rusak['produk_id'] === $itemId)) &&
    //                         $rusak['unit_price'] === $unitPrice
    //                     ) {
    //                         $rusak['qty'] += 1;
    //                         $found = true;
    //                         break;
    //                     }
    //                 }

    //                 // Jika belum ada, tambahkan ke bahanRusak
    //                 if (!$found) {
    //                     $this->bahanRusak[] = [
    //                         'bahan_id' => ($type === 'bahan') ? $itemId : null,
    //                         'produk_id' => ($type === 'produk') ? $itemId : null,
    //                         'serial_number' => $detail['serial_number'] ?? null,
    //                         'qty' => 1,
    //                         'unit_price' => $unitPrice,

    //                     ];
    //                 }

    //                 // Kurangi qty, pastikan tidak negatif
    //                 $d['qty'] = max(0, $d['qty'] - 1);
    //                 $detail['sub_total'] = max(0, $detail['sub_total'] - $unitPrice);

    //                 break; // Hentikan iterasi setelah menemukan dan memperbarui item
    //             }
    //         }
    //         break; // Hentikan iterasi setelah menemukan detail yang sesuai
    //     }

    //     $this->calculateTotalHarga();
    // }
    public function decreaseQuantityPerPrice($type, $itemId, $unitPrice)
    {
        foreach ($this->projekRndDetails as &$detail) {
            $bahanId = $detail['bahan_id'] ?? null;
            $produkId = $detail['produk_id'] ?? null;

            $currentId = ($type === 'bahan') ? $bahanId : (($type === 'produk') ? $produkId : null);
            if ($currentId !== $itemId) {
                continue;
            }

            // ❌ Jika sudah ada di bahanRetur, jangan tambahkan ke bahanRusak
            foreach ($this->bahanRetur as $retur) {
                if (
                    ($type === 'bahan' && isset($retur['bahan_id']) && $retur['bahan_id'] === $itemId) ||
                    ($type === 'produk' && isset($retur['produk_id']) && $retur['produk_id'] === $itemId)
                ) {
                    session()->flash('error', 'Item ini sudah masuk daftar retur dan tidak bisa ditandai rusak.');
                    return; // langsung keluar
                }
            }

            // Cek apakah item sudah ada dalam bahanRusak
            $alreadyExists = false;
            foreach ($this->bahanRusak as $rusak) {
                if (
                    ($type === 'bahan' && isset($rusak['bahan_id']) && $rusak['bahan_id'] === $itemId) ||
                    ($type === 'produk' && isset($rusak['produk_id']) && $rusak['produk_id'] === $itemId)
                ) {
                    $alreadyExists = true;
                    break;
                }
            }

            // Jika belum ada, tambahkan ke bahanRusak
            if (!$alreadyExists) {
                $this->bahanRusak[] = [
                    'bahan_id' => ($type === 'bahan') ? $itemId : null,
                    'produk_id' => ($type === 'produk') ? $itemId : null,
                    'unit_price' => $unitPrice,
                    'serial_number' => $detail['serial_number'] ?? null,
                
                    // cm sebagai default: yang dikembalikan dari proyek umumnya
                    // potongan sisa, bukan batang utuh.
                    'satuan' => $this->satuanAwalBaris(null),
                ];
            }

            break; // Hentikan iterasi setelah item ditemukan dan diproses
        }

        // Tidak perlu update qty atau hitung ulang harga
    }

    // public function returQuantityPerPrice($type, $itemId, $unitPrice)
    // {
    //     foreach ($this->projekRndDetails as &$detail) {
    //         $bahanId = $detail['bahan_id'] ?? null;
    //         $produkId = $detail['produk_id'] ?? null;

    //         // Tentukan ID berdasarkan tipe (bahan atau produk)
    //         $currentId = ($type === 'bahan') ? $bahanId : (($type === 'produk') ? $produkId : null);
    //         // dd($currentId);
    //         // Jika tidak ada ID yang cocok, lanjutkan ke iterasi berikutnya
    //         if ($currentId !== $itemId) {
    //             continue;
    //         }

    //         foreach ($detail['details'] as &$d) {
    //             if ($d['unit_price'] === $unitPrice && $d['qty'] > 0) {
    //                 $found = false;

    //                 // Cek apakah item sudah ada dalam bahanRusak atau produkRusak
    //                 foreach ($this->bahanRetur as &$retur) {
    //                     if (
    //                         (($type === 'bahan' && isset($retur['bahan_id']) && $retur['bahan_id'] === $itemId) ||
    //                             ($type === 'produk' && isset($retur['produk_id']) && $retur['produk_id'] === $itemId)) &&
    //                         $retur['unit_price'] === $unitPrice
    //                     ) {
    //                         $retur['qty'] += 1;
    //                         $found = true;
    //                         break;
    //                     }
    //                 }

    //                 // Jika belum ada, tambahkan ke bahanRetur
    //                 if (!$found) {
    //                     $this->bahanRetur[] = [
    //                         'bahan_id' => ($type === 'bahan') ? $itemId : null,
    //                         'produk_id' => ($type === 'produk') ? $itemId : null,
    //                         'serial_number' => $detail['serial_number'] ?? null,
    //                         'qty' => 1,
    //                         'unit_price' => $unitPrice,

    //                     ];
    //                 }

    //                 // Kurangi qty, pastikan tidak negatif
    //                 $d['qty'] = max(0, $d['qty'] - 1);
    //                 $detail['sub_total'] = max(0, $detail['sub_total'] - $unitPrice);

    //                 break; // Hentikan iterasi setelah menemukan dan memperbarui item
    //             }
    //         }
    //         break; // Hentikan iterasi setelah menemukan detail yang sesuai
    //     }

    //     $this->calculateTotalHarga();
    // }
    public function returQuantityPerPrice($type, $itemId, $unitPrice)
    {
        foreach ($this->projekRndDetails as &$detail) {
            $bahanId = $detail['bahan_id'] ?? null;
            $produkId = $detail['produk_id'] ?? null;

            $currentId = ($type === 'bahan') ? $bahanId : (($type === 'produk') ? $produkId : null);
            if ($currentId !== $itemId) {
                continue;
            }

            // ❌ Jika sudah ada di bahan rusak, jangan tambahkan ke bahan retur
            foreach ($this->bahanRusak as $rusak) {
                if (
                    ($type === 'bahan' && isset($rusak['bahan_id']) && $rusak['bahan_id'] === $itemId) ||
                    ($type === 'produk' && isset($rusak['produk_id']) && $rusak['produk_id'] === $itemId)
                ) {
                    session()->flash('error', 'Item ini sudah masuk daftar bahan rusak dan tidak bisa diretur.');
                    return; // keluar langsung
                }
            }

            // Cek apakah item sudah ada dalam bahanRetur
            foreach ($this->bahanRetur as $retur) {
                if (
                    ($type === 'bahan' && isset($retur['bahan_id']) && $retur['bahan_id'] === $itemId) ||
                    ($type === 'produk' && isset($retur['produk_id']) && $retur['produk_id'] === $itemId)
                ) {
                    return; // sudah ada di bahanRetur, tidak perlu ditambahkan lagi
                }
            }

            // Tambahkan ke bahanRetur
            $this->bahanRetur[] = [
                'bahan_id' => ($type === 'bahan') ? $itemId : null,
                'produk_id' => ($type === 'produk') ? $itemId : null,
                'unit_price' => $unitPrice,
                'serial_number' => $detail['serial_number'] ?? null,
            
                // cm sebagai default: yang dikembalikan dari proyek umumnya
                // potongan sisa, bukan batang utuh.
                'satuan' => $this->satuanAwalBaris(null),
            ];

            break; // hentikan setelah ditambahkan
        }
    }

    // public function returnToProduction($type, $itemId, $unitPrice)
    // {
    //     foreach ($this->bahanRusak as $key => &$rusak) {
    //         // Pastikan bahan_id atau produk_id sesuai dengan tipe yang diberikan
    //         if (
    //             (($type === 'bahan' && isset($rusak['bahan_id']) && $rusak['bahan_id'] === $itemId) ||
    //             ($type === 'produk' && isset($rusak['produk_id']) && $rusak['produk_id'] === $itemId)) &&
    //             $rusak['unit_price'] === $unitPrice
    //         ) {
    //             // Kurangi qty, hapus jika qty == 0
    //             $rusak['qty'] -= 1;
    //             if ($rusak['qty'] <= 0) {
    //                 unset($this->bahanRusak[$key]);
    //             }
    //             break;
    //         }
    //     }

    //     // Kembalikan qty ke projekRndDetails
    //     foreach ($this->projekRndDetails as &$detail) {
    //         $bahanId = $detail['bahan_id'] ?? null;
    //         $produkId = $detail['produk_id'] ?? null;
    //         $currentId = ($type === 'bahan') ? $bahanId : (($type === 'produk') ? $produkId : null);

    //         if ($currentId === $itemId) {
    //             foreach ($detail['details'] as &$d) {
    //                 if ($d['unit_price'] === $unitPrice) {
    //                     $d['qty'] += 1;
    //                     $detail['sub_total'] += $unitPrice;
    //                     break;
    //                 }
    //             }
    //             break;
    //         }
    //     }

    //     $this->calculateTotalHarga();
    // }
    public function returnToProduction($type, $itemId, $unitPrice)
    {
        foreach ($this->bahanRusak as $key => $rusak) {
            $isMatch = false;

            if ($type === 'bahan' && isset($rusak['bahan_id']) && $rusak['bahan_id'] === $itemId) {
                $isMatch = true;
            } elseif ($type === 'produk' && isset($rusak['produk_id']) && $rusak['produk_id'] === $itemId) {
                $isMatch = true;
            }

            if ($isMatch && isset($rusak['unit_price']) && $rusak['unit_price'] === $unitPrice) {
                unset($this->bahanRusak[$key]);
                break;
            }
        }

        // Tidak perlu update projekDetails atau qty
        $this->calculateTotalHarga();
    }



    // public function returnReturToProduction($type, $itemId, $unitPrice)
    // {
    //     foreach ($this->bahanRetur as $key => &$retur) {
    //         // Pastikan bahan_id atau produk_id sesuai dengan tipe yang diberikan
    //         if (
    //             (($type === 'bahan' && isset($retur['bahan_id']) && $retur['bahan_id'] === $itemId) ||
    //             ($type === 'produk' && isset($retur['produk_id']) && $retur['produk_id'] === $itemId)) &&
    //             $retur['unit_price'] === $unitPrice
    //         ) {
    //             // Kurangi qty, hapus jika qty == 0
    //             $retur['qty'] -= 1;
    //             if ($retur['qty'] <= 0) {
    //                 unset($this->bahanRetur[$key]);
    //             }
    //             break;
    //         }
    //     }

    //     // Kembalikan qty ke projekRndDetails
    //     foreach ($this->projekRndDetails as &$detail) {
    //         $bahanId = $detail['bahan_id'] ?? null;
    //         $produkId = $detail['produk_id'] ?? null;
    //         $currentId = ($type === 'bahan') ? $bahanId : (($type === 'produk') ? $produkId : null);

    //         if ($currentId === $itemId) {
    //             foreach ($detail['details'] as &$d) {
    //                 if ($d['unit_price'] === $unitPrice) {
    //                     $d['qty'] += 1;
    //                     $detail['sub_total'] += $unitPrice;
    //                     break;
    //                 }
    //             }
    //             break;
    //         }
    //     }

    //     $this->calculateTotalHarga();
    // }
    public function returnReturToProduction($type, $itemId, $unitPrice)
    {
        foreach ($this->bahanRetur as $key => $retur) {
            $isMatch = false;

            if ($type === 'bahan' && isset($retur['bahan_id']) && $retur['bahan_id'] === $itemId) {
                $isMatch = true;
            } elseif ($type === 'produk' && isset($retur['produk_id']) && $retur['produk_id'] === $itemId) {
                $isMatch = true;
            }

            if ($isMatch && isset($retur['unit_price']) && $retur['unit_price'] === $unitPrice) {
                unset($this->bahanRetur[$key]);
                break;
            }
        }

        // Tidak perlu update projekDetails atau qty
        $this->calculateTotalHarga();
    }

    public function getCartItemsForStorage()
    {
        $grandTotal = 0;
        $projekRndDetails = [];

        foreach ($this->projekRndDetails as $item) {
            // Ambil bahan_id atau produk_id langsung dari array
            $bahanId = $item['bahan_id'] ?? null;
            $produkId = $item['produk_id'] ?? null;

            // Pilih ID yang valid
            $itemId = $bahanId ?? $produkId;

            // Lewati jika tidak ada ID yang valid
            if (!$itemId) {
                continue;
            }

            $usedMaterials = $this->qty[$itemId] ?? 0;

            if ($usedMaterials <= 0) {
                continue;
            }

            $totalPrice = $this->pendingSubtotals[$itemId] ?? $item['sub_total'] ?? 0;
            $details = $this->pendingDetails[$itemId] ?? $item['details'] ?? [];

            if (empty($details) || $totalPrice <= 0) {
                continue;
            }

            $projekRndDetails[] = [
                // 'id' => $itemId,
                'bahan_id' => $bahanId,
                'produk_id' => $produkId,
                // Dikirim dalam satuan dasar karena inilah angka yang dipotong
                // dari stok. Angka apa adanya yang diketik disimpan terpisah
                // untuk jejak dan tampilan riwayat.
                'qty' => $this->qtyDasar($itemId),
                'qty_input' => $this->qty[$itemId],
                'satuan_input' => $this->panjangStandarUntuk($itemId) ? $this->satuanUntuk($itemId) : null,
                'jml_bahan' => $this->jml_bahan[$itemId] ?? 0,
                'details' => $details,
                'serial_number' => $item['serial_number'] ?? null,
                'sub_total' => $totalPrice,
                'keterangan_penanggungjawab' => $this->keterangan_penanggungjawab[$itemId] ?? '',
            ];
        }
        return $projekRndDetails;
    }



    public function getCartItemsForBahanRusak()
    {
        $bahanRusak = [];

        foreach ($this->bahanRusak as $index => $rusak) {
            // Ambil ID berdasarkan apakah itu bahan atau produk
            $bahanId = $rusak['bahan_id'] ?? null;
            $produkId = $rusak['produk_id'] ?? null;

            // Jika keduanya null, lewati iterasi ini
            if ($bahanId === null && $produkId === null) {
                continue;
            }

            $bahanRusak[] = [
                'bahan_id' => $bahanId,
                'produk_id' => $produkId,
                'serial_number' => $rusak['serial_number'] ?? null,
                // `qty` dalam satuan dasar karena `unit_price` baris ini
                // harga per satuan dasar. Angka apa adanya yang diketik ikut
                // dikirim sebagai jejak, bukan untuk perhitungan.
                'qty' => $this->qtyDasarBarisRusak($index),
                'qty_input' => $rusak['qty'] ?? 0,
                'satuan_input' => $this->satuanTersimpanRusak($index),
                'unit_price' => $rusak['unit_price'] ?? 0,
                // 'sub_total' => $this->qtyDasarBarisRusak($index) * ($rusak['unit_price'] ?? 0),
                'sub_total' => $this->qtyDasarBarisRusak($index) * floatval(str_replace(',', '.', $rusak['unit_price'] ?? 0)),
            ];
        }

        return $bahanRusak;
    }

    public function getCartItemsForBahanRetur()
    {
        $bahanRetur = [];

        foreach ($this->bahanRetur as $index => $retur) {
            // Ambil ID berdasarkan apakah itu bahan atau produk
            $bahanId = $retur['bahan_id'] ?? null;
            $produkId = $retur['produk_id'] ?? null;

            // Jika keduanya null, lewati iterasi ini
            if ($bahanId === null && $produkId === null) {
                continue;
            }

            $bahanRetur[] = [
                'bahan_id' => $bahanId,
                'produk_id' => $produkId,
                'serial_number' => $retur['serial_number'] ?? null,
                // `qty` dalam satuan dasar karena `unit_price` baris ini
                // harga per satuan dasar. Angka apa adanya yang diketik ikut
                // dikirim sebagai jejak, bukan untuk perhitungan.
                'qty' => $this->qtyDasarBarisRetur($index),
                'qty_input' => $retur['qty'] ?? 0,
                'satuan_input' => $this->satuanTersimpanRetur($index),
                'unit_price' => $retur['unit_price'] ?? 0,
                // 'sub_total' => $this->qtyDasarBarisRetur($index) * ($retur['unit_price'] ?? 0),
                'sub_total' => $this->qtyDasarBarisRetur($index) * floatval(str_replace(',', '.', $retur['unit_price'] ?? 0)),
            ];
        }

        return $bahanRetur;
    }

    public function updateRusakQty($id, $unitPrice, $newQty)
    {
        $parsedQty = floatval(str_replace(',', '.', $newQty));
        $maxQty = 0;

        // Loop projekRndDetails untuk bahan_id / produk_id
        foreach ($this->projekRndDetails as $detail) {
            $match = false;

            // Cek apakah item adalah bahan
            if (isset($detail['bahan_id']) && $detail['bahan_id'] == $id) {
                $match = true;
            }

            // Cek apakah item adalah produk
            if (isset($detail['produk_id']) && $detail['produk_id'] == $id) {
                $match = true;
            }

            if ($match) {
                foreach ($detail['details'] as $d) {
                    if ($d['unit_price'] == $unitPrice) {
                        $maxQty += $d['qty']; // Hanya total dari unit_price yang cocok
                    }
                }
                break;
            }
        }

        // Validasi agar tidak melebihi qty pengambilan
        // Perbandingannya di satuan dasar: `$maxQty` dijumlahkan dari alokasi
        // lot yang tersimpan dalam cm, sedangkan yang diketik bisa jadi jumlah
        // batang. Angka yang disimpan kembali tetap dalam satuan input.
        $index = $this->indexRusak($id, $unitPrice);

        if ($index !== null && $this->qtyDasarBarisRusak($index, $parsedQty) > $maxQty) {
            $parsedQty = $this->maksInputRusak($index, $maxQty);
            session()->flash('error', 'Qty rusak tidak boleh melebihi jumlah pengambilan.');
        }

        // Update qty di bahanRusak
        foreach ($this->bahanRusak as &$rusak) {
            $match = false;

            if (
                (isset($rusak['bahan_id']) && $rusak['bahan_id'] == $id) ||
                (isset($rusak['produk_id']) && $rusak['produk_id'] == $id)
            ) {
                if (isset($rusak['unit_price']) && $rusak['unit_price'] == $unitPrice) {
                    $match = true;
                }
            }

            if ($match) {
                $rusak['qty'] = max(0, $parsedQty);
                break;
            }
        }

        $this->calculateTotalHarga();
    }

    public function updateReturQty($id, $unitPrice, $newQty)
    {
        $parsedQty = floatval(str_replace(',', '.', $newQty));
        $maxQty = 0;

        // Loop projekRndDetails untuk bahan_id / produk_id
        foreach ($this->projekRndDetails as $detail) {
            $match = false;

            // Cek apakah item adalah bahan
            if (isset($detail['bahan_id']) && $detail['bahan_id'] == $id) {
                $match = true;
            }

            // Cek apakah item adalah produk
            if (isset($detail['produk_id']) && $detail['produk_id'] == $id) {
                $match = true;
            }

            if ($match) {
                foreach ($detail['details'] as $d) {
                    if ($d['unit_price'] == $unitPrice) {
                        $maxQty += $d['qty']; // Hanya total dari unit_price yang cocok
                    }
                }
                break;
            }
        }

        // Validasi agar tidak melebihi qty pengambilan
        // Perbandingannya di satuan dasar: `$maxQty` dijumlahkan dari alokasi
        // lot yang tersimpan dalam cm, sedangkan yang diketik bisa jadi jumlah
        // batang. Angka yang disimpan kembali tetap dalam satuan input.
        $index = $this->indexRetur($id, $unitPrice);

        if ($index !== null && $this->qtyDasarBarisRetur($index, $parsedQty) > $maxQty) {
            $parsedQty = $this->maksInputRetur($index, $maxQty);
            session()->flash('error', 'Qty retur tidak boleh melebihi jumlah pengambilan.');
        }

        // Update qty di bahanRetur
        foreach ($this->bahanRetur as &$retur) {
            $match = false;

            if (
                (isset($retur['bahan_id']) && $retur['bahan_id'] == $id) ||
                (isset($retur['produk_id']) && $retur['produk_id'] == $id)
            ) {
                if (isset($retur['unit_price']) && $retur['unit_price'] == $unitPrice) {
                    $match = true;
                }
            }

            if ($match) {
                $retur['qty'] = max(0, $parsedQty);
                break;
            }
        }

        $this->calculateTotalHarga();
    }


    public function render()
    {
        $projekRndTotal = array_sum(array_column($this->projekRndDetails, 'sub_total'));

        return view('livewire.edit-bahan-projek-rnd-cart', [
            'cartItems' => $this->cart,
            'projekRndDetails' => $this->projekRndDetails,
            'produksiTotal' => $projekRndTotal,
            'bahanRusak' => $this->bahanRusak,
            'bahanRetur' => $this->bahanRetur,
        ]);
    }
}
