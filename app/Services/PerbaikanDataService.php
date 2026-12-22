<?php

namespace App\Services;

use App\Exceptions\PerbaikanDataDitolak;
use App\Models\AuditPerubahanData;
use App\Models\Bahan;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Katalog kolom dan jejak koreksi data. Tidak mengubah data yang dikoreksi.
 *
 * Modul Perbaikan Data adalah PENCATATAN. Perubahan datanya sendiri dikerjakan
 * tim software langsung di database, dan itu keputusan yang diambil sadar:
 * sebagian besar koreksi menyentuh angka yang punya salinan di tempat lain
 * — qty sebuah lot ikut hidup di `sisa`, di alokasi FIFO baris konsumsi, dan
 * di sub total transaksi hilirnya. Yang bisa memutuskan mana saja yang ikut
 * disesuaikan adalah orang yang melihat kasusnya, bukan aturan umum yang
 * ditulis sekali untuk seluruh kolom.
 *
 * Konsekuensinya pada daftar kolom: tidak ada yang disembunyikan. Kolom yang
 * tidak bisa dipilih berarti perubahannya terjadi tanpa jejak, dan itu persis
 * keadaan yang modul ini ada untuk mencegahnya. Daftarnya karena itu gabungan
 * dua sumber — yang ditulis di config/perbaikan_data.php, ditambah sisa kolom
 * tabelnya yang dibaca dari skema. Lihat fieldModul().
 *
 * Yang dijaga terapkan() bukan keutuhan stok — itu di luar jangkauannya —
 * melainkan kejujuran catatannya: kolomnya benar-benar ada, nilai lamanya masih
 * cocok dengan database saat dicatat, dan nilai barunya memang berbeda.
 *
 * Semua penulisan jejak lewat method ini. Kalau ada dua jalan tulis, salah
 * satunya cepat atau lambat akan lupa menulis audit, dan halaman audit yang
 * tidak lengkap lebih berbahaya daripada tidak ada halaman audit sama sekali:
 * yang membacanya akan menyimpulkan "tidak ada perubahan" padahal yang benar
 * "perubahannya tidak tercatat".
 */
class PerbaikanDataService
{
    /**
     * Batas atas pilihan yang dikirim begitu pengaju mengetik kata pencarian.
     *
     * Jauh lebih longgar daripada batas daftar tanpa pencarian, karena yang
     * diminta sudah spesifik: satu produksi bisa punya ratusan baris bahan, dan
     * semuanya sah untuk dipilih. Tetap ada batasnya supaya kata pencarian yang
     * terlalu umum — satu huruf, misalnya — tidak menarik seluruh tabel.
     */
    public const BATAS_PENCARIAN = 200;

    /**
     * Bentuk baku nilai "Tambah Bahan": "<nama> [<kode bahan>] × <qty> <satuan>".
     *
     * Disimpan sebagai teks terbaca, bukan JSON, karena nilai ini tampil apa
     * adanya di halaman detail, halaman audit, surat penunjukan, dan ikut
     * dicari di pencarian audit. Kode bahan di kurung siku terakhir yang
     * membuatnya tetap bisa dibaca ulang mesin.
     */
    private const POLA_TAMBAH_BAHAN = '/\[([^\[\]]+)\] × (\d+(?:\.\d+)?)(?: [^\[\]]*)?$/u';

    /**
     * Pilihan "Jenis Pengajuan" pada form.
     *
     * @return array<int, string>
     */
    public function jenisPengajuan(): array
    {
        return array_values((array) config('perbaikan_data.jenis_pengajuan', []));
    }

    /**
     * Modul mana yang muncul untuk setiap jenis pengajuan.
     *
     * Inilah yang menyambungkan checkbox "Jenis Pengajuan" dengan dropdown kode
     * transaksi. Tanpa peta ini keduanya jadi dua daftar yang tidak saling
     * kenal: pengaju mencentang "Transaksi - Bahan Masuk" lalu masih harus
     * menebak sendiri bahwa modul yang benar bernama "Bahan Masuk" atau "Harga
     * Lot Bahan Masuk".
     *
     * Jenis yang tidak punya modul tetap muncul sebagai kunci dengan nilai array
     * kosong, bukan dihilangkan. Bedanya penting di layar: kunci yang ada dengan
     * isi kosong bisa dijawab "jenis ini tidak punya kolom yang boleh dikoreksi",
     * sedangkan kunci yang hilang tidak bisa dibedakan dari salah ketik label.
     *
     * @return array<string, array<int, string>> label jenis => daftar slug modul
     */
    public function modulPerJenis(): array
    {
        $peta = array_fill_keys($this->jenisPengajuan(), []);

        foreach ((array) config('perbaikan_data.modul', []) as $slug => $modul) {
            foreach ((array) ($modul['jenis'] ?? []) as $jenis) {
                // Jenis yang tidak ada di daftar tetap dimasukkan. Kalau kunci
                // `jenis` sebuah modul salah tulis, lebih baik modulnya muncul
                // di bawah label asing yang kelihatan janggal daripada hilang
                // diam-diam dari form.
                $peta[$jenis][] = $slug;
            }
        }

        return $peta;
    }

