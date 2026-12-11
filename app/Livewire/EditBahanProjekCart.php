<?php

namespace App\Livewire;

use App\Helpers\SatuanBahanHelper;
use App\Livewire\Concerns\MemilihSatuanBahan;
use App\Livewire\Concerns\MemilihSatuanReturRusak;
use App\Models\Bahan;
use App\Models\Projek;
use Livewire\Component;
use App\Models\Produksi;
use App\Models\BahanRetur;
use App\Models\BahanRusak;
use App\Models\BahanKeluar;
use App\Models\ProjekDetails;
use App\Models\PurchaseDetail;
use App\Models\BahanSetengahjadiDetails;

class EditBahanProjekCart extends Component
{
    use MemilihSatuanReturRusak;

    // Nama asli dari trait disimpan supaya versi di kelas ini bisa memakainya
    // sebagai cadangan, setelah peta panjang standar diperiksa lebih dulu.
    use MemilihSatuanBahan {
        panjangStandarUntuk as panjangStandarDariKeranjang;
    }

    /**
     * Panjang standar per item, termasuk baris yang sudah tersimpan.
     *
     * Trait MemilihSatuanBahan membaca panjang standar dari `$cart`, sedangkan
     * di halaman edit `$cart` hanya berisi baris yang baru ditambahkan pada
     * sesi ini — baris lama datang dari `$projekDetails`. Peta ini menutup
     * selisih itu supaya baris lama juga dapat pilihan satuan.
     */
    public $panjangStandarItem = [];

    public $cart = [];
    public $qty = [];
    public $jml_bahan = [];
    public $details = [];
    public $details_raw = [];
    public $subtotals = [];
    public $totalharga = 0;
    public $editingItemId = 0;
    public $projekId;
    public $projekDetails = [];
    public $bahanRusak = [];
    public $bahanRetur = [];
    public $isFirstTimePengajuan = [];
    public $isBahanReturPending = [];
    public $pendingReturCount = [];
    public $isBahanRusakPending = [];
    public $pendingRusakCount = [];
    public $produksiStatus;
    public $pesanBatasQty = [];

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

        foreach ($this->projekDetails as $detail) {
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
    }


