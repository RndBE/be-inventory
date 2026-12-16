<?php

/**
 * Siapa Finance pada approval dan tanda tangan dokumen.
 *
 * Orangnya dicari lewat nama di tabel users. Urutan waktunya:
 *   - sebelum previous_from          : legacy_name
 *   - previous_from sampai current_from : previous_name
 *   - sejak current_from             : current_name
 *
 * Pengajuan pembelian yang sudah diputus Finance membawa orangnya sendiri
 * (kolom pembelian_bahan.finance_approver_id), jadi mengganti current_name
 * tidak mengubah dokumen lama. Pengajuan yang belum diputus selalu mengikuti
 * current_name. Tanggal hanya dipakai untuk dokumen yang tidak punya langkah
 * Finance sendiri (Bahan Keluar, Retur, Rusak) dan sebagai cadangan untuk
 * baris lama yang belum terisi.
 *
 * Mengganti Finance berikutnya: ubah FINANCE_APPROVER_NAME dan
 * FINANCE_HANDOVER_AT di .env, tanpa menyentuh kode.
 */
return [
    'legacy_name' => 'LINA WIDIASTUTI',

    'previous_name' => 'MARITZA ISYAURA PUTRI RIZMA',
    'previous_from' => '2026-07-31 00:00:00',

    'current_name' => env('FINANCE_APPROVER_NAME', 'LINA WIDIASTUTI'),
    'current_from' => env('FINANCE_HANDOVER_AT', '2026-12-15 00:00:00'),
];
