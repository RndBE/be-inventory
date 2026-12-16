<?php

namespace Tests\Feature;

use App\Models\PembelianBahan;
use App\Models\User;
use App\Support\PurchasingApprover;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Tanda tangan Purchasing di PDF pembelian mengikuti orang yang menekan
 * approve (Bayu, Wahyu, dst.), bukan lagi selalu Lina.
 *
 * Tabelnya dibuat sendiri di SQLite in-memory supaya database di .env tidak
 * tersentuh. Pengecekan role diganti subclass User kecil karena tabel role
 * Spatie tidak ikut dibuat.
 */
class PurchasingApproverTest extends TestCase
{
    private int $lina;
    private int $bayu;
    private int $wahyu;
    private int $superadmin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.purchasing_uji' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ],
            'database.default' => 'purchasing_uji',
            'purchasing.designated' => [
                ['from' => '2026-07-31 00:00:00', 'name' => 'LINA WIDIASTUTI'],
                ['from' => '2026-12-16 00:00:00', 'name' => 'Bayu Nurazis'],
            ],
        ]);

        // "Sekarang" dikunci supaya Purchasing yang sedang ditunjuk pasti Bayu.
        Carbon::setTestNow('2026-12-16 10:00:00');

        DB::purge('purchasing_uji');
        cache()->flush();

        Schema::create('users', function ($tabel) {
            $tabel->id();
            $tabel->string('name');
            $tabel->string('tanda_tangan')->nullable();
            $tabel->timestamps();
        });

        Schema::create('pembelian_bahan', function ($tabel) {
            $tabel->id();
            $tabel->dateTime('tgl_pengajuan')->nullable();
            $tabel->string('status_purchasing')->default('Belum disetujui');
            $tabel->dateTime('tgl_approve_purchasing')->nullable();
            $tabel->unsignedBigInteger('purchasing_approver_id')->nullable();
            $tabel->timestamps();
        });

        $this->lina = DB::table('users')->insertGetId(['name' => 'LINA WIDIASTUTI']);
        $this->bayu = DB::table('users')->insertGetId(['name' => 'Bayu Nurazis']);
        $this->wahyu = DB::table('users')->insertGetId(['name' => 'WAHYU NURUL HARYANTO']);
        $this->superadmin = DB::table('users')->insertGetId(['name' => 'Super Admin']);
    }

    private function pengajuan(array $atribut): PembelianBahan
    {
        return PembelianBahan::findOrFail(DB::table('pembelian_bahan')->insertGetId($atribut));
    }

    /** User yang role-nya ditentukan nama: Bayu, Wahyu, Lina = purchasing; Super Admin bukan. */
    private function aktor(int $id): User
    {
        $user = new class extends User {
            public function hasAnyRole(...$roles): bool
            {
                return in_array($this->name, ['LINA WIDIASTUTI', 'Bayu Nurazis', 'WAHYU NURUL HARYANTO'], true);
            }
        };

        $user->setRawAttributes((array) DB::table('users')->where('id', $id)->first(), true);
        $user->exists = true;

        return $user;
    }

    #[Test]
    public function yang_menekan_approve_dari_role_purchasing_yang_dicatat(): void
    {
        $data = $this->pengajuan(['tgl_pengajuan' => '2026-12-14 09:00:00']);

        PurchasingApprover::stamp($data, 'Disetujui', $this->aktor($this->bayu));
        $data->status_purchasing = 'Disetujui';
        $data->save();

        $this->assertSame($this->bayu, $data->fresh()->purchasing_approver_id);
        $this->assertSame($this->bayu, PurchasingApprover::forRecord($data->fresh())->id);
    }

    #[Test]
    public function wahyu_juga_dicatat_sendiri(): void
    {
        $data = $this->pengajuan(['tgl_pengajuan' => '2026-12-14 09:00:00']);

        PurchasingApprover::stamp($data, 'Ditolak', $this->aktor($this->wahyu));

        $this->assertSame($this->wahyu, $data->purchasing_approver_id);
    }

    #[Test]
    public function superadmin_bukan_petugas_jadi_yang_dicatat_purchasing_yang_sedang_ditunjuk(): void
    {
        // Diajukan saat Lina masih ditunjuk, diputus setelah Bayu ditunjuk.
        $data = $this->pengajuan(['tgl_pengajuan' => '2026-12-14 09:00:00']);

        PurchasingApprover::stamp($data, 'Disetujui', $this->aktor($this->superadmin));

        $this->assertSame($this->bayu, $data->purchasing_approver_id);
    }

    #[Test]
    public function pengajuan_menunggu_memakai_purchasing_yang_sedang_ditunjuk(): void
    {
        // Diajukan sebelum Bayu ditunjuk, tapi belum diputus: yang akan
        // menyetujui adalah Purchasing yang bertugas sekarang.
        $menunggu = $this->pengajuan(['tgl_pengajuan' => '2026-12-14 09:00:00']);

        $this->assertSame($this->bayu, PurchasingApprover::forRecord($menunggu)->id);
        $this->assertSame($this->bayu, PurchasingApprover::current()->id);
    }

    #[Test]
    public function baris_lama_yang_diputus_tanpa_catatan_memakai_yang_ditunjuk_menurut_tanggal(): void
    {
        $diputusSaatLina = $this->pengajuan([
            'tgl_pengajuan' => '2026-10-01 09:00:00',
            'status_purchasing' => 'Disetujui',
        ]);
        $diputusSaatBayu = $this->pengajuan([
            'tgl_pengajuan' => '2026-12-16 08:00:00',
            'status_purchasing' => 'Ditolak',
        ]);

        $this->assertSame($this->lina, PurchasingApprover::forRecord($diputusSaatLina)->id);
        $this->assertSame($this->bayu, PurchasingApprover::forRecord($diputusSaatBayu)->id);
    }

    #[Test]
    public function modul_tanpa_status_purchasing_memakai_kolom_status(): void
    {
        // Bahan Keluar, Retur, dan Rusak menyimpan keputusan Purchasing di `status`.
        $menunggu = new PembelianBahan();
        $menunggu->setRawAttributes(['tgl_pengajuan' => '2026-11-01 09:00:00', 'status' => 'Belum disetujui']);
        $diputus = new PembelianBahan();
        $diputus->setRawAttributes(['tgl_pengajuan' => '2026-11-01 09:00:00', 'status' => 'Disetujui']);

        $this->assertSame($this->bayu, PurchasingApprover::forRecord($menunggu)->id);
        $this->assertSame($this->lina, PurchasingApprover::forRecord($diputus)->id);
    }

    #[Test]
    public function mengembalikan_ke_belum_disetujui_mengosongkan_catatan(): void
    {
        $data = $this->pengajuan([
            'tgl_pengajuan' => '2026-12-14 09:00:00',
            'status_purchasing' => 'Disetujui',
            'purchasing_approver_id' => $this->bayu,
        ]);

        PurchasingApprover::stamp($data, 'Belum disetujui', $this->aktor($this->bayu));

        $this->assertNull($data->purchasing_approver_id);
    }

    #[Test]
    public function kolom_yang_belum_dimigrasi_dilewati_tanpa_error(): void
    {
        Schema::table('pembelian_bahan', fn ($tabel) => $tabel->dropColumn('purchasing_approver_id'));
        $data = $this->pengajuan(['tgl_pengajuan' => '2026-12-14 09:00:00']);

        PurchasingApprover::stamp($data, 'Disetujui', $this->aktor($this->bayu));

        $this->assertArrayNotHasKey('purchasing_approver_id', $data->getAttributes());
        $this->assertSame($this->bayu, PurchasingApprover::forRecord($data)->id);
    }

    #[Test]
    public function migrasi_mengisi_yang_sudah_diputus_dengan_aturan_lama_dan_membiarkan_yang_menunggu(): void
    {
        Schema::create('job_position', function ($tabel) {
            $tabel->id();
            $tabel->string('nama');
        });
        Schema::table('users', function ($tabel) {
            $tabel->unsignedBigInteger('job_position_id')->nullable();
            $tabel->integer('job_level')->nullable();
        });
        $posisi = DB::table('job_position')->insertGetId(['nama' => 'Purchasing']);
        $aaqilah = DB::table('users')->insertGetId(['name' => 'AAQILAH ARUM SEKARWATI', 'job_position_id' => $posisi, 'job_level' => 3]);

        Schema::table('pembelian_bahan', fn ($tabel) => $tabel->dropColumn('purchasing_approver_id'));

        $baru = $this->pengajuan(['tgl_pengajuan' => '2026-09-01 09:00:00', 'status_purchasing' => 'Disetujui']);
        $lama = $this->pengajuan(['tgl_pengajuan' => '2026-03-01 09:00:00', 'status_purchasing' => 'Ditolak']);
        $menunggu = $this->pengajuan(['tgl_pengajuan' => '2026-09-01 09:00:00', 'status_purchasing' => 'Belum disetujui']);

        $migrasi = require base_path('database/migrations/2026_12_14_110000_add_purchasing_approver_id_to_pembelian_bahan_table.php');
        $migrasi->up();
        $migrasi->up(); // aman dijalankan ulang

        $this->assertSame($this->lina, (int) DB::table('pembelian_bahan')->where('id', $baru->id)->value('purchasing_approver_id'));
        $this->assertSame($aaqilah, (int) DB::table('pembelian_bahan')->where('id', $lama->id)->value('purchasing_approver_id'));
        $this->assertNull(DB::table('pembelian_bahan')->where('id', $menunggu->id)->value('purchasing_approver_id'));
    }
}