    /**
     * Semua kolom yang boleh dikoreksi, rata dalam satu daftar.
     *
     * Menggabungkan modul dan kolom jadi satu pilihan: "Bahan Masuk — No
     * Invoice", "Harga Lot Bahan Masuk — Harga per Unit". Sebelumnya form
     * meminta pengaju memilih modul lebih dulu, padahal setelah jenis
     * pengajuannya dicentang hampir semua jenis cuma punya satu modul — satu
     * dropdown yang isinya selalu satu baris. Yang benar-benar ingin dijawab
     * pengaju adalah "kolom mana yang salah", dan modulnya menyusul dari situ.
     *
     * `nilai` memakai pemisah "::" supaya satu <option> cukup membawa keduanya.
     * Modulnya tetap disimpan terpisah di `perbaikan_data_target.modul`, jadi
     * bentuk gabungan ini tidak pernah masuk database dan tidak menyentuh jalur
     * eksekusi maupun audit.
     *
     * @return array<int, array{nilai: string, modul: string, field: string, label: string}>
     */
    /**
     * Kolom sebuah modul, apa adanya dari config.
     *
     * Isinya kolom yang BENAR-BENAR TAMPIL di layar modul itu — kolom tabel
     * indeksnya, tabel detail di halaman show, dan kartu isian Livewire-nya.
     * Bukan seluruh kolom tabel database.
     *
     * Sempat dibaca langsung dari skema supaya tidak ada yang tertinggal.
     * Hasilnya salah arah: dropdown terisi kolom mesin (`details` berisi JSON
     * alokasi FIFO, `used_materials`, `qty_input` sebelum konversi satuan) dan
     * kolom yang tidak pernah muncul di halaman mana pun (`pengisi_harga`,
     * `kategori_pengajuan`, `panjang_standar`). Meminta pengaju memilih kolom
     * yang tidak pernah dia lihat bukan koreksi, melainkan tebakan.
     *
     * Daftarnya karena itu dikurasi dari tampilan, dan disimpan di config.
     * Konsekuensinya: kolom database yang baru tidak muncul dengan sendirinya.
     * Itu memang yang diinginkan — sebuah kolom baru baru layak dicatat
     * setelah ada halaman yang menampilkannya.
     *
     * Status approval (`status`, `status_*`, `tgl_approve_*`) tidak ikut walau
     * tampil jelas di layar. Nilainya lahir dari seseorang menekan setuju atau
     * tolak; "memperbaikinya" berarti menulis ulang riwayat siapa menyetujui
     * apa, dan itu urusan alur approval, bukan koreksi data.
     *
     * @return array<string, array<string, mixed>>
     */
    public function fieldModul(string $slug): array
    {
        return (array) config("perbaikan_data.modul.{$slug}.field", []);
    }

    /**
     * Nama tabel yang ditunjuk sebuah modul.
     *
     * Modul bukan padanan satu-satu dengan tabel. Tiga modul Pembelian Bahan
     * menunjuk baris yang sama persis, dipisah hanya untuk mengelompokkan kolom
     * biaya impor supaya labelnya terbaca. Yang menentukan "record mana yang
     * sedang dikoreksi" adalah tabel dan id barisnya, bukan modulnya — dan
     * itu yang dipakai memutuskan kolom apa saja yang boleh ditawarkan.
     */
    public function tabelModul(string $slug): string
    {
        $kelas = config("perbaikan_data.modul.{$slug}.model");

        return is_string($kelas) && class_exists($kelas) ? (new $kelas)->getTable() : $slug;
    }

    public function katalogKolom(): array
    {
        $hasil = [];

        foreach ((array) config('perbaikan_data.modul', []) as $slug => $modul) {
            foreach ($this->fieldModul($slug) as $field => $definisi) {
                $hasil[] = [
                    'nilai' => $slug . '::' . $field,
                    'modul' => $slug,
                    'tabel' => $this->tabelModul($slug),
                    'field' => $field,
                    'label' => ($modul['label'] ?? $slug) . ' — ' . ($definisi['label'] ?? $field),
                    // Form mengganti kotak "Nilai baru" dengan pemilih bahan
                    // untuk tipe tambah_bahan.
                    'tipe' => $definisi['tipe'] ?? 'string',
                ];
            }
        }

        return $hasil;
    }

    /**
     * Definisi satu kolom dari daftar putih.
     *
     * @throws PerbaikanDataDitolak kalau modul atau kolomnya tidak terdaftar
     */
    public function definisiField(string $modul, string $field): array
    {
        $definisi = $this->fieldModul($modul)[$field] ?? null;

        if (! is_array($definisi)) {
            throw new PerbaikanDataDitolak(
                "Kolom {$field} pada {$modul} tidak ada, jadi tidak bisa dicatat sebagai koreksi."
            );
        }

        return $definisi + ['tipe' => 'string'];
    }

    /**
     * Apakah kolom ini mewajibkan lampiran bukti.
     */
    public function wajibLampiran(string $modul, string $field): bool
    {
        return (bool) ($this->definisiField($modul, $field)['wajib_lampiran'] ?? false);
    }

    /**
     * Nilai kolom yang tersimpan sekarang, sudah dinormalkan jadi teks.
     *
     * Dipakai form pengajuan untuk membekukan nilai lama, dan dipakai lagi saat
     * eksekusi untuk memastikan angkanya belum berubah sejak diajukan.
     */
    public function nilaiSekarang(string $modul, int $modulId, string $field): ?string
    {
        $definisi = $this->definisiField($modul, $field);
        $record = $this->record($modul, $modulId);

        return $this->normalkan($this->nilaiMentah($record, $field, $definisi), $definisi['tipe']);
    }

    /**
     * Isi satu kolom pada sebuah record, sebelum dinormalkan.
     *
     * Sebagian nilai yang tampil di layar sebagai kolom tersendiri sebenarnya
     * tersimpan di dalam kolom JSON — harga satuan baris pembelian tinggal di
     * `details`, bukan di kolom `unit_price`. Bagi pengaju bedanya tidak ada:
     * dia melihat "Harga Satuan" di halaman dan itu yang salah ketik.
     *
     * Tanpa jalur ini kolomnya masih bisa dipasang di config, tapi nilai
     * lamanya selalu terbaca kosong. Itu bukan sekadar tampilan yang jelek:
     * pemeriksaan di terapkan() membandingkan nilai lama yang dicatat dengan
     * isi database sekarang, dan dua-duanya null akan selalu cocok — harga
     * yang keburu diubah orang lain sejak pengajuan dibuat tidak akan
     * ketahuan, dan baris auditnya mencatat "dari (kosong)" untuk angka yang
     * sebenarnya ada isinya.
     *
     * Yang didukung hanya JSON berisi satu objek datar. Bentuk daftar (satu
     * baris per lot alokasi) sengaja dikembalikan null, bukan diambil elemen
     * pertamanya: kalau nilainya lebih dari satu, tidak ada satu angka yang
     * jujur bisa dicatat sebagai nilai lama.
     *
     * Jalur `relasi` mengurus kolom penunjuk. Yang dicatat untuk `bahan_id`
     * bukan angkanya melainkan nama bahannya, karena angka id tidak pernah
     * tampil di halaman mana pun: baris audit "1769 → 189" praktis tidak bisa
     * diperiksa tanpa membuka database, sedangkan "9.5*5 09 side passive
     * buzzer → Buzzer 5V" langsung terbaca. Kolom yang tercatat di audit tetap
     * `bahan_id` apa adanya, jadi barisnya masih menunjuk kolom yang benar.
     */
    private function nilaiMentah(Model $record, string $field, array $definisi)
    {
        // Bahan yang ditambahkan belum punya baris, jadi nilai lamanya selalu kosong.
        if ($this->tambahBahan($definisi)) {
            return null;
        }

        $relasi = $definisi['relasi'] ?? null;

        if (is_array($relasi)) {
            $tujuan = $record->{$relasi['nama']};

            return $tujuan ? $tujuan->{$relasi['kolom']} : null;
        }

        $json = $definisi['json'] ?? null;

        if (! is_array($json)) {
            return $record->{$field};
        }

        $isi = $record->{$json['kolom']} ?? null;

        if (is_string($isi)) {
            $isi = json_decode($isi, true);
        }

        if (! is_array($isi) || array_is_list($isi)) {
            return null;
        }

        return $isi[$json['key']] ?? null;
    }

