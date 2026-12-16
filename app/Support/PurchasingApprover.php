<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Menentukan siapa Purchasing untuk sebuah pengajuan.
 *
 * Dipakai bersama oleh Pengajuan Pembelian, Bahan Keluar, Bahan Retur, dan
 * Bahan Rusak.
 *
 * - Sudah diputus Purchasing dan tercatat: orang yang menekan tombolnya
 *   (kolom purchasing_approver_id).
 * - Masih menunggu: Purchasing yang ditunjuk saat ini. Yang nanti menyetujui
 *   memang orang yang sedang bertugas, bukan yang bertugas waktu pengajuan
 *   dibuat.
 * - Sudah diputus tapi tidak tercatat (data lama): Purchasing yang ditunjuk
 *   pada tanggal pengajuannya, supaya PDF lama tidak berubah.
 *
 * Daftar penunjukan per periode ada di config/purchasing.php.
 */
class PurchasingApprover
{
    public const KOLOM_APPROVER = 'purchasing_approver_id';

    private const STATUS_DIPUTUS = ['Disetujui', 'Ditolak'];

    private const PENUNJUKAN_BAWAAN = [
        ['from' => '2026-07-31 00:00:00', 'name' => 'LINA WIDIASTUTI'],
        ['from' => '2026-12-16 00:00:00', 'name' => 'BAYU NURAZIS'],
    ];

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

        if (! self::sudahDiputus($record)) {
            return self::current();
        }

        return self::forSubmissionDate($record->getAttribute('tgl_pengajuan'));
    }

    /**
     * Purchasing yang sedang ditunjuk sekarang. Dipakai untuk penerima
     * notifikasi "mohon approve" dan untuk pengajuan yang masih menunggu.
     */
    public static function current(): ?User
    {
        return self::forSubmissionDate(now());
    }

    /**
     * Purchasing yang ditunjuk pada tanggal tertentu. Sebelum periode pertama
     * berlaku, dipakai akun level 3 berposisi "Purchasing" (format lama).
     */
    public static function forSubmissionDate($tglPengajuan = null): ?User
    {
        $waktu = $tglPengajuan ? strtotime((string) $tglPengajuan) : false;

        $nama = null;
        if ($waktu !== false) {
            foreach (self::penunjukan() as $periode) {
                if ($waktu >= strtotime($periode['from'])) {
                    $nama = $periode['name'];
                }
            }
        }

        if ($nama !== null) {
            return cache()->remember('purchasing_user_' . md5($nama), 60, function () use ($nama) {
                return User::where('name', $nama)->first();
            });
        }

        return cache()->remember('purchasing_user_legacy', 60, function () {
            // Format lama untuk data sebelum tanggal penunjukan.
            return User::where('job_level', 3)
                ->whereHas('dataJobPosition', function ($query) {
                    $query->where('nama', 'Purchasing');
                })->first();
        });
    }

    /**
     * Mengisi purchasing_approver_id sebelum model disimpan. Hanya dipanggil
     * saat Purchasing memutus; mengembalikan status ke "Belum disetujui"
     * mengosongkan kolom.
     */
    public static function stamp(Model $record, ?string $status, ?User $actor = null): void
    {
        // Model yang dimuat dari database membawa semua kolomnya, jadi kolom
        // yang belum dimigrasi terlihat dari atribut yang tidak ada. Schema::hasColumn
        // tidak dipakai karena gagal di MariaDB 5.5 produksi.
        if (! array_key_exists(self::KOLOM_APPROVER, $record->getAttributes())) {
            return;
        }

        if (! in_array($status, self::STATUS_DIPUTUS, true)) {
            $record->setAttribute(self::KOLOM_APPROVER, null);

            return;
        }

        $petugas = $actor && $actor->hasAnyRole(config('purchasing.purchasing_roles', ['purchasing', 'purchasing level 3']));

        // Yang memutus bukan petugas Purchasing (mis. superadmin): catat
        // Purchasing yang sedang ditunjuk, sama dengan nama yang tampil di PDF
        // selama pengajuan ini menunggu.
        $user = $petugas ? $actor : self::current();

        $record->setAttribute(self::KOLOM_APPROVER, $user?->id);
    }

    /**
     * Pengajuan Pembelian menyimpan keputusan Purchasing di status_purchasing;
     * Bahan Keluar, Retur, dan Rusak di status.
     */
    private static function sudahDiputus(Model $record): bool
    {
        $kolom = array_key_exists('status_purchasing', $record->getAttributes())
            ? 'status_purchasing'
            : 'status';

        return in_array($record->getAttribute($kolom), self::STATUS_DIPUTUS, true);
    }

    /**
     * @return array<int, array{from: string, name: string}> urut dari yang terlama
     */
    private static function penunjukan(): array
    {
        $daftar = config('purchasing.designated', self::PENUNJUKAN_BAWAAN);

        usort($daftar, fn ($a, $b) => strtotime($a['from']) <=> strtotime($b['from']));

        return $daftar;
    }
}
