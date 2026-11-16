<?php

namespace Tests\Feature;

use App\Livewire\EditBahanKeluarCart;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Approval Bahan Keluar untuk lot berharga Rp 0.
 *
 * Lot Rp 0 itu sah (contoh nyata: jasa cutting gratis karena vendor mengganti
 * rugi kesalahan potong). Dulu approval Purchasing menganggap subtotal Rp 0
 * sama dengan stok kosong dan mengubah status jadi "Pengajuan Ulang". Sekarang
 * yang membatalkan approval hanya stok kosong, dan halaman approve menampilkan
 * peringatan untuk item Rp 0.
 *
 * Tabelnya dibuat sendiri di SQLite in-memory supaya database di .env tidak
 * tersentuh. BahanKeluarController::update tidak dipanggil langsung karena
 * butuh belasan tabel; kondisinya diperiksa dari sumbernya.
 */
class BahanKeluarHargaNolTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.harga_nol_uji' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ],
            'database.default' => 'harga_nol_uji',
        ]);

        DB::purge('harga_nol_uji');

        Schema::create('unit', function ($tabel) {
            $tabel->id();
            $tabel->string('nama');
            $tabel->timestamps();
        });

        Schema::create('bahan', function ($tabel) {
            $tabel->id();
            $tabel->string('nama_bahan');
            $tabel->unsignedBigInteger('unit_id')->nullable();
            $tabel->integer('panjang_standar')->nullable();
            $tabel->timestamps();
        });

        Schema::create('purchases', function ($tabel) {
            $tabel->id();
            $tabel->string('kode_transaksi');
            $tabel->dateTime('tgl_masuk')->nullable();
            $tabel->timestamps();
        });

        Schema::create('purchase_details', function ($tabel) {
            $tabel->id();
            $tabel->unsignedBigInteger('purchase_id')->nullable();
            $tabel->unsignedBigInteger('bahan_id');
            $tabel->integer('panjang_standar')->nullable();
            $tabel->decimal('qty', 15, 2)->default(0);
            $tabel->decimal('sisa', 15, 2)->default(0);
            $tabel->decimal('unit_price', 15, 4)->default(0);
            $tabel->decimal('sub_total', 15, 2)->default(0);
            $tabel->timestamps();
        });

        Schema::create('bahan_keluars', function ($tabel) {
            $tabel->id();
            $tabel->string('kode_transaksi')->nullable();
            $tabel->string('status')->nullable();
            $tabel->string('status_leader')->nullable();
            $tabel->timestamps();
        });

        Schema::create('bahan_keluar_details', function ($tabel) {
            $tabel->id();
            $tabel->unsignedBigInteger('bahan_keluar_id')->nullable();
            $tabel->unsignedBigInteger('bahan_id')->nullable();
            $tabel->unsignedBigInteger('produk_id')->nullable();
            $tabel->unsignedBigInteger('produk_jadis_id')->nullable();
            $tabel->string('serial_number')->nullable();
            $tabel->decimal('qty', 15, 2)->default(0);
            $tabel->decimal('qty_input', 15, 2)->nullable();
            $tabel->string('satuan_input', 20)->nullable();
            $tabel->decimal('jml_bahan', 15, 2)->default(0);
            $tabel->decimal('used_materials', 15, 2)->default(0);
            $tabel->text('details')->nullable();
            $tabel->decimal('sub_total', 15, 2)->default(0);
            $tabel->timestamps();
        });
    }

    /**
     * Satu pengajuan berisi jasa cutting (lot Rp 0) dan jasa laser (lot berharga),
     * meniru KBK - 02550 Prod.
     */
    private function pengajuan(): int
    {
        $unit = DB::table('unit')->insertGetId(['nama' => 'Pcs']);
        $cutting = DB::table('bahan')->insertGetId(['nama_bahan' => 'Jasa Cutting TWF', 'unit_id' => $unit]);
        $laser = DB::table('bahan')->insertGetId(['nama_bahan' => 'Jasa Laser UV', 'unit_id' => $unit]);

        $kbm = DB::table('purchases')->insertGetId(['kode_transaksi' => 'KBM - UJI', 'tgl_masuk' => '2026-11-13 00:00:00']);
        DB::table('purchase_details')->insert([
            ['purchase_id' => $kbm, 'bahan_id' => $cutting, 'qty' => 1, 'sisa' => 1, 'unit_price' => 0, 'sub_total' => 0],
            ['purchase_id' => $kbm, 'bahan_id' => $laser, 'qty' => 1, 'sisa' => 1, 'unit_price' => 25500, 'sub_total' => 25500],
        ]);

        $kbk = DB::table('bahan_keluars')->insertGetId([
            'kode_transaksi' => 'KBK - UJI',
            'status' => 'Belum disetujui',
            'status_leader' => 'Disetujui',
        ]);
        DB::table('bahan_keluar_details')->insert([
            ['bahan_keluar_id' => $kbk, 'bahan_id' => $cutting, 'qty' => 1, 'jml_bahan' => 1, 'details' => '[]'],
            ['bahan_keluar_id' => $kbk, 'bahan_id' => $laser, 'qty' => 1, 'jml_bahan' => 1, 'details' => '[]'],
        ]);

        return $kbk;
    }

    public function test_item_rp_0_yang_ada_stoknya_tetap_masuk_keranjang_approval(): void
    {
        $kbk = $this->pengajuan();

        $komponen = Livewire::test(EditBahanKeluarCart::class, ['bahanKeluarId' => $kbk]);

        $kiriman = collect($komponen->instance()->getCartItemsForStorage())->keyBy('bahan_id');
        $cutting = $kiriman[DB::table('bahan')->where('nama_bahan', 'Jasa Cutting TWF')->value('id')];

        $this->assertNotEmpty($cutting['details'], 'lot Rp 0 tetap dialokasikan');
        $this->assertEquals(0, $cutting['sub_total']);
        $this->assertEquals(1, $cutting['qty']);
    }

    public function test_halaman_approve_memberi_peringatan_untuk_item_rp_0_saja(): void
    {
        $kbk = $this->pengajuan();

        $komponen = Livewire::test(EditBahanKeluarCart::class, ['bahanKeluarId' => $kbk]);

        $this->assertSame(['Jasa Cutting TWF'], array_values($komponen->get('itemHargaNol')));
        $komponen->assertSee('Perhatian: ada item dengan harga Rp 0.')
            ->assertSee('Harga Rp 0');
    }

    public function test_item_yang_stoknya_kosong_tidak_dianggap_harga_rp_0(): void
    {
        $kbk = $this->pengajuan();
        DB::table('purchase_details')->update(['sisa' => 0]);

        $komponen = Livewire::test(EditBahanKeluarCart::class, ['bahanKeluarId' => $kbk]);

        $this->assertSame([], $komponen->get('itemHargaNol'));
        $komponen->assertDontSee('Perhatian: ada item dengan harga Rp 0.');
    }

    public function test_peringatan_rp_0_bisa_dibaca_dialog_konfirmasi_di_halaman_approve(): void
    {
        $kbk = $this->pengajuan();

        Livewire::test(EditBahanKeluarCart::class, ['bahanKeluarId' => $kbk])
            ->assertSeeHtml('data-harga-nol');

        $halaman = file_get_contents(resource_path('views/pages/bahan-keluars/edit.blade.php'));
        $this->assertStringContainsString('id="modalHargaNol"', $halaman);
        $this->assertStringContainsString("document.querySelector('[data-harga-nol]')", $halaman);
        // Tanpa item Rp 0 Simpan langsung submit, dengan item Rp 0 dialog dulu.
        $this->assertStringContainsString("formApprove.submit();\n                    return;", $halaman);
    }

    public function test_tanpa_item_rp_0_tidak_ada_penanda_untuk_dialog(): void
    {
        $kbk = $this->pengajuan();
        DB::table('purchase_details')->where('unit_price', 0)->update(['unit_price' => 5000]);

        Livewire::test(EditBahanKeluarCart::class, ['bahanKeluarId' => $kbk])
            ->assertDontSeeHtml('data-harga-nol');
    }

    public function test_nama_item_harga_nol_hanya_item_beralokasi_dengan_subtotal_nol(): void
    {
        $kbk = $this->pengajuan();
        $cutting = DB::table('bahan')->where('nama_bahan', 'Jasa Cutting TWF')->value('id');
        $laser = DB::table('bahan')->where('nama_bahan', 'Jasa Laser UV')->value('id');

        $method = new \ReflectionMethod(\App\Http\Controllers\BahanKeluarController::class, 'namaItemHargaNol');
        $method->setAccessible(true);
        $controller = new \App\Http\Controllers\BahanKeluarController();

        $alokasi = [['kode_transaksi' => 'KBM - UJI', 'qty' => 1, 'unit_price' => 0]];

        $hasil = $method->invoke($controller, [
            // Rp 0 dan stok teralokasi: perlu catatan.
            ['bahan_id' => $cutting, 'details' => $alokasi, 'sub_total' => 0],
            // Berharga: tidak perlu catatan.
            ['bahan_id' => $laser, 'details' => $alokasi, 'sub_total' => 25500],
            // Tanpa alokasi stok: sudah ditolak sebagai stok kosong, bukan urusan catatan.
            ['bahan_id' => $laser, 'details' => [], 'sub_total' => 0],
        ]);

        $this->assertSame(['Jasa Cutting TWF'], $hasil);
        $this->assertSame([], $method->invoke($controller, []));
    }

    public function test_catatan_wajib_dicek_sebelum_transaksi_dimulai(): void
    {
        $sumber = file_get_contents(app_path('Http/Controllers/BahanKeluarController.php'));

        $cek = strpos($sumber, "trim((string) \$request->input('kendala')) === ''");
        $transaksi = strpos($sumber, 'DB::beginTransaction(); // Mulai transaksi');

        $this->assertNotFalse($cek, 'cek catatan untuk item Rp 0 ada');
        $this->assertNotFalse($transaksi);
        $this->assertLessThan($transaksi, $cek, 'ditolak sebelum ada yang ditulis ke DB');

        // Halaman edit hanya menampilkan error bag; flash with('error') tidak terlihat.
        $blokGuard = substr($sumber, $cek, $transaksi - $cek);
        $this->assertStringContainsString('->withErrors([', $blokGuard);
        $this->assertStringNotContainsString("->with(\n                    'error'", $blokGuard);
    }

    public function test_peringatan_menyebut_catatan_wajib_diisi(): void
    {
        $kbk = $this->pengajuan();

        Livewire::test(EditBahanKeluarCart::class, ['bahanKeluarId' => $kbk])
            ->assertSee('Alasannya wajib ditulis saat menekan Simpan');
    }

    public function test_alasan_diisi_di_dalam_dialog_dan_disalin_ke_kolom_kendala(): void
    {
        $halaman = file_get_contents(resource_path('views/pages/bahan-keluars/edit.blade.php'));

        // Kolom alasan ada di dalam dialog, dan Ya, Setujui mati selama kosong.
        $dialog = substr($halaman, strpos($halaman, 'id="modalHargaNol"'), strpos($halaman, '</script>') - strpos($halaman, 'id="modalHargaNol"'));
        $this->assertStringContainsString('<textarea id="modalHargaNolAlasan"', $dialog);
        $this->assertMatchesRegularExpression('/id="modalHargaNolLanjut" disabled/', $dialog);
        $this->assertStringContainsString("alasanHargaNol.value.trim() === ''", $halaman);

        // Disalin ke kolom Kendala di halaman, jadi tersimpan lewat jalur lama.
        $this->assertStringContainsString("document.getElementById('kendala_purchasing')", $halaman);
        $this->assertStringContainsString('kolomKendala.value = alasan;', $halaman);

        // Simpan tidak lagi ditahan di halaman; yang menahan dialog.
        $this->assertStringNotContainsString('kendalaHargaNolError', $halaman);
        $this->assertStringNotContainsString('modalHargaNolCatatan', $halaman);
    }

    public function test_approval_hanya_dibatalkan_kalau_stok_kosong(): void
    {
        $sumber = file_get_contents(app_path('Http/Controllers/BahanKeluarController.php'));

        $this->assertStringContainsString("if (empty(\$item['details'])) {", $sumber);
        $this->assertStringNotContainsString("\$item['sub_total'] == 0", $sumber);
    }
}