    /**
     * Nilai satu kolom pada record yang sudah dimuat, dalam bentuk baku.
     *
     * Sama dengan nilaiSekarang() tanpa query-nya: impor Excel memeriksa sampai
     * seribu baris sekaligus dan recordnya sudah di tangan.
     */
    public function nilaiDariRecord(string $modul, Model $record, string $field): ?string
    {
        $definisi = $this->definisiField($modul, $field);

        return $this->normalkan($this->nilaiMentah($record, $field, $definisi), $definisi['tipe']);
    }

    /**
     * Semua record sebuah modul yang kode transaksinya ada di $kode, lengkap
     * dengan penanda yang bisa dipakai menunjuk barisnya.
     *
     * Dipakai impor Excel, jadi pencocokannya harus persis, bukan LIKE seperti
     * opsiRecord(): di sana orang memilih dari daftar, di sini tidak ada yang
     * melihat hasil tebakannya sebelum pratinjau.
     *
     * Induknya dicari lebih dulu, baru barisnya lewat kunci asing. whereHas()
     * akan memeriksa induk untuk tiap baris dari puluhan ribu baris detail.
     *
     * @param  array<int, string>  $kode
     * @return array<int, array{record: Model, kode: string, label: string, penanda: array<int, string>}>
     */
    public function recordPerKode(string $modul, array $kode): array
    {
        $konfigurasi = $this->konfigurasiModul($modul);
        $kelas = $konfigurasi['model'];
        $kode = array_values(array_unique(array_map('strval', $kode)));

        if (! isset($konfigurasi['induk'])) {
            if (! isset($konfigurasi['kode'])) {
                return [];
            }

            return $kelas::query()->whereIn($konfigurasi['kode'], $kode)->get()
                ->map(fn ($record) => [
                    'record' => $record,
                    'kode' => (string) $record->{$konfigurasi['kode']},
                    'label' => (string) $record->{$konfigurasi['kode']},
                    'penanda' => [],
                ])->all();
        }

        $namaInduk = $konfigurasi['induk']['relasi'];
        $kolomKode = $konfigurasi['induk']['kode'];
        $relasi = (new $kelas)->{$namaInduk}();
        $kunciInduk = $relasi->getOwnerKeyName();

        $induk = $relasi->getRelated()->newQuery()->whereIn($kolomKode, $kode)->get()->keyBy($kunciInduk);

        if ($induk->isEmpty()) {
            return [];
        }

        $jalurUnit = $this->jalurUnit($konfigurasi);
        $relasiBahan = $konfigurasi['label_relasi']['relasi'] ?? null;
        $query = $kelas::query()->whereIn($relasi->getForeignKeyName(), $induk->keys()->all());

        if ($relasiBahan !== null) {
            $query->with($relasiBahan);
        }

        foreach ($jalurUnit as $jalur) {
            $query->with($jalur['relasi']);
        }

        $adaSerial = $jalurUnit !== [] || ! empty($konfigurasi['label_unit'])
            || isset($konfigurasi['field']['serial_number']);

        return $query->get()->map(function ($record) use (
            $induk, $relasi, $kolomKode, $konfigurasi, $relasiBahan, $jalurUnit, $adaSerial
        ) {
            $kodeInduk = (string) $induk[$record->{$relasi->getForeignKeyName()}]->{$kolomKode};
            $bahan = $relasiBahan !== null ? $record->{$relasiBahan} : null;
            $nama = $bahan?->{$konfigurasi['label_relasi']['kolom'] ?? ''};

            if (blank($nama) && isset($konfigurasi['label_kolom'])) {
                $nama = $record->{$konfigurasi['label_kolom']};
            }

            $unit = $jalurUnit !== [] && blank($bahan) ? $this->penandaUnit($record, $jalurUnit) : null;

            $penanda = array_filter([
                $bahan?->kode_bahan,
                $nama,
                $unit,
                $adaSerial ? $record->serial_number : null,
            ], 'filled');

            return [
                'record' => $record,
                'kode' => $kodeInduk,
                'label' => $kodeInduk . ' — ' . ($nama ?: $unit ?: ($adaSerial ? $record->serial_number : null) ?: '#' . $record->getKey()),
                'penanda' => array_values(array_unique(array_map('strval', $penanda))),
            ];
        })->all();
    }

    /**
     * Kode record target untuk ditampilkan, mis. "KBM - 0001".
     *
     * Untuk tabel detail, kodenya diambil dari induknya: baris detail tidak
     * punya kode sendiri yang dikenali pengguna.
     */
    public function kodeRecord(string $modul, int $modulId): ?string
    {
        return $this->kodeDari(
            $this->record($modul, $modulId),
            $this->konfigurasiModul($modul)
        );
    }

    /**
     * Kode transaksi per baris perubahan, dikunci id barisnya.
     *
     * Dipakai halaman detail pengajuan dan detail penunjukan menggantikan
     * "#123" yang tidak berarti apa-apa bagi pengaju. rescue() dipakai karena
     * recordnya bisa saja sudah tidak ada — satu baris yang gagal ditelusuri
     * tidak boleh menggagalkan seluruh halaman, cukup baris itu jatuh ke
     * tampilan id mentah.
     */
    public function kodePerTarget(Collection $target): Collection
    {
        return $target->mapWithKeys(fn ($baris) => [
            $baris->id => rescue(
                fn () => $this->kodeRecord($baris->modul, (int) $baris->modul_id),
                null,
                false
            ),
        ]);
    }

    /**
     * Kode yang dikenali pengguna dari satu record yang sudah dimuat.
     *
     * Dipisah dari kodeRecord() supaya opsiRecord() bisa memakainya tanpa
     * memuat ulang recordnya satu per satu: memanggil kodeRecord() di dalam
     * loop berarti satu query find() per baris pilihan.
     */
    private function kodeDari(Model $record, array $konfigurasi): ?string
    {
        if (isset($konfigurasi['induk'])) {
            $induk = $record->{$konfigurasi['induk']['relasi']};

            return $induk ? (string) $induk->{$konfigurasi['induk']['kode']} : null;
        }

        return isset($konfigurasi['kode']) ? (string) $record->{$konfigurasi['kode']} : null;
    }

