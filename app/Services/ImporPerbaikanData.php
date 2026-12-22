<?php

namespace App\Services;

use App\Exceptions\PerbaikanDataDitolak;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Baris perubahan Perbaikan Data dari berkas Excel.
 *
 * Kelas ini tidak menulis apa pun ke database. Hasilnya daftar baris yang
 * dikirim ke form, lalu disimpan lewat jalan yang sama dengan baris yang
 * diketik sendiri: store() tetap memeriksa ulang semuanya dan membaca nilai
 * lama dari database.
 *
 * Pengaju tidak tahu id baris, jadi barisnya ditunjuk dengan yang dia pegang:
 * jenis, kode transaksi, dan kode bahan atau serial number. Kalau gabungan itu
 * cocok ke lebih dari satu baris, barisnya ditolak, bukan ditebak.
 */
class ImporPerbaikanData
{
    public const SHEET_ISI = 'Isi Perbaikan';

    /** Batas baris terisi per berkas. */
    public const BATAS_BARIS = 1000;

    /** Baris Excel terjauh yang dibaca. */
    private const BARIS_DIBACA = 5000;

    /** Kode yang dicari sekali jalan, supaya barisnya tidak dimuat semua sekaligus. */
    private const KODE_PER_TARIKAN = 50;

    private const KOLOM = [
        'jenis' => 'Jenis',
        'kode' => 'Kode Transaksi',
        'penanda' => 'Kode Bahan / Serial Number',
        'kolom' => 'Kolom yang Dikoreksi',
        'nilai_baru' => 'Nilai Baru',
        'alasan' => 'Alasan',
    ];

    public function __construct(private PerbaikanDataService $layanan)
    {
    }

    /**
     * Kolom yang bisa diimpor, per jenis pengajuan.
     *
     * Label kolomnya dipakai sebagai pilihan dropdown di Excel dan dibaca balik
     * saat impor, jadi harus unik di dalam satu jenis dan satu tingkat (dokumen
     * atau baris bahan). Yang kembar diberi nama modulnya di belakang, misalnya
     * "Jumlah (Biaya Tambahan Proyek)".
     *
     * Tambah Bahan tidak ikut: isinya bahan dan jumlah sekaligus, tidak muat di
     * satu kotak Nilai Baru.
     *
     * @return array<string, array<int, array{modul: string, field: string, label: string, rinci: bool, definisi: array<string, mixed>}>>
     */
    public function kolomPerJenis(): array
    {
        $hasil = [];

        foreach ($this->layanan->modulPerJenis() as $jenis => $daftarModul) {
            $kolom = [];

            foreach ($daftarModul as $modul) {
                foreach ($this->layanan->fieldModul($modul) as $field => $definisi) {
                    if (($definisi['tipe'] ?? null) === 'tambah_bahan') {
                        continue;
                    }

                    $kolom[] = [
                        'modul' => $modul,
                        'field' => $field,
                        'label' => $definisi['label'] ?? $field,
                        'rinci' => config("perbaikan_data.modul.{$modul}.induk") !== null,
                        'definisi' => $definisi + ['tipe' => 'string'],
                    ];
                }
            }

            $jumlah = array_count_values(array_map(fn ($k) => $this->kunciLabel($k), $kolom));

            foreach ($kolom as &$satu) {
                if ($jumlah[$this->kunciLabel($satu)] > 1) {
                    $satu['label'] .= ' (' . config("perbaikan_data.modul.{$satu['modul']}.label", $satu['modul']) . ')';
                }
            }
            unset($satu);

            if ($kolom !== []) {
                $hasil[$jenis] = $kolom;
            }
        }

        return $hasil;
    }

    private function kunciLabel(array $kolom): string
    {
        return ($kolom['rinci'] ? 'baris|' : 'dokumen|') . $this->samakan($kolom['label']);
    }

    // ================= Membaca berkas =================

