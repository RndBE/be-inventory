<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Menentukan siapa Finance untuk sebuah dokumen.
 *
 * Aturannya sengaja berbasis status, bukan tanggal saja: dokumen yang sudah
 * diputus Finance harus tetap menampilkan orang yang memutusnya, sedangkan
 * dokumen yang masih menunggu harus pindah ke Finance yang berlaku sekarang.
 * Daftar nama dan tanggal ada di config/finance.php.
 */
class FinanceApprover
{
    public const KOLOM_APPROVER = 'finance_approver_id';

    private const STATUS_DIPUTUS = ['Disetujui', 'Ditolak'];

    /**
     * Finance untuk dokumen yang punya langkah approval Finance
     * (pembelian_bahan / pengajuan pembelian).
     *
     *  1. Kolom finance_approver_id terisi: orang itu.
     *  2. Sudah diputus tetapi kolom kosong (baris lama, atau ditolak oleh
     *     tahap sebelum Finance): aturan tanggal pengajuan.
     *  3. Belum diputus: Finance yang berlaku sekarang.
     */
    public static function forRecord(?Model $record): ?User
    {
        if (! $record) {
            return self::current();
        }

        $id = $record->getAttribute(self::KOLOM_APPROVER);
        if ($id) {
            $user = User::find($id);
            if ($user) {
                return $user;
            }
        }

        if (in_array($record->getAttribute('status_finance'), self::STATUS_DIPUTUS, true)) {
            return self::forSubmissionDate($record->getAttribute('tgl_pengajuan'));
        }

        return self::current();
    }

    /**
     * Finance untuk dokumen yang hanya memuat tanda tangan Finance tanpa
     * langkah approval Finance sendiri (Bahan Keluar, Retur, Rusak). Dikunci
     * lewat tanggal pengajuan supaya tanda tangan satu dokumen tidak berubah
     * antara sebelum dan sesudah disetujui.
     */
    public static function forSubmissionDate($tglPengajuan = null): ?User
    {
        return self::byName(self::nameForSubmissionDate($tglPengajuan));
    }

    public static function nameForSubmissionDate($tglPengajuan = null): string
    {
        $waktu = $tglPengajuan ? strtotime((string) $tglPengajuan) : false;

        if ($waktu !== false && $waktu >= strtotime(self::config('current_from'))) {
            return self::config('current_name');
        }

        if ($waktu !== false && $waktu >= strtotime(self::config('previous_from'))) {
            return self::config('previous_name');
        }

        return self::config('legacy_name');
    }

    public static function current(): ?User
    {
        return self::byName(self::config('current_name'));
    }

    /**
     * Mengisi finance_approver_id pada model sebelum disimpan. Hanya dipanggil
     * saat Finance memutus; mengembalikan status ke "Belum disetujui" mengosongkan
     * kolom supaya pengajuan itu kembali mengikuti Finance yang berlaku.
     *
     * Kalau yang menekan tombol adalah salah satu orang Finance (sekarang atau
     * sebelumnya), dia yang dicatat. Selain itu (misalnya superadmin) yang
     * dicatat Finance yang berlaku, sama seperti tanda tangan yang selama ini
     * tampil di dokumen.
     */
    public static function stamp(Model $record, ?string $status, ?User $actor = null): void
    {
        // Tidak memakai Schema::hasColumn: di MariaDB 5.5 produksi query-nya gagal
        // (information_schema tanpa generation_expression). Model yang dimuat dari
        // database membawa semua kolomnya, jadi kolom yang belum dimigrasi
        // terlihat dari atribut yang tidak ada.
        if (! array_key_exists(self::KOLOM_APPROVER, $record->getAttributes())) {
            return;
        }

        if (! in_array($status, self::STATUS_DIPUTUS, true)) {
            $record->setAttribute(self::KOLOM_APPROVER, null);

            return;
        }

        $namaFinance = [
            self::config('current_name'),
            self::config('previous_name'),
            self::config('legacy_name'),
        ];

        $user = ($actor && in_array($actor->name, $namaFinance, true)) ? $actor : self::current();

        $record->setAttribute(self::KOLOM_APPROVER, $user?->id);
    }

    private static function byName(string $name): ?User
    {
        return cache()->remember('finance_user_' . md5($name), 60, function () use ($name) {
            return User::where('name', $name)->first();
        });
    }

    private static function config(string $key): string
    {
        $bawaan = [
            'legacy_name' => 'LINA WIDIASTUTI',
            'previous_name' => 'MARITZA ISYAURA PUTRI RIZMA',
            'previous_from' => '2026-07-31 00:00:00',
            'current_name' => 'LINA WIDIASTUTI',
            'current_from' => '2026-12-15 00:00:00',
        ];

        return (string) config('finance.' . $key, $bawaan[$key]);
    }
}