    /**
     * Ikutkan label record ke dalam pencarian, bukan cuma kode transaksinya.
     *
     * Dipanggil di dalam closure `where` supaya syarat ini menjadi OR terhadap
     * syarat kode, bukan menggantikannya.
     *
     * Tanpa ini pencariannya cuma menyentuh kode induk, dan nama bahan yang
     * jelas-jelas tertulis di tiap pilihan tidak bisa dipakai untuk mencarinya.
     * Akibatnya fatal pada transaksi besar: satu produksi bisa punya seratus
     * baris bahan sementara daftarnya dipotong belasan, jadi bahan yang barisnya
     * paling tua tidak akan pernah muncul dan tidak ada cara mengetiknya.
     *
     * Dua sumber label dicoba dua-duanya, sama seperti saat labelnya dirakit.
     */
    private function cocokkanLabel($query, array $konfigurasi, string $cari): void
    {
        if (isset($konfigurasi['label_relasi'])) {
            $query->orWhereHas(
                $konfigurasi['label_relasi']['relasi'],
                fn ($q) => $q->where($konfigurasi['label_relasi']['kolom'], 'like', '%' . $cari . '%')
            );
        }

        if (isset($konfigurasi['label_kolom'])) {
            $query->orWhere($konfigurasi['label_kolom'], 'like', '%' . $cari . '%');
        }

        // Kode unit dan serial number ikut dicari, karena keduanya yang tertulis
        // di label baris unit. Tanpa ini kode unit yang tercetak di dokumen
        // tidak menemukan apa-apa.
        $jalurUnit = $this->jalurUnit($konfigurasi);

        if ($jalurUnit !== []) {
            foreach ($jalurUnit as $jalur) {
                $query->orWhereHas(
                    $jalur['relasi'],
                    fn ($q) => $q->where($jalur['kolom'], 'like', '%' . $cari . '%')
                );
            }

            $query->orWhere('serial_number', 'like', '%' . $cari . '%');
        }
    }

    /**
     * Jalur relasi menuju kode unit untuk modul yang bertanda `label_unit`.
     *
     * Daftar jalurnya satu untuk semua modul (`jalur_unit` di config), tapi
     * tidak semua model punya semua relasinya: baris proyek RnD dan garansi
     * tidak punya relasi produk jadi. Jalur yang relasi pertamanya tidak ada
     * dilewati di sini, supaya pemanggilnya tidak perlu tahu modelnya.
     *
     * @return array<int, array{relasi: string, kolom: string}>
     */
    private function jalurUnit(array $konfigurasi): array
    {
        if (empty($konfigurasi['label_unit'])) {
            return [];
        }

        $contoh = new $konfigurasi['model'];

        return array_values(array_filter(
            config('perbaikan_data.jalur_unit', []),
            fn ($jalur) => method_exists($contoh, explode('.', $jalur['relasi'])[0])
        ));
    }

    /**
     * Penanda unit untuk baris detail yang bukan bahan.
     *
     * Kode unitnya dicari lewat relasi lebih dulu. Serial number hanya jadi
     * cadangan: dicocokkan ke daftar QC, ia cuma menemukan sebagian baris,
     * sedangkan kunci relasinya terisi pada hampir semua.
     *
     * @param  array<int, array{relasi: string, kolom: string}>  $jalurUnit
     */
    private function penandaUnit(Model $record, array $jalurUnit): ?string
    {
        foreach ($jalurUnit as $jalur) {
            $simpul = $record;

            foreach (explode('.', $jalur['relasi']) as $relasi) {
                $simpul = $simpul?->{$relasi};
            }

            $kode = $simpul?->{$jalur['kolom']};

            if (filled($kode)) {
                return (string) $kode;
            }
        }

        $serial = $record->serial_number ?? null;

        return filled($serial) ? (string) $serial : null;
    }