    /**
     * Baca berkas lalu periksa tiap barisnya terhadap database.
     *
     * @return array{baris: array<int, array<string, mixed>>, ringkasan: array{siap: int, dilewati: int, ditolak: int}}
     *
     * @throws PerbaikanDataDitolak kalau berkasnya sendiri tidak bisa dipakai
     */
    public function pratinjau(string $berkas): array
    {
        $baris = $this->periksa($this->baca($berkas));
        $ringkasan = ['siap' => 0, 'dilewati' => 0, 'ditolak' => 0];

        foreach ($baris as $satu) {
            $ringkasan[$satu['status']]++;
        }

        return ['baris' => $baris, 'ringkasan' => $ringkasan];
    }

    /**
     * @return array<int, array<string, mixed>> isi mentah per baris, plus `baris` = nomor baris Excel
     *
     * @throws PerbaikanDataDitolak
     */
    public function baca(string $berkas): array
    {
        // Baris kosong di sela isian tidak dihitung, jadi yang dibaca lebih
        // banyak dari batas barisnya. Sel di bawahnya tidak dibuang diam-diam:
        // $saringan->terpotong menggagalkan impornya.
        $saringan = new class(self::BARIS_DIBACA) implements IReadFilter
        {
            public bool $terpotong = false;

            public function __construct(private int $batas)
            {
            }

            public function readCell($columnAddress, $row, $worksheetName = '')
            {
                if ($row > $this->batas) {
                    $this->terpotong = true;

                    return false;
                }

                return strlen($columnAddress) === 1;
            }
        };

        try {
            $pembaca = IOFactory::createReader('Xlsx');
            $pembaca->setReadDataOnly(true);
            $nama = $pembaca->listWorksheetNames($berkas);
            $sheet = in_array(self::SHEET_ISI, $nama, true) ? self::SHEET_ISI : ($nama[0] ?? null);
            $pembaca->setLoadSheetsOnly($sheet);
            $pembaca->setReadFilter($saringan);
            $lembar = $pembaca->load($berkas)->getSheet(0);
        } catch (\Throwable $e) {
            throw new PerbaikanDataDitolak('Berkas Excel tidak terbaca. Pakai berkas .xlsx dari tombol "Unduh template Excel".');
        }

        if ($saringan->terpotong) {
            throw new PerbaikanDataDitolak(
                'Ada isi atau baris berformat di bawah baris ' . self::BARIS_DIBACA . '. Hapus baris yang tidak dipakai lalu unggah lagi.'
            );
        }

        [$barisKepala, $peta] = $this->cariKepala($lembar);
        $hasil = [];

        for ($nomor = $barisKepala + 1; $nomor <= $lembar->getHighestRow(); $nomor++) {
            $isi = ['baris' => $nomor];

            foreach ($peta as $kunci => $huruf) {
                $isi[$kunci] = $lembar->cellExists($huruf . $nomor)
                    ? $this->isiSel($lembar->getCell($huruf . $nomor))
                    : null;
            }

            if (array_filter(array_diff_key($isi, ['baris' => 1]), 'filled') === []) {
                continue;
            }

            if (count($hasil) >= self::BATAS_BARIS) {
                throw new PerbaikanDataDitolak(
                    'Berkas berisi lebih dari ' . self::BATAS_BARIS . ' baris. Bagi menjadi beberapa pengajuan.'
                );
            }

            $hasil[] = $isi;
        }

        if ($hasil === []) {
            throw new PerbaikanDataDitolak('Berkasnya belum berisi baris perubahan.');
        }

        return $hasil;
    }

