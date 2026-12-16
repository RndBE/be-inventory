<?php

/**
 * Siapa Purchasing yang ditunjuk, per periode. Dipakai Pengajuan Pembelian,
 * Bahan Keluar, Bahan Retur, dan Bahan Rusak.
 *
 *   - sebelum periode pertama : akun level 3 berposisi "Purchasing"
 *   - designated              : nama yang berlaku mulai tanggal `from`
 *
 * Yang ditunjuk saat ini menerima notifikasi "mohon approve" dan tampil di
 * PDF pengajuan yang masih menunggu. Pengajuan yang sudah diputus membawa
 * orangnya sendiri (kolom purchasing_approver_id); data lama tanpa catatan
 * memakai yang ditunjuk pada tanggal pengajuannya.
 *
 * purchasing_roles: role yang dianggap petugas Purchasing. Yang menekan approve
 * dengan salah satu role ini yang dicatat; selain itu (misalnya superadmin)
 * yang dicatat adalah yang sedang ditunjuk.
 */
return [
    'designated' => [
        ['from' => '2026-07-31 00:00:00', 'name' => 'LINA WIDIASTUTI'],
        ['from' => '2026-12-16 00:00:00', 'name' => 'BAYU NURAZIS'],
    ],
    'purchasing_roles' => ['purchasing', 'purchasing level 3'],
];