    /**
     * Daftar record yang bisa dipilih pada satu modul, untuk dropdown pencarian.
     *
     * Selalu dibatasi $batas baris. Modul seperti bahan masuk punya puluhan ribu
     * baris; mengirim semuanya ke browser akan membuat form-nya berhenti bisa
     * dipakai justru pada modul yang paling sering dikoreksi. Yang dikirim
     * adalah hasil pencarian, dan tanpa kata pencarian yang dikirim adalah
     * $batas record terbaru — itu yang paling mungkin dicari.
     *
     * Nilai kolom setiap record ikut dikirim supaya kolom "nilai lama" terisi
     * begitu pilihannya diklik, tanpa permintaan kedua ke server. Nilai ini
     * tidak dipercaya saat penyimpanan — store() membacanya ulang dari
     * database — tapi tanpa ditampilkan, pengaju hanya bisa menebak apa yang
     * dikoreksinya.
     *
     * @return array<int, array{modul_id: int, kode: string, label: string, nilai: array<string, ?string>}>
     */
    public function opsiRecord(string $modul, ?string $cari = null, int $batas = 30): array
    {
        $konfigurasi = $this->konfigurasiModul($modul);
        $kelas = $konfigurasi['model'];
        $cari = trim((string) $cari);

        $query = $kelas::query()->orderByDesc((new $kelas)->getKeyName());

        if (isset($konfigurasi['induk'])) {
            $relasiInduk = $konfigurasi['induk']['relasi'];
            $kodeInduk = $konfigurasi['induk']['kode'];

            $query->with($relasiInduk);

            if ($cari !== '') {
                $query->where(function ($q) use ($relasiInduk, $kodeInduk, $cari, $konfigurasi) {
                    $q->whereHas(
                        $relasiInduk,
                        fn ($induk) => $induk->where($kodeInduk, 'like', '%' . $cari . '%')
                    );

                    $this->cocokkanLabel($q, $konfigurasi, $cari);
                });
            }
        } else {
            $kolomKode = $konfigurasi['kode'] ?? null;

            if ($kolomKode === null) {
                throw new PerbaikanDataDitolak(
                    "Modul {$modul} belum punya kolom kode, jadi recordnya tidak bisa dipilih dari daftar."
                );
            }

            if ($cari !== '') {
                $query->where(function ($q) use ($kolomKode, $cari, $konfigurasi) {
                    $q->where($kolomKode, 'like', '%' . $cari . '%');

                    $this->cocokkanLabel($q, $konfigurasi, $cari);
                });
            }
        }

        if (isset($konfigurasi['label_relasi'])) {
            $query->with($konfigurasi['label_relasi']['relasi']);
        }

        // Jalur unit dimuat di muka juga: tanpa ini tiap baris unit memicu dua
        // sampai tiga query lagi, dan daftarnya bisa memuat ratusan baris.
        $jalurUnit = $this->jalurUnit($konfigurasi);

        foreach ($jalurUnit as $jalur) {
            $query->with($jalur['relasi']);
        }

        // Relasi yang dipakai membaca nilai kolom penunjuk ikut dimuat di muka.
        // Daftar ini berisi sampai 200 baris dan nilai SETIAP kolom dibaca untuk
        // tiap baris, jadi tanpa ini satu kali buka dropdown berarti 200 query
        // tambahan. Kebetulan sering sama dengan `label_relasi`; with() yang
        // ganda tidak merugikan.
        foreach ($this->fieldModul($modul) as $definisi) {
            if (isset($definisi['relasi']['nama'])) {
                $query->with($definisi['relasi']['nama']);
            }
        }

        $field = array_keys($this->fieldModul($modul));

        return $query->limit($batas)->get()->map(function ($record) use ($modul, $konfigurasi, $field, $jalurUnit) {
            $kode = (string) ($this->kodeDari($record, $konfigurasi) ?? '');
            $label = $kode !== '' ? $kode : '#' . $record->getKey();

            // Dua sumber label tambahan, dicoba berurutan: `label_relasi`
            // untuk nama yang harus diambil dari tabel lain, `label_kolom`
            // untuk nama yang tersimpan di barisnya sendiri.
            //
            // Dicoba berurutan, bukan salah satu saja. Baris pengajuan
            // pembelian menyimpan `nama_bahan` sendiri, tapi kosong pada 2.356
            // dari 2.866 barisnya — namanya ada di tabel bahan lewat
            // `bahan_id`. Yang memakai satu sumber saja akan kehilangan nama
            // pada sebagian besar baris, dan daftar pilihannya jadi berisi
            // baris-baris yang tampak kembar.
            $tambahan = null;

            if (isset($konfigurasi['label_relasi'])) {
                $tambahan = optional($record->{$konfigurasi['label_relasi']['relasi']})
                    ->{$konfigurasi['label_relasi']['kolom']};
            }

            if (blank($tambahan) && isset($konfigurasi['label_kolom'])) {
                $tambahan = $record->{$konfigurasi['label_kolom']};
            }

            // Baris yang isinya unit produk tidak punya nama bahan. Kode
            // unitnya yang membedakan: satu proyek bisa mengambil belasan unit
            // dengan kode induk yang sama.
            if (blank($tambahan) && $jalurUnit !== []) {
                $tambahan = $this->penandaUnit($record, $jalurUnit);
            }

            if (filled($tambahan)) {
                $label .= ' — ' . $tambahan;
            } elseif (isset($konfigurasi['induk'])) {
                // Baris detail tanpa nama sama sekali. Kode induknya sama untuk
                // semua saudaranya, jadi tanpa penanda ini pilihannya tampil
                // identik dan tidak ada cara memilih yang dimaksud.
                $label .= ' #' . $record->getKey();
            }

            $nilai = [];

            foreach ($field as $nama) {
                $definisi = $this->definisiField($modul, $nama);
                $nilai[$nama] = $this->normalkan(
                    $this->nilaiMentah($record, $nama, $definisi),
                    $definisi['tipe']
                );
            }

            return [
                'modul_id' => (int) $record->getKey(),
                'kode' => $kode,
                'label' => $label,
                'nilai' => $nilai,
            ];
        })->all();
    }