    /**
     * Letak tiap kolom, dicari dari judulnya. Urutan kolom boleh berubah dan
     * kolom tambahan (mis. "Nilai Lama") diabaikan.
     *
     * @return array{0: int, 1: array<string, string>}
     */
    private function cariKepala(Worksheet $lembar): array
    {
        $dicari = array_map(fn ($judul) => $this->samakan($judul), self::KOLOM);
        $terbaik = [];

        for ($baris = 1; $baris <= 10; $baris++) {
            $peta = [];

            foreach (range('A', 'Z') as $huruf) {
                if (! $lembar->cellExists($huruf . $baris)) {
                    continue;
                }

                $isi = $this->isiSel($lembar->getCell($huruf . $baris));
                $kunci = is_string($isi)
                    ? array_search($this->samakan(str_replace('*', '', $isi)), $dicari, true)
                    : false;

                if ($kunci !== false && ! isset($peta[$kunci])) {
                    $peta[$kunci] = $huruf;
                }
            }

            if (count($peta) === count(self::KOLOM)) {
                return [$baris, $peta];
            }

            if (count($peta) > count($terbaik)) {
                $terbaik = $peta;
            }
        }

        $kurang = array_diff_key(self::KOLOM, $terbaik);

        throw new PerbaikanDataDitolak(
            'Judul kolom tidak lengkap: ' . implode(', ', $kurang) . '. Pakai berkas dari tombol "Unduh template Excel".'
        );
    }

    /**
     * Isi sel apa adanya: teks tetap teks, angka tetap angka.
     *
     * Rumus dibaca dari hasil terakhir yang disimpan Excel, tidak dihitung ulang.
     */
    private function isiSel(Cell $sel): string|int|float|null
    {
        $isi = $sel->getDataType() === DataType::TYPE_FORMULA ? $sel->getOldCalculatedValue() : $sel->getValue();

        if ($isi instanceof RichText) {
            $isi = $isi->getPlainText();
        }

        if (is_bool($isi)) {
            $isi = $isi ? '1' : '0';
        }

        // Spasi tak-terpisah ikut terbawa kalau kodenya disalin dari halaman web.
        return is_string($isi) ? trim(str_replace("\u{00A0}", ' ', $isi)) : $isi;
    }

    // ================= Memeriksa baris =================

