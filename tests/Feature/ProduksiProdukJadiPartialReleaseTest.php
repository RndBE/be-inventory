<?php

namespace Tests\Feature;

use App\Http\Controllers\ProduksiProdukJadiController;
use App\Livewire\Quality\QcProdukJadiWizard;
use App\Models\ProduksiProdukJadi;
use App\Models\QcProdukJadiList;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Produksi Produk Jadi bisa dikeluarkan ke QC secara bertahap, sama seperti
 * Produksi Produk Setengah Jadi (lihat ProduksiSetengahJadiPartialReleaseTest).
 */
class ProduksiProdukJadiPartialReleaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');

        Schema::create('produksi_produk_jadi', function (Blueprint $table) {
            $table->id();
            $table->string('kode_produksi')->nullable();
            $table->unsignedBigInteger('produk_jadi_id')->nullable();
            $table->unsignedBigInteger('produk_sample_id')->nullable();
            $table->string('pengaju')->nullable();
            $table->text('keterangan')->nullable();
            $table->integer('jml_produksi')->default(0);
            $table->dateTime('mulai_produksi')->nullable();
            $table->dateTime('selesai_produksi')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });

        Schema::create('qc_produk_jadi_list', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('produksi_produk_jadi_id')->nullable();
            $table->unsignedBigInteger('produk_sample_id')->nullable();
            $table->unsignedBigInteger('produk_jadi_id')->nullable();
            $table->string('kode_list')->nullable();
            $table->dateTime('mulai_produksi')->nullable();
            $table->dateTime('selesai_produksi')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('petugas_produksi')->nullable();
            $table->string('id_logger')->nullable();
            $table->decimal('qty', 15, 2)->default(0);
            $table->decimal('unit_price', 15, 2)->default(0);
            $table->decimal('sub_total', 15, 2)->default(0);
            $table->dateTime('tanggal_masuk_gudang')->nullable();
            $table->timestamps();
        });

        Schema::create('log_activities', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('method')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('url')->nullable();
            $table->string('platform')->nullable();
            $table->string('browser')->nullable();
            $table->string('status')->nullable();
            $table->text('message')->nullable();
            $table->timestamps();
        });
    }

    private function buatProduksi(array $override = []): ProduksiProdukJadi
    {
        return ProduksiProdukJadi::create(array_merge([
            'kode_produksi' => 'PRJ-AWLR-00012',
            'produk_jadi_id' => 1,
            'pengaju' => 'Teknisi',
            'keterangan' => 'Batch uji',
            'jml_produksi' => 5,
            'mulai_produksi' => now(),
            'status' => 'Dalam Proses',
        ], $override));
    }

    /** Item selectedProdukJadiList seperti yang dibuat wizard pada step 2. */
    private function itemUnit(ProduksiProdukJadi $produksi, int $i): array
    {
        return [
            'produk_jadi_id' => $produksi->produk_jadi_id,
            'nama_produk' => 'AWLR',
            'nomor' => $i . '/' . $produksi->jml_produksi,
            'kode_produksi' => $produksi->kode_produksi,
            'kode_list' => $produksi->kode_produksi . '-' . $i . '/' . $produksi->jml_produksi,
            'mulai_produksi' => $produksi->mulai_produksi,
            'qty' => 1,
            'unit_price' => 10000,
            'sub_total' => 10000,
            'is_selected' => true,
            'is_disabled' => false,
            'id_logger' => 'LOG-' . $i,
        ];
    }

    private function keluarkanUnit(ProduksiProdukJadi $produksi, int $dari, int $sampai): void
    {
        $wizard = new QcProdukJadiWizard();
        $wizard->selected_produksi_produk_jadi_id = $produksi->id;
        $wizard->selectedProdukJadiList = collect(range($dari, $sampai))
            ->map(fn ($i) => $this->itemUnit($produksi, $i))
            ->all();

        $wizard->simpanQcProduk();
    }

    public function test_keluarkan_sebagian_membuka_produksi_berjalan_ke_qc(): void
    {
        $produksi = $this->buatProduksi();

        $respon = (new ProduksiProdukJadiController())->keluarkanSebagian($produksi->id);

        $this->assertSame('Sebagian', $produksi->fresh()->status);
        $this->assertSame(
            'Produksi siap dikeluarkan sebagian. Silakan proses unit yang sudah jadi di QC Produk Jadi.',
            $respon->getSession()->get('success')
        );
    }

    public function test_keluarkan_sebagian_ditolak_tanpa_kode_atau_bukan_dalam_proses(): void
    {
        $tanpaKode = $this->buatProduksi(['kode_produksi' => null]);
        (new ProduksiProdukJadiController())->keluarkanSebagian($tanpaKode->id);
        $this->assertSame('Dalam Proses', $tanpaKode->fresh()->status);

        $selesai = $this->buatProduksi(['status' => 'Selesai']);
        (new ProduksiProdukJadiController())->keluarkanSebagian($selesai->id);
        $this->assertSame('Selesai', $selesai->fresh()->status);

        $konfirmasi = $this->buatProduksi(['status' => 'Konfirmasi']);
        (new ProduksiProdukJadiController())->keluarkanSebagian($konfirmasi->id);
        $this->assertSame('Konfirmasi', $konfirmasi->fresh()->status);
    }

    public function test_qc_menampilkan_produksi_sebagian_dan_selesai_saja(): void
    {
        $dalamProses = $this->buatProduksi(['kode_produksi' => 'A']);
        $sebagian = $this->buatProduksi(['kode_produksi' => 'B', 'status' => 'Sebagian']);
        $selesai = $this->buatProduksi(['kode_produksi' => 'C', 'status' => 'Selesai']);

        $wizard = new QcProdukJadiWizard();
        $wizard->mount();

        $ids = $wizard->produksiProdukjadiList->pluck('id')->all();
        $this->assertContains($sebagian->id, $ids);
        $this->assertContains($selesai->id, $ids);
        $this->assertNotContains($dalamProses->id, $ids);
    }

    public function test_unit_dikeluarkan_bertahap_lalu_status_otomatis_selesai(): void
    {
        $produksi = $this->buatProduksi(['status' => 'Sebagian']);

        $this->keluarkanUnit($produksi, 1, 2);

        $this->assertSame(2, QcProdukJadiList::where('produksi_produk_jadi_id', $produksi->id)->count());
        $this->assertSame('Sebagian', $produksi->fresh()->status);
        $this->assertNull($produksi->fresh()->selesai_produksi);

        $this->keluarkanUnit($produksi, 3, 5);

        $this->assertSame(5, QcProdukJadiList::where('produksi_produk_jadi_id', $produksi->id)->count());
        $this->assertSame('Selesai', $produksi->fresh()->status);
        $this->assertNotNull($produksi->fresh()->selesai_produksi);
        $this->assertSame(5, $produksi->fresh()->loadCount('qcProdukJadiList')->qc_produk_jadi_list_count);
    }

    public function test_unit_yang_sudah_qc_tidak_bisa_masuk_dua_kali(): void
    {
        $produksi = $this->buatProduksi(['status' => 'Sebagian']);

        $this->keluarkanUnit($produksi, 1, 2);
        // Halaman QC lama yang masih terbuka mengirim unit 2 lagi bersama unit 3.
        $this->keluarkanUnit($produksi, 2, 3);

        $this->assertSame(
            ['PRJ-AWLR-00012-1/5', 'PRJ-AWLR-00012-2/5'],
            QcProdukJadiList::where('produksi_produk_jadi_id', $produksi->id)->orderBy('id')->pluck('kode_list')->all()
        );
        $this->assertSame('Sebagian', $produksi->fresh()->status);
    }

    public function test_produksi_selesai_manual_tetap_selesai_setelah_qc(): void
    {
        $produksi = $this->buatProduksi(['status' => 'Selesai', 'selesai_produksi' => '2026-12-01 08:00:00']);

        $this->keluarkanUnit($produksi, 1, 1);

        $this->assertSame('Selesai', $produksi->fresh()->status);
        $this->assertSame('2026-12-01 08:00:00', (string) $produksi->fresh()->selesai_produksi);
    }

    public function test_tombol_selesai_tidak_lagi_memberi_pesan_error(): void
    {
        $produksi = $this->buatProduksi();

        $respon = (new ProduksiProdukJadiController())->updateStatus(request(), $produksi->id);

        $this->assertSame('Selesai', $produksi->fresh()->status);
        $this->assertNull($respon->getSession()->get('error'));
        $this->assertSame('Berhasil menyelesaikan produksi produk jadi!', $respon->getSession()->get('success'));
    }
}