    /**
     * Record dari SEMUA modul milik jenis yang dicentang, dalam satu daftar.
     *
     * Urutan pengisian form mengikuti cara orang berpikir soal koreksinya:
     * jenis pengajuan, lalu transaksi mana, baru kolom mana yang salah. Yang
     * pertama diingat pengaju adalah kode transaksinya — dia datang membawa
     * dokumen di tangan — bukan nama kolomnya.
     *
     * Sebelumnya kolom harus dipilih lebih dulu, semata karena kolom itu yang
     * menentukan tabel mana yang dicari. Itu urutan yang nyaman bagi mesin dan
     * canggung bagi orang.
     *
     * Satu kode transaksi bisa menunjuk lebih dari satu record: barisnya
     * sendiri, dan tiap baris detail di bawahnya. Karena itu label tiap pilihan
     * menyebut modulnya — "PBL-001 · Pengajuan Pembelian Bahan" berbeda dari
     * "PBL-001 — Resistor 10k · Baris Pengajuan Pembelian". Tanpa itu daftarnya
     * berisi baris-baris yang tampak kembar.
     *
     * Jatah per modul dibatasi, bukan hanya totalnya. Tanpa itu satu modul yang
     * kodenya banyak cocok akan menghabiskan seluruh daftar, dan modul lain
     * pada jenis yang sama tidak pernah muncul sama sekali.
     *
     * Record induk ditaruh di atas baris detailnya. Yang diingat pengaju adalah
     * transaksinya, jadi transaksi itu sendiri harus jadi pilihan pertama yang
     * terbaca; baris-baris bahannya menyusul di belakang. Sebelumnya urutannya
     * mengikuti urutan penulisan di config, dan pada Produksi Produk Setengah
     * Jadi itu berarti seratus baris bahan lebih dulu, dengan transaksinya
     * sendiri terkubur di bawah.
     *
     * Jatahnya melebar begitu ada kata pencarian. Tanpa kata pencarian daftarnya
     * cuma jendela ke record terbaru, dan sempit memang benar. Begitu pengaju
     * mengetik kode transaksinya, yang diminta sudah spesifik — satu produksi
     * bisa punya seratus baris bahan, dan memotongnya di belasan membuat
     * sebagian besar barisnya mustahil dipilih.
     *
     * Kalau masih ada sisa yang tidak terkirim, itu ikut dilaporkan lewat
     * `terpotong`. Pemotongan yang diam adalah cara paling pasti membuat orang
     * menyimpulkan datanya tidak ada.
     *
     * @param  array<int, string>  $jenis  label jenis pengajuan yang dicentang
     * @return array{opsi: array<int, array<string, mixed>>, terpotong: bool}
     */
    public function opsiRecordJenis(array $jenis, ?string $cari = null, int $batas = 30): array
    {
        $peta = $this->modulPerJenis();
        $slugTerpilih = [];

        foreach ($jenis as $satu) {
            foreach ($peta[$satu] ?? [] as $slug) {
                $slugTerpilih[$slug] = true;
            }
        }

        $slugTerpilih = array_keys($slugTerpilih);

        if ($slugTerpilih === []) {
            return ['opsi' => [], 'terpotong' => false];
        }

        // Induk dulu, baru barisnya. usort() stabil sejak PHP 8.0, jadi urutan
        // config tetap terjaga di dalam masing-masing kelompok.
        usort($slugTerpilih, fn ($a, $b) => $this->tingkatModul($a) <=> $this->tingkatModul($b));

        $cari = trim((string) $cari);

        // Dibagi rata, minimal lima per modul. Membagi persis rata pada jenis
        // dengan banyak modul menyisakan satu baris per modul — terlalu sedikit
        // untuk bisa dikenali sebagai daftar.
        $jatah = $cari !== ''
            ? self::BATAS_PENCARIAN
            : max(5, (int) ceil($batas / count($slugTerpilih)));

        $hasil = [];
        $terpotong = false;

        foreach ($slugTerpilih as $slug) {
            $label = config("perbaikan_data.modul.{$slug}.label", $slug);

            try {
                // Satu lebih banyak dari jatahnya, semata untuk tahu apakah
                // masih ada sisa. Lebih murah daripada query hitung terpisah.
                $opsi = $this->opsiRecord($slug, $cari, $jatah + 1);
            } catch (PerbaikanDataDitolak $e) {
                // Satu modul yang belum punya kolom kode tidak boleh membuat
                // seluruh daftar gagal: modul lain pada jenis yang sama masih
                // berguna, dan yang salah confignya, bukan pencarian ini.
                continue;
            }

            if (count($opsi) > $jatah) {
                $terpotong = true;
                $opsi = array_slice($opsi, 0, $jatah);
            }

            $tabel = $this->tabelModul($slug);

            foreach ($opsi as $satu) {
                // Baris yang sama tidak boleh muncul berkali-kali hanya karena
                // beberapa modul menunjuk tabel yang sama. Yang dipilih pengaju
                // adalah recordnya; kolom milik modul saudaranya tetap ikut
                // ditawarkan sesudahnya, karena penyaringannya per tabel.
                $kunci = $tabel . '#' . $satu['modul_id'];

                if (isset($hasil[$kunci])) {
                    continue;
                }

                $satu['modul'] = $slug;
                $satu['tabel'] = $tabel;
                $satu['label'] = $satu['label'] . ' · ' . $label;
                $hasil[$kunci] = $satu;
            }
        }

        $batasGabungan = $cari !== ''
            ? self::BATAS_PENCARIAN
            : max($batas, count($slugTerpilih) * 5);

        $opsi = array_values($hasil);

        if (count($opsi) > $batasGabungan) {
            $terpotong = true;
            $opsi = array_slice($opsi, 0, $batasGabungan);
        }

        return ['opsi' => $opsi, 'terpotong' => $terpotong];
    }

    /**
     * 0 untuk record induk, 1 untuk baris detailnya. Dipakai mengurutkan modul.
     */
    private function tingkatModul(string $slug): int
    {
        return config("perbaikan_data.modul.{$slug}.induk") === null ? 0 : 1;
    }

    /**
     * Catat satu koreksi ke jejak audit. TIDAK mengubah data yang dikoreksi.
     *
     * Modul Perbaikan Data adalah pencatatan, bukan pelaksana. Perubahan
     * datanya sendiri dikerjakan tim software langsung di database, karena
     * sebagian besar koreksi menyentuh angka yang punya salinan di tempat lain
     * — qty sebuah lot ikut hidup di `sisa`, di alokasi FIFO baris konsumsi,
     * dan di sub total transaksi hilirnya. Yang bisa memutuskan mana saja yang
     * ikut disesuaikan adalah orang yang melihat kasusnya, bukan aturan umum
     * yang ditulis sekali untuk seluruh kolom.
     *
     * Karena itu method ini menulis SATU baris: jejaknya. Yang dijaga bukan
     * keutuhan stok — itu di luar jangkauannya — melainkan kejujuran
     * catatannya:
     *
     * 1. Kolomnya harus benar-benar ada, di config atau di skema tabelnya.
     *    Baris audit yang menunjuk kolom karangan tidak bisa ditelusuri.
     * 2. `nilai_lama` harus masih cocok dengan isi database saat dicatat. Kalau
     *    sudah berubah, catatannya akan menyesatkan pembacanya nanti: dia akan
     *    mengira perubahannya dari nilai yang sebenarnya sudah lama tidak ada.
     * 3. Nilai barunya harus berbeda. Mencatat "diubah dari X jadi X" hanya
     *    menambah baris tanpa menambah keterangan.
     *
     * Kunci $koreksi: modul, modul_id, field, nilai_lama, nilai_baru, alasan,
     * pengaju_id, approver_id, perbaikan_data_id (opsional),
     * ip_address (opsional).
     *
     * @throws PerbaikanDataDitolak
     */
    public function terapkan(array $koreksi): AuditPerubahanData
    {
        foreach (['modul', 'modul_id', 'field', 'alasan'] as $wajib) {
            if (blank($koreksi[$wajib] ?? null)) {
                throw new PerbaikanDataDitolak("Data koreksi tidak lengkap: {$wajib} kosong.");
            }
        }

        if (! array_key_exists('nilai_lama', $koreksi)) {
            throw new PerbaikanDataDitolak(
                'Data koreksi tidak lengkap: nilai lama tidak disertakan, jadi tidak bisa dipastikan datanya belum berubah.'
            );
        }

        $modul = (string) $koreksi['modul'];
        $modulId = (int) $koreksi['modul_id'];
        $field = (string) $koreksi['field'];
        $definisi = $this->definisiField($modul, $field);

        $record = $this->record($modul, $modulId);

        $nilaiSekarang = $this->normalkan($this->nilaiMentah($record, $field, $definisi), $definisi['tipe']);
        $nilaiLamaDicatat = $this->normalkan($koreksi['nilai_lama'], $definisi['tipe']);

        if ($nilaiSekarang !== $nilaiLamaDicatat) {
            throw new PerbaikanDataDitolak(sprintf(
                'Pencatatan dibatalkan: nilai %s di database sekarang %s, sedangkan yang dicatat sebagai '
                . 'nilai lama %s. Segarkan halamannya dan catat ulang dengan nilai terbaru.',
                $definisi['label'] ?? $field,
                $nilaiSekarang ?? '(kosong)',
                $nilaiLamaDicatat ?? '(kosong)'
            ));
        }

        $tambahBahan = $this->tambahBahan($definisi);

        // Diperiksa ulang saat dicatat, bukan hanya saat diajukan: bahannya bisa
        // saja sudah dimasukkan orang lain di antara keduanya, dan mencatat
        // "ditambahkan" untuk baris yang sudah ada akan menyesatkan.
        $nilaiBaru = $tambahBahan
            ? $this->periksaTambahBahan($modul, $modulId, $field, $koreksi['nilai_baru'] ?? null)
            : $this->normalkan($koreksi['nilai_baru'] ?? null, $definisi['tipe']);

        if ($nilaiBaru === $nilaiSekarang) {
            throw new PerbaikanDataDitolak('Nilai barunya sama dengan yang tersimpan, tidak ada yang perlu dicatat.');
        }

        $pengajuId = $koreksi['pengaju_id'] ?? null;
        $approverId = $koreksi['approver_id'] ?? null;

        return AuditPerubahanData::create([
            'perbaikan_data_id' => $koreksi['perbaikan_data_id'] ?? null,
            'modul' => $modul,
            'modul_id' => $modulId,
            // Tambah bahan menunjuk tabel detailnya. Barisnya baru dibuat tim
            // software sesudah pencatatan ini, jadi id-nya belum ada.
            'tabel_target' => $tambahBahan
                ? $record->{$definisi['detail']}()->getRelated()->getTable()
                : $record->getTable(),
            'baris_target_id' => $tambahBahan ? null : $record->getKey(),
            'field' => $field,
            'nilai_lama' => $nilaiSekarang,
            'nilai_baru' => $nilaiBaru,
            'alasan' => (string) $koreksi['alasan'],
            'pengaju_id' => $pengajuId,
            'approver_id' => $approverId,
            // Menyetujui permintaan sendiri. Tidak dilarang — melarangnya cuma
            // mendorong orang kembali menyunting database tanpa jejak sama
            // sekali — tapi harus terlihat saat diperiksa.
            //
            // Dulu yang dibandingkan pengaju dengan eksekutor. Perbandingan itu
            // ikut hilang bersama kolom eksekutor, dan memang bukan yang
            // penting: mencatat permintaan sendiri bukan apa-apa, menyetujui
            // permintaan sendiri baru kelemahan kontrol.
            'disetujui_sendiri' => $pengajuId !== null
                && $approverId !== null
                && (int) $pengajuId === (int) $approverId,
            'ip_address' => $koreksi['ip_address'] ?? null,
            'created_at' => Carbon::now('Asia/Jakarta'),
        ]);
    }