    /**
     * @param  array<int, array<string, mixed>>  $mentah
     * @return array<int, array<string, mixed>>
     */
    private function periksa(array $mentah): array
    {
        $katalog = [];

        foreach ($this->kolomPerJenis() as $jenis => $kolom) {
            $katalog[$this->samakan($jenis)] = ['jenis' => $jenis, 'kolom' => $kolom];
        }

        $hasil = [];
        $perModul = [];

        foreach ($mentah as $i => $isi) {
            try {
                [$jenis, $kolom] = $this->pilihKolom($isi, $katalog);
                $hasil[$i] = ['jenis' => $jenis, 'kolom' => $kolom];

                foreach (array_unique(array_column($kolom, 'modul')) as $modul) {
                    $perModul[$modul][(string) $isi['kode']][] = $i;
                }
            } catch (PerbaikanDataDitolak $e) {
                $hasil[$i] = ['pesan' => $e->getMessage()];
            }
        }

        // Yang disimpan hanya record yang benar-benar ditunjuk, bukan seluruh
        // isi transaksinya: satu produksi bisa punya seratus baris bahan.
        $temuan = [];
        $kodeAda = [];

        foreach ($perModul as $modul => $kodeKeBaris) {
            foreach (array_chunk($kodeKeBaris, self::KODE_PER_TARIKAN, true) as $potongan) {
                $menurutKode = [];

                foreach ($potongan as $kode => $nomor) {
                    $kunci = $this->samakan((string) $kode);
                    $menurutKode[$kunci] = array_merge($menurutKode[$kunci] ?? [], $nomor);
                }

                foreach ($this->layanan->recordPerKode($modul, array_keys($potongan)) as $calon) {
                    foreach ($menurutKode[$this->samakan($calon['kode'])] ?? [] as $i) {
                        $kodeAda[$i] = true;
                        $penanda = $this->samakan((string) $mentah[$i]['penanda']);

                        if ($penanda === '' || in_array($penanda, array_map([$this, 'samakan'], $calon['penanda']), true)) {
                            $temuan[$i][] = $calon + ['modul' => $modul];
                        }
                    }
                }
            }
        }

        $keluar = [];
        $dilihat = [];

        foreach ($mentah as $i => $isi) {
            $dasar = [
                'baris' => $isi['baris'],
                'status' => 'ditolak',
                'pesan' => $hasil[$i]['pesan'] ?? '',
                'jenis' => $hasil[$i]['jenis'] ?? (string) $isi['jenis'],
                'label' => trim($isi['kode'] . (filled($isi['penanda']) ? ' — ' . $this->tampil($isi['penanda']) : '')),
                'label_kolom' => (string) $isi['kolom'],
                'nilai_lama' => null,
                'nilai_baru' => $this->tampil($isi['nilai_baru']),
                'alasan' => (string) $isi['alasan'],
            ];

            if (isset($hasil[$i]['pesan'])) {
                $keluar[] = $dasar;
                continue;
            }

            try {
                $calon = $this->pilihRecord($isi, $temuan[$i] ?? [], isset($kodeAda[$i]));
                $kolom = collect($hasil[$i]['kolom'])->firstWhere('modul', $calon['modul']);
                $lama = $this->layanan->nilaiDariRecord($calon['modul'], $calon['record'], $kolom['field']);

                $dasar = array_merge($dasar, [
                    'modul' => $calon['modul'],
                    'tabel' => $this->layanan->tabelModul($calon['modul']),
                    'modul_id' => (string) $calon['record']->getKey(),
                    'field' => $kolom['field'],
                    'label' => $calon['label'],
                    'label_kolom' => $kolom['label'],
                    'nilai_lama' => $lama,
                ]);

                $baru = $this->nilaiBaru($isi['nilai_baru'], $kolom);

                if (blank($isi['alasan'])) {
                    throw new PerbaikanDataDitolak('Alasan belum diisi.');
                }

                $kunci = $dasar['tabel'] . '#' . $dasar['modul_id'] . '#' . $dasar['field'];

                if (isset($dilihat[$kunci])) {
                    throw new PerbaikanDataDitolak("Kolom yang sama sudah diisi di baris {$dilihat[$kunci]}.");
                }

                $dilihat[$kunci] = $isi['baris'];
                $dasar['nilai_baru'] = $this->untukForm($baru, $kolom);

                if ($baru === $lama) {
                    $dasar['status'] = 'dilewati';
                    $dasar['pesan'] = 'Nilai barunya sama dengan yang tersimpan.';
                } else {
                    $dasar['status'] = 'siap';
                    $dasar['_record'] = $calon['record'];
                    $dasar['_baku'] = $baru;
                }
            } catch (PerbaikanDataDitolak $e) {
                $dasar['pesan'] = $e->getMessage();
            }

            $keluar[] = $dasar;
        }

        return $this->tambahTurunan($keluar, $dilihat);
    }

    /**
     * Jenis dan calon kolom sebuah baris.
     *
     * Kode Bahan yang terisi berarti yang dikoreksi baris bahannya; kosong
     * berarti dokumennya. Label yang sama bisa ada di dua-duanya (mis. Serial
     * Number), dan inilah yang membedakannya.
     *
     * @return array{0: string, 1: array<int, array<string, mixed>>}
     */
    private function pilihKolom(array $isi, array $katalog): array
    {
        foreach (['jenis', 'kode', 'kolom'] as $wajib) {
            if (blank($isi[$wajib])) {
                throw new PerbaikanDataDitolak(self::KOLOM[$wajib] . ' belum diisi.');
            }
        }

        $this->tolakAngkaTerpotong($isi['kode'], 'Kode Transaksi');
        $this->tolakAngkaTerpotong($isi['penanda'], 'Serial Number');

        $satu = $katalog[$this->samakan((string) $isi['jenis'])] ?? null;

        if ($satu === null) {
            throw new PerbaikanDataDitolak("Jenis \"{$isi['jenis']}\" tidak dikenal. Pilih dari daftar di template.");
        }

        $label = $this->samakan((string) $isi['kolom']);
        $rinci = filled($isi['penanda']);
        $senama = array_filter($satu['kolom'], fn ($k) => $this->samakan($k['label']) === $label);
        $cocok = array_values(array_filter($senama, fn ($k) => $k['rinci'] === $rinci));

        if ($cocok !== []) {
            return [$satu['jenis'], $cocok];
        }

        if ($senama !== []) {
            throw new PerbaikanDataDitolak($rinci
                ? "\"{$isi['kolom']}\" milik dokumennya, bukan baris bahan. Kosongkan Kode Bahan / Serial Number."
                : "\"{$isi['kolom']}\" milik baris bahan. Isi Kode Bahan / Serial Number.");
        }

        $mirip = array_unique(array_column(
            array_filter($satu['kolom'], fn ($k) => str_starts_with($this->samakan($k['label']), $label . ' (')),
            'label'
        ));

        throw new PerbaikanDataDitolak($mirip !== []
            ? "Kolom \"{$isi['kolom']}\" ada beberapa. Tulis salah satu: " . implode(', ', $mirip) . '.'
            : "Kolom \"{$isi['kolom']}\" tidak ada di {$satu['jenis']}. Lihat sheet Daftar Kolom di template.");
    }