    public function loadProduksi()
    {
        $produksi = Projek::with('projekDetails')->find($this->projekId);

        if ($produksi) {
            $this->produksiStatus = $produksi->status;

            foreach ($produksi->projekDetails as $detail) {

                $this->projekDetails[] = [
                    'bahan_id' => $detail->bahan_id ?? null,
                    'produk_id' => $detail->produk_id ?? null,
                    'jml_bahan' => $detail->jml_bahan,
                    'used_materials' => $detail->used_materials ?? 0,
                    'sub_total' => $detail->sub_total,
                    'serial_number' => $detail->serial_number ?? null,
                    'details' => json_decode($detail->details, true),
                ];
            }

            $this->muatPanjangStandar();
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
     * Satu query untuk semua baris, bukan satu query per baris. Baris produk
     * setengah jadi tidak punya konsep batang, jadi tidak ikut dipetakan.
     * Satuan awalnya batang sama seperti baris baru, karena pemakaian satu
     * batang utuh jauh lebih sering daripada potongan.
     */
    protected function muatPanjangStandar(): void
    {
        $bahanIds = collect($this->projekDetails)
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



    public function loadBahanKeluar()
    {
        $existingBahanKeluar = BahanKeluar::where('projek_id', $this->projekId)->exists();
        $this->isFirstTimePengajuan = !$existingBahanKeluar;

        $this->bahanKeluars = BahanKeluar::with('bahanKeluarDetails.dataBahan')
            ->where('status', 'Belum disetujui')
            ->where('projek_id', $this->projekId)
            ->get();

        $this->pendingReturCount = BahanRetur::where('projek_id', $this->projekId)
            ->where('status', 'Belum disetujui')
            ->count();

        $this->pendingRusakCount = BahanRusak::where('projek_id', $this->projekId)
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

        // Cek apakah item sudah ada di projekDetails
        $itemExists = collect($this->projekDetails)->first(function ($item) use ($bahan) {
            return ($item['bahan_id'] ?? null) === ($bahan->bahan_id ?? null) &&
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
            'bahan_id' => $bahan->bahan_id ?? null,
            'produk_id' => $bahan->produk_id ?? null,
            'serial_number' => $bahan->serial_number ?? null,
            'nama_bahan' => $bahan->nama,
            'stok' => $bahan->stok,
            'stok_label' => SatuanBahanHelper::format($totalAvailable, $panjangStandar, $bahan->unit ?? null),
            'unit' => $bahan->unit,
            'panjang_standar' => $panjangStandar,
            'newly_added' => true
        ];
        $this->qty[$itemId] = null;
        $this->setelSatuanAwal($itemId, $panjangStandar);
        $this->subtotals[$itemId] = property_exists($bahan, 'unit_price') ? $bahan->unit_price : 0;

        // Tambahkan bahan ke `projekDetails`
        $this->projekDetails[] = [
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
        // Harga ledger untuk bahan batangan adalah harga per cm, jadi yang
        // dikalikan harus angka satuan dasar, bukan jumlah batang yang diketik.
        $qty = $this->qtyDasar($itemId);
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
     * Jenis baris (bahan/produk) dicari dari projekDetails karena qty
     * dikunci oleh id saja.
     */
    public function updatedQty($value, $key)
    {
        $itemId = (int) $key;
        $adalahBahan = collect($this->projekDetails)
            ->contains(fn ($d) => (int) ($d['bahan_id'] ?? 0) === $itemId);

        $this->updateQuantity($adalahBahan ? 'bahan' : 'produk', $itemId);
    }

    public function updateQuantity($type, $itemId)
    {
        $requestedQty = $this->qty[$itemId] ?? 0;
        if ($type==='produk') {
            // Cek di bahan setengah jadi details
            $bahanSetengahjadiDetails = BahanSetengahjadiDetails::where('id', $itemId)
                ->where('sisa', '>', 0)
                ->with(['bahanSetengahjadi' => function ($query) {
                    $query->orderBy('tgl_masuk', 'asc');
                }])->get();

                $totalAvailable = $bahanSetengahjadiDetails->sum('sisa');
                $this->qty[$itemId] = $this->batasiQtyInput($itemId, $requestedQty, $totalAvailable);
        } else {
            // Cek di purchase details untuk bahan biasa
            $purchaseDetails = PurchaseDetail::where('bahan_id', $itemId)
                ->where('sisa', '>', 0)
                ->with(['purchase' => function ($query) {
                    $query->orderBy('tgl_masuk', 'asc');
                }])->get();

                // Pembatasan dilakukan di satuan dasar: sisa stok tersimpan
                // dalam cm, sedangkan yang diketik bisa jadi jumlah batang.
                // `$this->qty` sendiri tetap menyimpan angka apa adanya.
                $totalAvailable = $purchaseDetails->sum('sisa');
                $this->qty[$itemId] = $this->batasiQtyInput($itemId, $requestedQty, $totalAvailable);
        }

        // Kalau angka dipotong karena melebihi stok, beri tahu user supaya
        // tidak mengira angka yang diketik yang dipakai.
        if ($requestedQty !== null && $requestedQty !== ''
            && (float) $this->qty[$itemId] < (float) $requestedQty) {
            $this->pesanBatasQty[$itemId] = 'Melebihi stok, dibatasi maks '
                . rtrim(rtrim(number_format((float) $this->qty[$itemId], 2, ',', '.'), '0'), ',')
                . ' ' . $this->labelSatuanUntuk($itemId) . '.';
        } else {
            unset($this->pesanBatasQty[$itemId]);
        }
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

        // Hapus dari projekDetails
        $this->projekDetails = array_filter($this->projekDetails, function ($detail) use ($itemId) {
            return ($detail['bahan_id'] ?? $detail['produk_id']) != $itemId;
        });

        // Reset array index
        $this->cart = array_values($this->cart);
        $this->projekDetails = array_values($this->projekDetails);

        session()->flash('message', 'Item berhasil dihapus.');
    }






    // public function decreaseQuantityPerPrice($type, $itemId, $unitPrice)
    // {
    //     foreach ($this->projekDetails as &$detail) {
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
        foreach ($this->projekDetails as &$detail) {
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
    //     foreach ($this->projekDetails as &$detail) {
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
        foreach ($this->projekDetails as &$detail) {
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

    //     // Kembalikan qty ke projekDetails
    //     foreach ($this->projekDetails as &$detail) {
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

    //     // Kembalikan qty ke projekDetails
    //     foreach ($this->projekDetails as &$detail) {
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
        $projekDetails = [];

        foreach ($this->projekDetails as $item) {
            // Ambil bahan_id atau produk_id langsung dari array
            $bahanId = $item['bahan_id'] ?? null;
            $produkId = $item['produk_id'] ?? null;

            // Pilih ID yang valid
            $itemId = $bahanId ?? $produkId;

            // Lewati jika tidak ada ID yang valid
            if (!$itemId) {
                continue;
            }

            // Angka yang dipotong dari stok selalu satuan dasar, sedangkan
            // `$this->qty` menyimpan angka apa adanya yang diketik user.
            $usedMaterials = $this->qtyDasar($itemId);

            if ($usedMaterials <= 0) {
                continue;
            }

            $totalPrice = 0;
            $details = [];

            $projekDetails[] = [
                // 'id' => $itemId,
                'bahan_id' => $bahanId,
                'produk_id' => $produkId,
                'qty' => $usedMaterials,
                // Jejak satuan input untuk riwayat dan cetakan. Tidak ada
                // perhitungan stok yang boleh mengambil angka dari sini.
                'qty_input' => $this->qty[$itemId] ?? 0,
                'satuan_input' => $this->panjangStandarUntuk($itemId) ? $this->satuanUntuk($itemId) : null,
                'jml_bahan' => $this->jml_bahan[$itemId] ?? 0,
                'details' => $details,
                'serial_number' => $item['serial_number'] ?? null,
                'sub_total' => $totalPrice,
            ];
        }
        return $projekDetails;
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
                'sub_total' => $this->qtyDasarBarisRusak($index) * ($rusak['unit_price'] ?? 0),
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
                'sub_total' => $this->qtyDasarBarisRetur($index) * ($retur['unit_price'] ?? 0),
            ];
        }

        return $bahanRetur;
    }

    public function updateRusakQty($id, $unitPrice, $newQty)
    {
        $parsedQty = floatval(str_replace(',', '.', $newQty));
        $maxQty = 0;

        // Loop projekDetails untuk bahan_id / produk_id
        foreach ($this->projekDetails as $detail) {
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

        // Loop projekDetails untuk bahan_id / produk_id
        foreach ($this->projekDetails as $detail) {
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
        $produksiTotal = array_sum(array_column($this->projekDetails, 'sub_total'));

        return view('livewire.edit-bahan-projek-cart', [
            'cartItems' => $this->cart,
            'projekDetails' => $this->projekDetails,
            'produksiTotal' => $produksiTotal,
            'bahanRusak' => $this->bahanRusak,
            'bahanRetur' => $this->bahanRetur,
        ]);
    }
}
