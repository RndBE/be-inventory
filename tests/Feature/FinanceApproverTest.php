<?php

namespace Tests\Feature;

use App\Models\PembelianBahan;
use App\Models\User;
use App\Support\FinanceApprover;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Perpindahan Finance dari Maritza ke Lina.
 *
 * Yang dijaga: dokumen yang sudah diputus Finance tetap membawa orang yang
 * memutusnya (tanda tangan tidak berubah), sedangkan pengajuan yang masih
 * menunggu ikut Finance yang berlaku sekarang, apa pun tanggal pengajuannya.
 *
 * Tabelnya dibuat sendiri di SQLite in-memory supaya database di .env tidak
 * tersentuh.
 */
class FinanceApproverTest extends TestCase
{
    private int $maritza;
    private int $lina;
    private int $superadmin;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.finance_uji' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => false,
            ],
            'database.default' => 'finance_uji',
            'finance.current_name' => 'LINA WIDIASTUTI',
            'finance.current_from' => '2026-12-15 00:00:00',
        ]);

        DB::purge('finance_uji');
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
            $tabel->string('status_finance')->default('Belum disetujui');
            $tabel->dateTime('tgl_approve_finance')->nullable();
            $tabel->unsignedBigInteger('finance_approver_id')->nullable();
            $tabel->timestamps();
        });

        $this->maritza = DB::table('users')->insertGetId(['name' => 'MARITZA ISYAURA PUTRI RIZMA']);
        $this->lina = DB::table('users')->insertGetId(['name' => 'LINA WIDIASTUTI']);
        $this->superadmin = DB::table('users')->insertGetId(['name' => 'SUPERADMIN']);
    }

    private function pengajuan(array $atribut): PembelianBahan
    {
        $id = DB::table('pembelian_bahan')->insertGetId($atribut);

        return PembelianBahan::findOrFail($id);
    }

    #[Test]
    public function tanggal_pengajuan_menentukan_orang_untuk_dokumen_tanpa_langkah_finance(): void
    {
        $this->assertSame('LINA WIDIASTUTI', FinanceApprover::nameForSubmissionDate('2026-07-30 23:59:59'));
        $this->assertSame('MARITZA ISYAURA PUTRI RIZMA', FinanceApprover::nameForSubmissionDate('2026-07-31 00:00:00'));
        $this->assertSame('MARITZA ISYAURA PUTRI RIZMA', FinanceApprover::nameForSubmissionDate('2026-12-14 23:59:59'));
        $this->assertSame('LINA WIDIASTUTI', FinanceApprover::nameForSubmissionDate('2026-12-15 00:00:00'));
        $this->assertSame('LINA WIDIASTUTI', FinanceApprover::nameForSubmissionDate(null));
    }

    #[Test]
    public function pengajuan_yang_sudah_disetujui_tetap_memakai_orang_yang_tercatat(): void
    {
        $disetujui = $this->pengajuan([
            'tgl_pengajuan' => '2026-10-01 09:00:00',
            'status_finance' => 'Disetujui',
            'finance_approver_id' => $this->maritza,
        ]);

        $this->assertSame($this->maritza, FinanceApprover::forRecord($disetujui)->id);
    }

    #[Test]
    public function pengajuan_yang_masih_menunggu_pindah_ke_lina_meski_diajukan_saat_era_maritza(): void
    {
        $menunggu = $this->pengajuan([
            'tgl_pengajuan' => '2026-10-01 09:00:00',
            'status_finance' => 'Belum disetujui',
        ]);

        $this->assertSame($this->lina, FinanceApprover::forRecord($menunggu)->id);
    }

    #[Test]
    public function baris_lama_yang_sudah_diputus_tanpa_catatan_memakai_aturan_tanggal(): void
    {
        $era_maritza = $this->pengajuan([
            'tgl_pengajuan' => '2026-10-01 09:00:00',
            'status_finance' => 'Disetujui',
        ]);
        $era_lina = $this->pengajuan([
            'tgl_pengajuan' => '2026-05-01 09:00:00',
            'status_finance' => 'Ditolak',
        ]);

        $this->assertSame($this->maritza, FinanceApprover::forRecord($era_maritza)->id);
        $this->assertSame($this->lina, FinanceApprover::forRecord($era_lina)->id);
    }

    #[Test]
    public function stamp_mencatat_finance_yang_menekan_tombol_atau_finance_berlaku_jika_bukan_finance(): void
    {
        $oleh_maritza = $this->pengajuan(['tgl_pengajuan' => '2026-12-20 09:00:00']);
        FinanceApprover::stamp($oleh_maritza, 'Disetujui', User::find($this->maritza));
        $this->assertSame($this->maritza, $oleh_maritza->finance_approver_id);

        $oleh_superadmin = $this->pengajuan(['tgl_pengajuan' => '2026-12-20 09:00:00']);
        FinanceApprover::stamp($oleh_superadmin, 'Disetujui', User::find($this->superadmin));
        $this->assertSame($this->lina, $oleh_superadmin->finance_approver_id);

        $tanpa_login = $this->pengajuan(['tgl_pengajuan' => '2026-12-20 09:00:00']);
        FinanceApprover::stamp($tanpa_login, 'Ditolak', null);
        $this->assertSame($this->lina, $tanpa_login->finance_approver_id);
    }

    #[Test]
    public function mengembalikan_status_ke_belum_disetujui_mengosongkan_catatan_finance(): void
    {
        $data = $this->pengajuan([
            'tgl_pengajuan' => '2026-10-01 09:00:00',
            'status_finance' => 'Disetujui',
            'finance_approver_id' => $this->maritza,
        ]);

        FinanceApprover::stamp($data, 'Belum disetujui', User::find($this->maritza));
        $data->status_finance = 'Belum disetujui';
        $data->save();

        $this->assertNull($data->fresh()->finance_approver_id);
        $this->assertSame($this->lina, FinanceApprover::forRecord($data->fresh())->id);
    }

    #[Test]
    public function setelah_lina_menyetujui_dokumennya_tidak_ikut_berubah_saat_finance_diganti_lagi(): void
    {
        $data = $this->pengajuan(['tgl_pengajuan' => '2026-12-16 09:00:00']);
        FinanceApprover::stamp($data, 'Disetujui', User::find($this->lina));
        $data->status_finance = 'Disetujui';
        $data->save();

        $pengganti = DB::table('users')->insertGetId(['name' => 'FINANCE BARU']);
        config(['finance.current_name' => 'FINANCE BARU']);
        cache()->flush();

        $this->assertSame($this->lina, FinanceApprover::forRecord($data->fresh())->id);
        $this->assertSame($pengganti, FinanceApprover::forRecord($this->pengajuan([
            'tgl_pengajuan' => '2026-12-17 09:00:00',
        ]))->id);
    }

    #[Test]
    public function migrasi_mengisi_baris_yang_sudah_diputus_dan_membiarkan_yang_menunggu(): void
    {
        Schema::table('pembelian_bahan', fn ($tabel) => $tabel->dropColumn('finance_approver_id'));

        $era_maritza = $this->pengajuan(['tgl_pengajuan' => '2026-09-01 09:00:00', 'status_finance' => 'Disetujui']);
        $era_lina = $this->pengajuan(['tgl_pengajuan' => '2026-03-01 09:00:00', 'status_finance' => 'Ditolak']);
        $tanpa_tanggal = $this->pengajuan(['tgl_pengajuan' => null, 'status_finance' => 'Disetujui']);
        $menunggu = $this->pengajuan(['tgl_pengajuan' => '2026-09-01 09:00:00', 'status_finance' => 'Belum disetujui']);

        $migrasi = require base_path('database/migrations/2026_12_14_100000_add_finance_approver_id_to_pembelian_bahan_table.php');
        $migrasi->up();
        $migrasi->up(); // aman dijalankan ulang

        $this->assertSame($this->maritza, (int) DB::table('pembelian_bahan')->where('id', $era_maritza->id)->value('finance_approver_id'));
        $this->assertSame($this->lina, (int) DB::table('pembelian_bahan')->where('id', $era_lina->id)->value('finance_approver_id'));
        $this->assertSame($this->lina, (int) DB::table('pembelian_bahan')->where('id', $tanpa_tanggal->id)->value('finance_approver_id'));
        $this->assertNull(DB::table('pembelian_bahan')->where('id', $menunggu->id)->value('finance_approver_id'));
    }
}