    private function pilihRecord(array $isi, array $calon, bool $kodeAda): array
    {
        if (count($calon) === 1) {
            return $calon[0];
        }

        if ($calon !== []) {
            throw new PerbaikanDataDitolak(
                count($calon) . ' baris cocok dengan kode ini, jadi tidak jelas mana yang dimaksud. '
                . 'Tambahkan lewat tombol "+ Tambah baris perubahan".'
            );
        }

        throw new PerbaikanDataDitolak($kodeAda
            ? 'Bahan atau serial number ' . $this->tampil($isi['penanda']) . " tidak ada di {$isi['kode']}. Tulis persis seperti di sistem, termasuk spasinya."
            : "Kode transaksi {$isi['kode']} tidak ditemukan pada jenis ini, atau belum punya baris bahan.");
    }

    /**
     * Nilai baru dalam bentuk baku yang sama dengan nilai lama, supaya keduanya
     * bisa dibandingkan.
     */
    private function nilaiBaru($nilai, array $kolom): string
    {
        if (blank($nilai)) {
            throw new PerbaikanDataDitolak('Nilai Baru belum diisi.');
        }

        $tipe = $kolom['definisi']['tipe'];

        if ($tipe === 'decimal') {
            // Sel angka tidak pernah ambigu, sedangkan teks "1.500" ya. Ditulis
            // dengan koma supaya angkaDariForm() tidak menolaknya.
            return (string) $this->layanan->angkaDariForm(
                is_string($nilai) ? $nilai : number_format($nilai, 4, ',', ''),
                $kolom['label']
            );
        }

        if ($tipe === 'datetime') {
            return $this->tanggal($nilai);
        }

        $this->tolakAngkaTerpotong($nilai, 'Nilai Baru');

        return trim((string) $nilai);
    }

    private function tanggal($nilai): string
    {
        if (! is_string($nilai)) {
            // Di bawah ini bukan tanggal melainkan angka biasa, mis. tahun "2026".
            if ($nilai < 20000 || $nilai > 90000) {
                throw new PerbaikanDataDitolak("Nilai Baru \"{$nilai}\" bukan tanggal. Tulis hari/bulan/tahun, mis. 12/01/2026.");
            }

            return Date::excelToDateTimeObject($nilai)->format('Y-m-d H:i:s');
        }

        // "!" mengosongkan jam yang tidak ditulis; tanpa itu jamnya terisi jam sekarang.
        foreach (['!d/m/Y', '!d/m/Y H:i', '!d/m/Y H:i:s', '!d-m-Y', '!d-m-Y H:i', '!Y-m-d', '!Y-m-d H:i', '!Y-m-d H:i:s'] as $bentuk) {
            $hasil = \DateTimeImmutable::createFromFormat($bentuk, $nilai);
            $salah = \DateTimeImmutable::getLastErrors();

            // Peringatan berarti tanggalnya digeser, mis. 31/02 jadi 3 Maret.
            if ($hasil && (! $salah || ($salah['warning_count'] === 0 && $salah['error_count'] === 0))
                && (int) $hasil->format('Y') >= 1000) {
                return Carbon::instance($hasil)->format('Y-m-d H:i:s');
            }
        }

        throw new PerbaikanDataDitolak("Nilai Baru \"{$nilai}\" bukan tanggal. Tulis hari/bulan/tahun, mis. 12/01/2026.");
    }

