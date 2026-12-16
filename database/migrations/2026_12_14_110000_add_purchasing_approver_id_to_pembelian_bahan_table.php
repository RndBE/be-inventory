<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menyimpan siapa Purchasing yang memutus sebuah pengajuan pembelian.
 *
 * Nama dan tanda tangan Purchasing di PDF sebelumnya dicari dari tanggal
 * pengajuan, jadi siapa pun yang menekan approve (Bayu, Wahyu, dan seterusnya)
 * tetap tampil sebagai Lina. Kolom ini membuat PDF menampilkan yang
 * benar-benar memutus.
 *
 * Backfill memakai aturan lama persis seperti yang tampil di dokumen hari ini
 * supaya tidak ada dokumen lama yang berubah: pengajuan sejak 2026-07-31 =
 * Lina, sebelumnya = akun level 3 berposisi Purchasing. Orang yang dulu benar-
 * benar menekan tombol tidak tercatat di mana pun, jadi tidak bisa dipulihkan.
 * Hanya baris yang sudah diputus (Disetujui/Ditolak) yang diisi.
 *
 * Tanpa foreign key, mengikuti ga_id dan finance_approver_id.
 */
return new class extends Migration
{
    private const BATAS = '2026-07-31 00:00:00';

    public function up(): void
    {
        if (! $this->punyaKolom('pembelian_bahan', 'purchasing_approver_id')) {
            Schema::table('pembelian_bahan', function (Blueprint $table) {
                $table->unsignedBigInteger('purchasing_approver_id')->nullable()->after('tgl_approve_purchasing');
            });
        }

        $lina = DB::table('users')->where('name', config('purchasing.designated_name', 'LINA WIDIASTUTI'))->value('id');
        $lama = DB::table('users')
            ->join('job_position', 'job_position.id', '=', 'users.job_position_id')
            ->where('users.job_level', 3)
            ->where('job_position.nama', 'Purchasing')
            ->orderBy('users.id')
            ->value('users.id');

        if ($lina) {
            DB::table('pembelian_bahan')
                ->whereIn('status_purchasing', ['Disetujui', 'Ditolak'])
                ->whereNull('purchasing_approver_id')
                ->where('tgl_pengajuan', '>=', self::BATAS)
                ->update(['purchasing_approver_id' => $lina]);
        }

        if ($lama) {
            DB::table('pembelian_bahan')
                ->whereIn('status_purchasing', ['Disetujui', 'Ditolak'])
                ->whereNull('purchasing_approver_id')
                ->where(function ($q) {
                    $q->whereNull('tgl_pengajuan')
                        ->orWhere('tgl_pengajuan', '<', self::BATAS);
                })
                ->update(['purchasing_approver_id' => $lama]);
        }
    }

    public function down(): void
    {
        if ($this->punyaKolom('pembelian_bahan', 'purchasing_approver_id')) {
            Schema::table('pembelian_bahan', function (Blueprint $table) {
                $table->dropColumn('purchasing_approver_id');
            });
        }
    }

    /**
     * Schema::hasColumn gagal di MariaDB 5.5 produksi (information_schema tanpa
     * generation_expression), jadi di MySQL/MariaDB dicek lewat SHOW COLUMNS.
     * Tanpa placeholder: MariaDB 5.5 menolak parameter pada SHOW ... LIKE.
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
