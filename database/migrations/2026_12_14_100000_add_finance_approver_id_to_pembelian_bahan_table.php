<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menyimpan siapa Finance yang memutus sebuah pengajuan pembelian.
 *
 * Sebelumnya Finance dicari ulang dari tanggal pengajuan setiap kali halaman
 * atau PDF dibuka, jadi mengganti orang Finance ikut mengubah tanda tangan di
 * dokumen yang sudah disetujui. Dengan kolom ini dokumen yang sudah diputus
 * membawa orangnya sendiri, dan pengajuan yang belum diputus mengikuti
 * Finance yang berlaku (config/finance.php).
 *
 * Backfill memakai aturan lama persis seperti yang tampil di dokumen hari ini:
 * pengajuan sejak 2026-07-31 = Maritza, sebelumnya = Lina. Hanya baris yang
 * sudah diputus (Disetujui/Ditolak) yang diisi; yang masih menunggu dibiarkan
 * kosong supaya ikut Finance yang sekarang. Kalau salah satu nama tidak ada di
 * tabel users, baris yang bersangkutan dilewati dan tetap memakai fallback di
 * App\Support\FinanceApprover.
 */
return new class extends Migration
{
    private const BATAS_ERA_MARITZA = '2026-07-31 00:00:00';

    public function up(): void
    {
        if (! $this->punyaKolom('pembelian_bahan', 'finance_approver_id')) {
            Schema::table('pembelian_bahan', function (Blueprint $table) {
                $table->unsignedBigInteger('finance_approver_id')->nullable()->after('tgl_approve_finance');
            });
        }

        $maritza = DB::table('users')->where('name', config('finance.previous_name', 'MARITZA ISYAURA PUTRI RIZMA'))->value('id');
        $lina = DB::table('users')->where('name', config('finance.legacy_name', 'LINA WIDIASTUTI'))->value('id');

        if ($maritza) {
            DB::table('pembelian_bahan')
                ->whereIn('status_finance', ['Disetujui', 'Ditolak'])
                ->whereNull('finance_approver_id')
                ->where('tgl_pengajuan', '>=', self::BATAS_ERA_MARITZA)
                ->update(['finance_approver_id' => $maritza]);
        }

        if ($lina) {
            DB::table('pembelian_bahan')
                ->whereIn('status_finance', ['Disetujui', 'Ditolak'])
                ->whereNull('finance_approver_id')
                ->where(function ($q) {
                    $q->whereNull('tgl_pengajuan')
                        ->orWhere('tgl_pengajuan', '<', self::BATAS_ERA_MARITZA);
                })
                ->update(['finance_approver_id' => $lina]);
        }
    }

    public function down(): void
    {
        if ($this->punyaKolom('pembelian_bahan', 'finance_approver_id')) {
            Schema::table('pembelian_bahan', function (Blueprint $table) {
                $table->dropColumn('finance_approver_id');
            });
        }
    }

    /**
     * Schema::hasColumn gagal di MariaDB 5.5 produksi (information_schema tanpa
     * generation_expression), jadi di MySQL/MariaDB dicek lewat SHOW COLUMNS.
     */
    private function punyaKolom(string $tabel, string $kolom): bool
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            // Tanpa placeholder: MariaDB 5.5 menolak parameter pada SHOW ... LIKE.
            $pola = DB::connection()->getPdo()->quote($kolom);

            return count(DB::select("SHOW COLUMNS FROM `{$tabel}` LIKE {$pola}")) > 0;
        }

        return Schema::hasColumn($tabel, $kolom);
    }

};