    /**
     * Excel hanya menyimpan 15 digit angka. Serial number 16 digit yang selnya
     * berformat angka sudah berubah digit terakhirnya sebelum sampai ke sini.
     */
    private function tolakAngkaTerpotong($nilai, string $label): void
    {
        if (! is_string($nilai) && $nilai !== null && abs($nilai) >= 1e15) {
            throw new PerbaikanDataDitolak(
                "{$label} tersimpan sebagai angka, jadi digit terakhirnya sudah dibulatkan Excel. Ubah selnya jadi Teks lalu ketik ulang."
            );
        }
    }

    /**
     * Usulkan sub total baru untuk baris yang harga atau jumlahnya berubah.
     *
     * Hanya kalau sub total yang tersimpan sekarang memang hasil kalinya. Yang
     * berbeda (mis. ada potongan) dibiarkan dan diberi catatan.
     */
    private function tambahTurunan(array $baris, array $dilihat): array
    {
        $keluar = [];
        $kelompok = [];

        foreach ($baris as $satu) {
            if ($satu['status'] === 'siap' && config("perbaikan_data.modul.{$satu['modul']}.turunan")) {
                $kelompok[$satu['modul'] . '#' . $satu['modul_id']][] = $satu;
            }
        }

        foreach ($baris as $satu) {
            $kunci = $satu['status'] === 'siap' ? $satu['modul'] . '#' . $satu['modul_id'] : null;
            $saudara = $kelompok[$kunci] ?? [];
            $usulan = [];

            // Diletakkan sesudah baris terakhir milik record yang sama.
            if ($saudara !== [] && end($saudara)['baris'] === $satu['baris']) {
                foreach (config("perbaikan_data.modul.{$satu['modul']}.turunan") as $field => $faktor) {
                    $berubah = array_filter($saudara, fn ($s) => in_array($s['field'], $faktor, true));

                    if ($berubah === [] || isset($dilihat["{$satu['tabel']}#{$satu['modul_id']}#{$field}"])) {
                        continue;
                    }

                    $hasil = $this->hitungTurunan($satu, $field, $faktor, $berubah);

                    if (is_string($hasil)) {
                        $satu['pesan'] = $hasil;
                    } elseif ($hasil !== null) {
                        $usulan[] = $hasil;
                    }
                }
            }

            foreach ([$satu, ...$usulan] as $jadi) {
                unset($jadi['_record'], $jadi['_baku']);
                $keluar[] = $jadi;
            }
        }

        return $keluar;
    }

    private function hitungTurunan(array $contoh, string $field, array $faktor, array $berubah): array|string|null
    {
        /** @var Model $record */
        $record = $contoh['_record'];
        $definisi = $this->layanan->definisiField($contoh['modul'], $field);
        $lama = $this->layanan->nilaiDariRecord($contoh['modul'], $record, $field);
        $nilai = array_column($berubah, '_baku', 'field');
        $kaliLama = $kaliBaru = 1.0;

        foreach ($faktor as $nama) {
            $sekarang = $this->layanan->nilaiDariRecord($contoh['modul'], $record, $nama);
            $kaliLama *= (float) $sekarang;
            $kaliBaru *= (float) ($nilai[$nama] ?? $sekarang);
        }

        if (abs($kaliLama - (float) $lama) > 1) {
            return $definisi['label'] . ' tidak dihitung otomatis: yang tersimpan sekarang bukan harga × jumlah. Tambahkan barisnya sendiri kalau perlu.';
        }

        $kolom = ['label' => $definisi['label'], 'definisi' => $definisi];
        $baru = $this->nilaiBaru(round($kaliBaru, 2), $kolom);

        if ($baru === $lama) {
            return null;
        }

        return array_merge($contoh, [
            'pesan' => 'Dihitung otomatis dari harga × jumlah.',
            'field' => $field,
            'label_kolom' => $definisi['label'],
            'nilai_lama' => $lama,
            'nilai_baru' => $this->untukForm($baru, $kolom),
            'alasan' => end($berubah)['alasan'],
        ]);
    }