    /**
     * Periksa satu permintaan "Tambah Bahan" dan kembalikan bentuk bakunya.
     *
     * Menerima kiriman form (JSON berisi `bahan_id` atau `kode_bahan`, dan
     * `qty`) maupun bentuk baku yang sudah tersimpan, supaya pemeriksaan saat
     * diajukan dan saat dicatat memakai jalan yang sama.
     *
     * @throws PerbaikanDataDitolak
     */
    public function periksaTambahBahan(string $modul, int $modulId, string $field, $nilai): string
    {
        $definisi = $this->definisiField($modul, $field);

        if (! $this->tambahBahan($definisi)) {
            throw new PerbaikanDataDitolak("Kolom {$field} pada {$modul} bukan kolom Tambah Bahan.");
        }

        ['bahan' => $bahan, 'qty' => $qty] = $this->bacaTambahBahan($nilai);

        $record = $this->record($modul, $modulId);

        if ($record->{$definisi['detail']}()->where('bahan_id', $bahan->getKey())->exists()) {
            throw new PerbaikanDataDitolak(sprintf(
                '%s sudah ada di %s. Kalau jumlahnya yang salah, ajukan koreksi "Bahan — Jumlah" pada baris bahan itu.',
                trim((string) $bahan->nama_bahan),
                $this->kodeDari($record, $this->konfigurasiModul($modul)) ?: '#' . $modulId
            ));
        }

        $satuan = optional($bahan->dataUnit)->nama;

        return sprintf(
            '%s [%s] × %s%s',
            trim((string) $bahan->nama_bahan),
            $bahan->kode_bahan,
            $qty,
            filled($satuan) ? ' ' . $satuan : ''
        );
    }

    /**
     * Kode bahan dari bentuk baku "Tambah Bahan", untuk mengenali bahan yang
     * sama diajukan dua kali pada satu record.
     */
    public function kodeBahanTambahan(string $baku): ?string
    {
        return preg_match(self::POLA_TAMBAH_BAHAN, trim($baku), $cocok) ? $cocok[1] : null;
    }

    /**
     * Pilihan bahan untuk kotak "Tambah Bahan" di form, dicari lewat nama atau kode.
     *
     * @return array<int, array{id: int, label: string, satuan: ?string}>
     */
    public function opsiBahan(?string $cari = null, int $batas = 30): array
    {
        $cari = trim((string) $cari);

        $query = Bahan::query()->with('dataUnit')->orderBy('nama_bahan');

        // Teks yang sudah berbentuk label pilihan, "<nama> [<kode>]", dicari
        // lewat kodenya: nama maupun kode saja tidak mengandung label utuh itu,
        // jadi pencarian LIKE biasa selalu kosong untuknya.
        if (preg_match('/\[([^\[\]]+)\]\s*$/u', $cari, $cocok)) {
            $query->where('kode_bahan', trim($cocok[1]));
        } elseif ($cari !== '') {
            $query->where(function ($q) use ($cari) {
                $q->where('nama_bahan', 'like', '%' . $cari . '%')
                    ->orWhere('kode_bahan', 'like', '%' . $cari . '%');
            });
        }

        return $query->limit($batas)->get()->map(fn (Bahan $bahan) => [
            'id' => (int) $bahan->getKey(),
            'label' => trim((string) $bahan->nama_bahan) . ' [' . $bahan->kode_bahan . ']',
            'satuan' => optional($bahan->dataUnit)->nama,
        ])->all();
    }

    private function tambahBahan(array $definisi): bool
    {
        return ($definisi['tipe'] ?? null) === 'tambah_bahan';
    }

