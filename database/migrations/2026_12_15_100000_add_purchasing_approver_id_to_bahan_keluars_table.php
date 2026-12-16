<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menyimpan siapa Purchasing yang memutus sebuah pengajuan bahan keluar.
 *
 * PDF bahan keluar mencari nama dan tanda tangan Purchasing dari tanggal
 * pengajuan, jadi approval oleh Bayu atau Wahyu tetap tampil sebagai Lina.
 * Kolom ini diisi saat Purchasing menyetujui atau menolak (lihat
 * PurchasingApprover::stamp) dan dipakai PDF lewat PurchasingApprover::forRecord.
 *
 * Tidak ada backfill: baris lama yang kosong tetap memakai aturan tanggal,
 * jadi dokumen lama tidak berubah. Sama seperti purchasing_approver_id di
 * pembelian_bahan, tanpa foreign key.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->punyaKolom('bahan_keluars', 'purchasing_approver_id')) {
            Schema::table('bahan_keluars', function (Blueprint $table) {
                $table->unsignedBigInteger('purchasing_approver_id')->nullable()->after('status');
            });
        }
    }

    public function down(): void
    {
        if ($this->punyaKolom('bahan_keluars', 'purchasing_approver_id')) {
            Schema::table('bahan_keluars', function (Blueprint $table) {
                $table->dropColumn('purchasing_approver_id');
            });
        }
    }

    /**
     * Schema::hasColumn gagal di MariaDB 5.5 produksi, jadi di MySQL/MariaDB
     * dicek lewat SHOW COLUMNS tanpa placeholder.
     */
    private function punyaKolom(string $tabel, string $kolom): bool
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $pola = DB::connection()->getPdo()->quote($kolom);

            return count(DB::select("SHOW COLUMNS FROM `{$tabel}` LIKE {$pola}")) > 0;
        }

        return Schema::hasColumn($tabel, $kolom);
    }
};