    /** Bentuk yang ditaruh di kotak "Nilai baru". */
    private function untukForm(string $baku, array $kolom): string
    {
        return $kolom['definisi']['tipe'] === 'decimal' ? (string) $this->layanan->angkaUntukForm($baku) : $baku;
    }

    private function tampil($nilai): string
    {
        return is_float($nilai) ? rtrim(rtrim(number_format($nilai, 4, ',', ''), '0'), ',') : (string) $nilai;
    }

    /**
     * Beda huruf besar dan spasi ganda diabaikan. Ada-tidaknya spasi TIDAK:
     * "GA - 0001" dan "GA-0001" di master bahan adalah dua barang berbeda.
     */
    private function samakan(string $teks): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $teks)));
    }

    // ================= Template =================

    public function template(): Spreadsheet
    {
        $buku = new Spreadsheet();
        $isi = $buku->getActiveSheet()->setTitle(self::SHEET_ISI);
        $wajib = ['jenis', 'kode', 'kolom', 'nilai_baru', 'alasan'];
        $judul = [];

        foreach (self::KOLOM as $kunci => $label) {
            $judul[] = $label . (in_array($kunci, $wajib, true) ? ' *' : '');
        }

        $this->kepala($isi, $judul, [36, 30, 30, 32, 22, 50]);

        $daftar = $buku->createSheet()->setTitle('Daftar Kolom');
        $this->kepala($daftar, ['Jenis', self::KOLOM['kolom'], self::KOLOM['penanda']], [40, 44, 50]);
        $baris = 2;
        $jenisAda = [];

        foreach ($this->kolomPerJenis() as $jenis => $kolom) {
            $jenisAda[] = $jenis;
            $perLabel = [];

            foreach ($kolom as $satu) {
                $perLabel[$satu['label']][$satu['rinci'] ? 'baris' : 'dokumen'] = true;
            }

            foreach ($perLabel as $label => $tingkat) {
                $daftar->fromArray([$jenis, $label, match (true) {
                    count($tingkat) === 2 => 'Isi untuk baris bahan, kosongkan untuk dokumennya',
                    isset($tingkat['baris']) => 'Wajib diisi',
                    default => 'Kosongkan',
                }], null, 'A' . $baris++);
            }
        }

        $akhir = $baris - 1;
        $daftar->getStyle("A2:C{$akhir}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('BFBFBF');
        $daftar->setAutoFilter("A1:C{$akhir}");
        $daftar->setCellValue('E1', 'Pilihan Jenis')->getColumnDimension('E')->setWidth(40);
        $daftar->getStyle('E1')->getFont()->setBold(true);
        $daftar->fromArray(array_map(fn ($j) => [$j], $jenisAda), null, 'E2');

        $batas = self::BATAS_BARIS + 1;
        // Teks, bukan Umum: serial number 16 digit dibulatkan kalau selnya angka.
        $isi->getStyle("A2:F{$batas}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $isi->getStyle("A2:F{$batas}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('BFBFBF');
        $isi->getStyle("F2:F{$batas}")->getAlignment()->setWrapText(true);

        $this->pilihan($isi, "A2:A{$batas}", "'Daftar Kolom'!\$E\$2:\$E\$" . (count($jenisAda) + 1), 'Pilih jenis dari daftar.');
        $this->pilihan(
            $isi,
            "D2:D{$batas}",
            "OFFSET('Daftar Kolom'!\$B\$1,MATCH(\$A2,'Daftar Kolom'!\$A\$1:\$A\${$akhir},0)-1,0,COUNTIF('Daftar Kolom'!\$A\$1:\$A\${$akhir},\$A2),1)",
            'Pilih Jenis dulu, lalu pilih kolom dari daftar.'
        );

        $this->petunjuk($buku->createSheet()->setTitle('Petunjuk'));
        $buku->setActiveSheetIndex(0);
        $isi->setSelectedCell('A2');

        return $buku;
    }

    private function petunjuk(Worksheet $lembar): void
    {
        $this->kepala($lembar, ['Bagian', 'Cara mengisi'], [30, 100]);
        $teks = [
            ['Satu baris', 'Satu baris untuk satu kolom yang dikoreksi. Harga dan jumlah pada bahan yang sama berarti dua baris. Paling banyak ' . self::BATAS_BARIS . ' baris.'],
            ['Jenis', 'Pilih dari daftar. Wajib, karena kode yang sama bisa muncul di beberapa jenis.'],
            ['Kode Transaksi', 'Salin lengkap dari sistem, misalnya KBK - 01581 Prod.'],
            ['Kode Bahan / Serial Number', 'Isi kalau yang dikoreksi baris bahan: kode bahan, nama bahan, atau serial number unitnya. Untuk biaya tambahan, isi nama biayanya. Kosongkan kalau yang dikoreksi data dokumennya, misalnya Tanggal Masuk.'],
            ['Kolom yang Dikoreksi', 'Pilih dari daftar. Isinya mengikuti Jenis yang dipilih.'],
            ['Nilai Baru', 'Angka ditulis tanpa titik ribuan, koma untuk desimal: 417261,26. Tanggal ditulis hari/bulan/tahun: 12/01/2026.'],
            ['Alasan', 'Wajib di setiap baris.'],
            ['Nilai lama', 'Tidak perlu diisi. Sistem membacanya dari database dan menampilkannya di pratinjau.'],
            ['Sub total Bahan Masuk', 'Dihitung otomatis kalau harga atau jumlahnya diubah. Hasilnya tampil di pratinjau.'],
            ['Tambah Bahan', 'Tidak bisa lewat Excel. Tambahkan langsung di form.'],
        ];
        $lembar->fromArray($teks, null, 'A2');
        $akhir = count($teks) + 1;
        $lembar->getStyle("A2:B{$akhir}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        $lembar->getStyle("A2:A{$akhir}")->getFont()->setBold(true);

        $mulai = $akhir + 2;
        $lembar->setCellValue("A{$mulai}", 'Contoh isian')->getStyle("A{$mulai}")->getFont()->setBold(true);
        $contoh = [
            ['Transaksi - Bahan Masuk', 'KBM-6964B3CF7DD61 | RND - 279 | Harga per Unit | 417261,26 | Harga disesuaikan dengan invoice'],
            ['Transaksi - Bahan Masuk', 'KBM-6964B3CF7DD61 | (kosong) | Tanggal Masuk | 12/01/2026 | Tanggal salah input'],
            ['Proyek', 'PRJ - 00056 | 2611101002037029 | Sub Total | 2133783 | Unit produk, ditunjuk lewat serial number'],
        ];
        $lembar->fromArray($contoh, null, 'A' . ($mulai + 1));
    }

    private function kepala(Worksheet $lembar, array $judul, array $lebar): void
    {
        $lembar->fromArray($judul, null, 'A1');

        foreach ($lebar as $i => $satu) {
            $lembar->getColumnDimension(chr(65 + $i))->setWidth($satu);
        }

        $gaya = $lembar->getStyle('A1:' . chr(64 + count($judul)) . '1');
        $gaya->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $gaya->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('1F4E78');
        $gaya->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $lembar->getRowDimension(1)->setRowHeight(30);
        $lembar->freezePane('A2');
    }

    private function pilihan(Worksheet $lembar, string $rentang, string $rumus, string $pesan): void
    {
        $aturan = new DataValidation();
        $aturan->setType(DataValidation::TYPE_LIST)
            ->setAllowBlank(true)
            ->setShowDropDown(true)
            ->setShowErrorMessage(true)
            ->setErrorTitle('Tidak ada di daftar')
            ->setError($pesan)
            ->setFormula1($rumus)
            ->setSqref($rentang);
        $lembar->setDataValidation($rentang, $aturan);
    }
}