    /**
     * @return array{bahan: Bahan, qty: string}
     *
     * @throws PerbaikanDataDitolak
     */
    private function bacaTambahBahan($nilai): array
    {
        $isi = is_string($nilai) ? json_decode($nilai, true) : $nilai;
        $bahan = null;
        $qty = null;

        if (is_array($isi)) {
            $qty = $isi['qty'] ?? null;

            if (filled($isi['bahan_id'] ?? null)) {
                $bahan = Bahan::find((int) $isi['bahan_id']);
            } elseif (filled($isi['kode_bahan'] ?? null)) {
                $bahan = Bahan::where('kode_bahan', $isi['kode_bahan'])->first();
            }
        } elseif (is_string($nilai) && preg_match(self::POLA_TAMBAH_BAHAN, trim($nilai), $cocok)) {
            $bahan = Bahan::where('kode_bahan', $cocok[1])->first();
            $qty = $cocok[2];
        }

        if (! $bahan instanceof Bahan) {
            throw new PerbaikanDataDitolak('Bahan yang ditambahkan tidak ditemukan di master bahan. Pilih bahannya dari daftar.');
        }

        $qty = str_replace(',', '.', trim((string) $qty));

        if (! is_numeric($qty) || (float) $qty <= 0) {
            throw new PerbaikanDataDitolak('Jumlah bahan yang ditambahkan harus angka lebih dari 0.');
        }

        return ['bahan' => $bahan, 'qty' => $this->normalkan($qty, 'decimal')];
    }

    private function konfigurasiModul(string $modul): array
    {
        $konfigurasi = config("perbaikan_data.modul.{$modul}");

        if (! is_array($konfigurasi)) {
            throw new PerbaikanDataDitolak("Modul {$modul} tidak terdaftar sebagai modul yang bisa dikoreksi.");
        }

        return $konfigurasi;
    }

    /**
     * Record target sebuah modul.
     *
     * Melempar PerbaikanDataDitolak, bukan ModelNotFoundException: pemanggilnya
     * menangkap satu jenis pengecualian untuk semua sebab penolakan, dan
     * halaman 404 di tengah proses pencatatan tidak menjelaskan apa pun kepada
     * yang mengerjakannya.
     */
    private function record(string $modul, int $modulId): Model
    {
        $kelas = $this->konfigurasiModul($modul)['model'];
        $record = $kelas::find($modulId);

        if (! $record instanceof Model) {
            throw new PerbaikanDataDitolak(
                "Baris #{$modulId} pada modul {$modul} tidak ditemukan, mungkin sudah dihapus."
            );
        }

        return $record;
    }

    /**
     * Samakan bentuk nilai jadi teks sebelum dibandingkan dan disimpan.
     *
     * Perbandingan nilai lama harus tahan terhadap perbedaan bentuk yang tidak
     * mengubah arti: 1000 dari form dan "1000.00" dari database adalah angka
     * yang sama, dan menolak koreksi karena itu hanya akan membingungkan.
     */
    private function normalkan($nilai, string $tipe): ?string
    {
        if ($nilai === null || $nilai === '') {
            return null;
        }

        return match ($tipe) {
            'decimal' => rtrim(rtrim(number_format($this->bacaAngka($nilai), 4, '.', ''), '0'), '.'),
            'datetime' => Carbon::parse($nilai)->format('Y-m-d H:i:s'),
            default => trim((string) $nilai),
        };
    }

    /**
     * Baca angka dari database maupun ketikan orang.
     *
     * `(float) "207,24"` di PHP berhenti di koma dan menghasilkan 207. Itu yang
     * terjadi pada tiket PD-20261217151725-LJGE: 52 baris audit tercatat tanpa
     * desimalnya. Ketikan dengan koma dibaca sebagai format Indonesia (titik =
     * ribuan, koma = desimal). Tanpa koma, satu titik adalah desimal, karena
     * begitulah bentuk dari database dan dari normalkan sendiri ("146.6667").
     * Lebih dari satu titik pasti pemisah ribuan ("1.109.909").
     *
     * @throws PerbaikanDataDitolak kalau bukan angka
     */
    private function bacaAngka($nilai): float
    {
        if (is_int($nilai) || is_float($nilai)) {
            return (float) $nilai;
        }

        $teks = preg_replace('/^rp\.?/i', '', str_replace([' ', "\u{00A0}"], '', trim((string) $nilai)));

        if (str_contains($teks, ',')) {
            $teks = str_replace(',', '.', str_replace('.', '', $teks));
        } elseif (substr_count($teks, '.') > 1) {
            $teks = str_replace('.', '', $teks);
        }

        if (! is_numeric($teks)) {
            throw new PerbaikanDataDitolak("Nilai \"{$nilai}\" bukan angka.");
        }

        return (float) $teks;
    }

    /**
     * Angka baku untuk diisikan kembali ke kotak "Nilai baru".
     *
     * "1.234" ditolak angkaDariForm() karena titiknya bisa berarti ribuan.
     * Ditulis "1.2340" nilainya sama dan tidak ambigu lagi.
     */
    public function angkaUntukForm(?string $baku): ?string
    {
        return $baku !== null && preg_match('/^-?\d{1,3}\.\d{3}$/', $baku) ? $baku . '0' : $baku;
    }

    /**
     * Periksa angka baru yang diketik di form pengajuan dan simpan bentuk bakunya.
     *
     * "1.500" bisa berarti seribu lima ratus (ribuan) atau satu koma lima
     * (desimal). Daripada menebak dan mencatat harga yang salah seribu kali
     * lipat, pengaju diminta menuliskannya tanpa ragu.
     *
     * @throws PerbaikanDataDitolak
     */
    public function angkaDariForm($nilai, string $label): ?string
    {
        if ($nilai === null || trim((string) $nilai) === '') {
            return null;
        }

        $teks = trim((string) $nilai);

        if (! str_contains($teks, ',') && preg_match('/^-?(rp\.?\s*)?\d{1,3}\.\d{3}$/i', $teks)) {
            throw new PerbaikanDataDitolak(
                "Nilai baru {$label} \"{$teks}\" ambigu: titiknya bisa pemisah ribuan atau desimal. "
                . 'Tulis tanpa titik ribuan (mis. 1500) atau pakai koma untuk desimal (mis. 1,5).'
            );
        }

        try {
            return $this->normalkan($teks, 'decimal');
        } catch (PerbaikanDataDitolak) {
            throw new PerbaikanDataDitolak("Nilai baru {$label} \"{$teks}\" bukan angka.");
        }
    }
}
