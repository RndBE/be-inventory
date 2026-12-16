<?php

namespace App\Exports;

use Carbon\Carbon;
use App\Models\BahanKeluar;
use App\Services\AsalBahanMasukService;
use App\Services\ProductFlowService;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\Border;
use Maatwebsite\Excel\Concerns\WithHeadings;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class BahanKeluarExport implements FromArray, WithHeadings, WithStyles
{
    protected $startDate;
    protected $endDate;
    protected ProductFlowService $flowService;
    protected AsalBahanMasukService $asalService;

    /**
     * Nomor baris sheet (mulai 1) per jenis baris ringkasan, diisi oleh array().
     * styles() memakainya langsung, jadi tidak perlu membaca ulang setiap sel
     * kolom G untuk menebak baris mana yang harus diwarnai.
     */
    protected array $barisGrup = [];
    protected array $barisTotalItem = [];
    protected array $barisSubtotal = [];

    public function __construct($startDate, $endDate)
    {
        $this->startDate = $startDate;
        $this->endDate   = $endDate;
        $this->flowService = new ProductFlowService();
        $this->asalService = new AsalBahanMasukService();
    }

    public function array(): array
    {
        $data = [];

        // ── Header laporan ──────────────────────────────────────────
        $startFmt = Carbon::parse($this->startDate)->translatedFormat('d F Y');
        $endFmt   = Carbon::parse($this->endDate)->translatedFormat('d F Y');

        $data[] = ['Rekap Bahan Keluar (Disetujui)'];
        $data[] = ["Periode: {$startFmt} s/d {$endFmt}"];

        // ── Kolom header tabel (22 kolom: A–V) ──────────────────────
        //  A    B                C               D              E           F                G            H            I              J
        $data[] = [
            'No',
            'Tanggal Pengajuan',
            'Jam Pengajuan',
            'Tanggal Keluar',
            'Jam Keluar',
            'Kode Transaksi',
            'Nama Bahan',
            'Kuantitas',
            'Jumlah Harga',
            'Project / Tujuan',
            'Jenis Item',
            'Kode Sumber',
            'Asal Flow',
            'Serial Number Flow',
            'Tujuan Flow',
            'Kode Tujuan',
            'Status Flow',
            ...$this->asalService->headings(),
        ];

        // ── Query data ───────────────────────────────────────────────
        $transactions = BahanKeluar::with([
                'bahanKeluarDetails.dataBahan',
                'bahanKeluarDetails.dataProduk.bahanSetengahjadi',
                'bahanKeluarDetails.dataProdukJadi.ProdukJadis',
                'dataUser',
            ])
            ->where('status', 'Disetujui')
            ->whereBetween('tgl_pengajuan', [$this->startDate, $this->endDate])
            ->orderBy('tgl_pengajuan', 'desc')
            ->get();

        $counter = 1;

        foreach ($transactions as $transaction) {

            // ── Parse tanggal & jam ───────────────────────────────────
            $tglPengajuan = $transaction->tgl_pengajuan
                ? Carbon::parse($transaction->tgl_pengajuan)->format('d/m/Y')
                : '-';
            $jamPengajuan = $transaction->tgl_pengajuan
                ? Carbon::parse($transaction->tgl_pengajuan)->format('H:i:s')
                : '-';

            $tglKeluar = $transaction->tgl_keluar
                ? Carbon::parse($transaction->tgl_keluar)->format('d/m/Y')
                : '-';
            $jamKeluar = $transaction->tgl_keluar
                ? Carbon::parse($transaction->tgl_keluar)->format('H:i:s')
                : '-';

            // ── Baris group header per transaksi ─────────────────────
            // Baris sheet = indeks array + 1, karena headings() kosong.
            $this->barisGrup[] = count($data) + 1;
            $data[] = [
                '',
                $tglPengajuan,
                $jamPengajuan,
                $tglKeluar,
                $jamKeluar,
                $transaction->kode_transaksi,
                '— ' . ($transaction->keterangan ?? '-') . ' —',
                '', '', '',
                '', '', '', '', '', '', '',
                '', '', '', '', '',
            ];

            $transactionTotal = 0;
            $transactionQty   = 0;

            foreach ($transaction->bahanKeluarDetails as $detail) {
                $detail->setRelation('bahanKeluar', $transaction);

                // Ambil nama bahan dari relasi yang tersedia
                if ($detail->bahan_id && $detail->dataBahan) {
                    $namaBahan = $detail->dataBahan->nama_bahan ?? '-';
                } elseif ($detail->produk_id && $detail->dataProduk) {
                    $namaBahan = $detail->dataProduk->nama_bahan ?? '-';
                } elseif ($detail->produk_jadis_id && $detail->dataProdukJadi) {
                    $namaBahan = $detail->dataProdukJadi->nama_produk ?? '-';
                } else {
                    $namaBahan = '-';
                }

                $subTotal          = $detail->sub_total ?? 0;
                $transactionTotal += $subTotal;
                $transactionQty   += $detail->qty ?? 0;

                $flowValues = $this->flowService->values($this->flowService->forBahanKeluarDetail($detail));

                // ── Baris detail item, satu baris per lot bahan masuk ─
                // Satu pengeluaran bisa memakan beberapa lot pembelian. Kuantitas
                // dan Jumlah Harga hanya ditulis di baris lot pertama; kalau
                // diulang di baris lanjutannya, angka detailnya akan terhitung
                // berkali-kali begitu kolomnya dijumlahkan atau di-pivot.
                $asalRows = $this->asalService->untukDetailBahanKeluar($detail);
                $nomor    = $counter++;

                foreach ($asalRows as $index => $asal) {
                    $barisPertama = $index === 0;

                    $data[] = [
                        $barisPertama ? $nomor : '',
                        $tglPengajuan,
                        $jamPengajuan,
                        $tglKeluar,
                        $jamKeluar,
                        $transaction->kode_transaksi,
                        $namaBahan,
                        $barisPertama ? ($detail->qty ?? 0) : '',   // H: Kuantitas
                        $barisPertama ? $subTotal : '',              // I: Jumlah Harga
                        $transaction->keterangan ?? '-',
                        ...$flowValues,
                        ...$this->asalService->values($asal),
                    ];
                }
            }

            // ── Baris "Total Item" (di bawah kolom Kuantitas / H) ────
            $this->barisTotalItem[] = count($data) + 1;
            $data[] = ['', '', '', '', '', '', 'Total Item', $transactionQty, '', '', '', '', '', '', '', '', '', '', '', '', '', ''];

            // ── Baris "Subtotal" (di bawah kolom Jumlah Harga / I) ───
            $this->barisSubtotal[] = count($data) + 1;
            $data[] = ['', '', '', '', '', '', 'Subtotal', '', $transactionTotal, '', '', '', '', '', '', '', '', '', '', '', '', ''];
        }

        return $data;
    }

    public function headings(): array
    {
        return [];
    }

    public function styles(Worksheet $sheet)
    {
        $lastCol = 'V'; // 22 kolom A-V

        // ── Judul & Periode ──────────────────────────────────────────
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->mergeCells("A2:{$lastCol}2");

        $sheet->getStyle('A1:A2')->getFont()->setBold(true)->setSize(12);
        $sheet->getStyle('A1:A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->getStyle("A1:{$lastCol}2")->applyFromArray([
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['argb' => '89D8FC'],
            ],
        ]);

        // ── Header kolom (baris 3) ───────────────────────────────────
        foreach (range('A', $lastCol) as $col) {
            $sheet->getStyle("{$col}3")->getFont()->setBold(true);
            $sheet->getStyle("{$col}3")->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                ->setVertical(Alignment::VERTICAL_CENTER);
            $sheet->getStyle("{$col}3")->getFill()
                ->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setARGB('d2d2db');
        }

        // ── Border semua sel data ────────────────────────────────────
        $highestRow    = $sheet->getHighestRow();
        $highestColumn = $sheet->getHighestColumn();

        $sheet->getStyle("A3:{$highestColumn}{$highestRow}")->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color'       => ['argb' => '000000'],
                ],
            ],
        ]);

        // ── Format kolom Tanggal, Jam, kode & invoice sebagai teks ──
        // Tanpa ini Excel membaca "12/03/2025" sebagai tanggal lokalnya sendiri
        // dan nomor invoice yang kebetulan semua angka kehilangan nol depannya.
        foreach (['B', 'C', 'D', 'E', 'R', 'S', 'T'] as $col) {
            $sheet->getStyle("{$col}4:{$col}{$highestRow}")
                ->getNumberFormat()->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);
        }

        // ── Format angka ─────────────────────────────────────────────
        // H: Kuantitas → right-align
        $sheet->getStyle("H4:H{$highestRow}")
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        // U: Qty dari Lot → right-align
        $sheet->getStyle("U4:U{$highestRow}")
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        // I: Jumlah Harga → format Rupiah 2 desimal + right-align
        $sheet->getStyle("I4:I{$highestRow}")
            ->getNumberFormat()->setFormatCode('"Rp "#,##0.00');
        $sheet->getStyle("I4:I{$highestRow}")
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        // ── Highlight baris ringkasan ────────────────────────────────
        // Group header transaksi — biru muda, tebal miring
        $this->warnaiBaris($sheet, $this->barisGrup, 'E8F4FD', true);
        // Baris "Total Item" — kuning muda
        $this->warnaiBaris($sheet, $this->barisTotalItem, 'FFF9C4', false);
        // Baris "Subtotal" — kuning
        $this->warnaiBaris($sheet, $this->barisSubtotal, 'FFFACD', false);

        // ── Lebar kolom tetap ────────────────────────────────────────
        // setAutoSize() memaksa PhpSpreadsheet mengukur teks di setiap sel
        // saat file ditulis, dan itu lambat sekali untuk ribuan baris x 22 kolom.
        $lebar = [
            'A' => 6,  'B' => 12, 'C' => 10, 'D' => 12, 'E' => 10, 'F' => 14,
            'G' => 45, 'H' => 10, 'I' => 18, 'J' => 40, 'K' => 20, 'L' => 22,
            'M' => 24, 'N' => 22, 'O' => 20, 'P' => 14, 'Q' => 12, 'R' => 24,
            'S' => 14, 'T' => 22, 'U' => 10, 'V' => 24,
        ];
        foreach ($lebar as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }
    }

    /**
     * Tulis laporan langsung ke file .xlsx di $path, tanpa PhpSpreadsheet.
     *
     * PhpSpreadsheet membuat satu objek per sel lalu memberi gaya dan menulis
     * tiap objek itu; untuk setahun (~20 ribu baris x 22 kolom) itu makan
     * ~23 dari ~26 detik. Di sini isi array() ditulis langsung sebagai XML
     * lembar kerja, dengan gaya yang sama persis dengan styles() di atas
     * (daftar xf di GAYA_XLSX disalin dari file buatan PhpSpreadsheet).
     *
     * Aturan isi sel mengikuti jalur lama: nilai yang `== null` (null, '', 0)
     * dibiarkan kosong seperti fromArray(), dan jenis datanya ditentukan
     * DefaultValueBinder yang sama.
     */
    public function simpanXlsx(string $path): void
    {
        $data  = $this->array();
        $jumlahBaris = count($data);
        $kolom = range('A', 'V');

        // Indeks xf (lihat GAYA_XLSX) per jenis baris: [biasa, teks, kanan, rupiah].
        $xfPerJenis = [
            'data'     => [4, 5, 6, 7],
            'grup'     => [8, 9, 10, 11],
            'total'    => [12, 13, 14, 15],
            'subtotal' => [16, 17, 18, 19],
        ];
        // 0 = biasa, 1 = teks (tanggal/jam/kode/invoice), 2 = rata kanan, 3 = rupiah.
        $kelasKolom = array_fill_keys($kolom, 0);
        foreach (['B', 'C', 'D', 'E', 'R', 'S', 'T'] as $c) {
            $kelasKolom[$c] = 1;
        }
        $kelasKolom['H'] = 2;
        $kelasKolom['U'] = 2;
        $kelasKolom['I'] = 3;

        $jenisBaris = [];
        foreach ($this->barisGrup as $r) {
            $jenisBaris[$r] = 'grup';
        }
        foreach ($this->barisTotalItem as $r) {
            $jenisBaris[$r] = 'total';
        }
        foreach ($this->barisSubtotal as $r) {
            $jenisBaris[$r] = 'subtotal';
        }

        $teks = [];        // string => indeks di sharedStrings
        $flags = \PhpOffice\PhpSpreadsheet\Settings::htmlEntityFlags();

        $sheetPath = $path . '.sheet';
        $fh = fopen($sheetPath, 'wb');
        fwrite($fh, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<dimension ref="A1:V' . max($jumlahBaris, 1) . '"/>'
            . '<sheetViews><sheetView tabSelected="1" workbookViewId="0"><selection activeCell="A1" sqref="A1"/></sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="14.4"/><cols>');
        foreach (array_values(self::LEBAR_KOLOM) as $i => $lebar) {
            $n = $i + 1;
            fwrite($fh, '<col min="' . $n . '" max="' . $n . '" width="' . $lebar . '" customWidth="1"/>');
        }
        fwrite($fh, '</cols><sheetData>');

        foreach ($data as $i => $baris) {
            $r = $i + 1;
            $xml = '<row r="' . $r . '">';
            $baris = array_values($baris);

            foreach ($kolom as $k => $c) {
                if ($r <= 2) {
                    $xf = $c === 'A' ? 1 : 2;
                } elseif ($r === 3) {
                    $xf = 3;
                } else {
                    $xf = $xfPerJenis[$jenisBaris[$r] ?? 'data'][$kelasKolom[$c]];
                }

                $nilai = $baris[$k] ?? null;
                $xml .= '<c r="' . $c . $r . '" s="' . $xf . '"';

                if ($nilai == null) {
                    $xml .= '/>';
                    continue;
                }

                if (is_array($nilai)) {
                    $nilai = json_encode($nilai);
                }
                if (is_string($nilai)) {
                    $nilai = \PhpOffice\PhpSpreadsheet\Shared\StringHelper::sanitizeUTF8($nilai);
                }

                switch (\PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder::dataTypeForValue($nilai)) {
                    case \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NULL:
                        $xml .= '/>';
                        break;
                    case \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC:
                        $angka = 0 + $nilai;
                        if (is_float($angka)) {
                            $angka = str_replace(',', '.', (string) $angka);
                            if (strpos($angka, '.') === false) {
                                $angka .= '.0';
                            }
                        }
                        $xml .= '><v>' . $angka . '</v></c>';
                        break;
                    case \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_BOOL:
                        $xml .= ' t="b"><v>' . ($nilai ? '1' : '0') . '</v></c>';
                        break;
                    case \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_FORMULA:
                        $xml .= '><f>' . htmlspecialchars(substr((string) $nilai, 1), $flags) . '</f></c>';
                        break;
                    case \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_ERROR:
                        $xml .= ' t="e"><v>' . htmlspecialchars((string) $nilai, $flags) . '</v></c>';
                        break;
                    default:
                        $nilai = \PhpOffice\PhpSpreadsheet\Cell\DataType::checkString((string) $nilai);
                        if (!isset($teks[$nilai])) {
                            $teks[$nilai] = count($teks);
                        }
                        $xml .= ' t="s"><v>' . $teks[$nilai] . '</v></c>';
                }
            }

            fwrite($fh, $xml . '</row>');
        }

        fwrite($fh, '</sheetData><mergeCells count="2"><mergeCell ref="A1:V1"/><mergeCell ref="A2:V2"/></mergeCells>'
            . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
            . '<pageSetup paperSize="1" orientation="default"/></worksheet>');
        fclose($fh);

        $sst = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" uniqueCount="' . count($teks) . '">';
        foreach (array_keys($teks) as $t) {
            $t = (string) $t;
            $isi = \PhpOffice\PhpSpreadsheet\Shared\StringHelper::controlCharacterPHP2OOXML(
                htmlspecialchars($t, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE)
            );
            $sst .= '<si><t' . ($t !== trim($t) ? ' xml:space="preserve"' : '') . '>' . $isi . '</t></si>';
        }
        $sst .= '</sst>';
        unset($teks);

        $sekarang = gmdate('Y-m-d\TH:i:s\Z');
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($sheetPath);
            throw new \RuntimeException('Tidak bisa membuat file Excel: ' . $path);
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>');
        $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $sekarang . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $sekarang . '</dcterms:modified>'
            . '</cp:coreProperties>');
        $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>Microsoft Excel</Application></Properties>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<bookViews><workbookView activeTab="0"/></bookViews>'
            . '<sheets><sheet name="Worksheet" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/styles.xml', self::GAYA_XLSX);
        $zip->addFromString('xl/sharedStrings.xml', $sst);
        $zip->addFile($sheetPath, 'xl/worksheets/sheet1.xml');
        // Bawaan libzip di server memakai tingkat 9: lembar setahun (15 MB XML)
        // butuh ~3,7 detik. Tingkat 6 selesai ~0,5 detik dengan ukuran file
        // hampir sama (1,59 MB vs 1,54 MB; file versi PhpSpreadsheet 1,65 MB).
        $zip->setCompressionName('xl/worksheets/sheet1.xml', \ZipArchive::CM_DEFLATE, 6);
        $berhasil = $zip->close();
        @unlink($sheetPath);

        if (!$berhasil) {
            throw new \RuntimeException('Gagal menulis file Excel: ' . $path);
        }
    }

    /** Lebar kolom A-V, sama dengan yang dipasang styles(). */
    private const LEBAR_KOLOM = [
        'A' => 6,  'B' => 12, 'C' => 10, 'D' => 12, 'E' => 10, 'F' => 14,
        'G' => 45, 'H' => 10, 'I' => 18, 'J' => 40, 'K' => 20, 'L' => 22,
        'M' => 24, 'N' => 22, 'O' => 20, 'P' => 14, 'Q' => 12, 'R' => 24,
        'S' => 14, 'T' => 22, 'U' => 10, 'V' => 24,
    ];

    /**
     * styles.xml hasil styles() di atas, disalin dari file buatan
     * PhpSpreadsheet. Urutan xf:
     *  0 bawaan, 1 judul (A1/A2), 2 latar judul, 3 header kolom,
     *  4-7   baris data   [biasa, teks, kanan, rupiah],
     *  8-11  baris grup transaksi (biru muda, tebal miring),
     *  12-15 baris "Total Item" (kuning muda, tebal),
     *  16-19 baris "Subtotal" (kuning, tebal).
     */
    private const GAYA_XLSX = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xml:space="preserve" xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="&quot;Rp &quot;#,##0.00"/></numFmts><fonts count="4"><font><b val="0"/><i val="0"/><strike val="0"/><u val="none"/><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/></font><font><b val="1"/><i val="0"/><strike val="0"/><u val="none"/><sz val="12"/><color rgb="FF000000"/><name val="Calibri"/></font><font><b val="1"/><i val="0"/><strike val="0"/><u val="none"/><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/></font><font><b val="1"/><i val="1"/><strike val="0"/><u val="none"/><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/></font></fonts><fills count="7"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF89D8FC"/><bgColor rgb="FF000000"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFd2d2db"/><bgColor rgb="FF000000"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE8F4FD"/><bgColor rgb="FF000000"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFFFF9C4"/><bgColor rgb="FF000000"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFFFFACD"/><bgColor rgb="FF000000"/></patternFill></fill></fills><borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color rgb="FF000000"/></left><right style="thin"><color rgb="FF000000"/></right><top style="thin"><color rgb="FF000000"/></top><bottom style="thin"><color rgb="FF000000"/></bottom><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="20"><xf xfId="0" fontId="0" numFmtId="0" fillId="0" borderId="0" applyFont="0" applyNumberFormat="0" applyFill="0" applyBorder="0" applyAlignment="0"/><xf xfId="0" fontId="1" numFmtId="0" fillId="2" borderId="0" applyFont="1" applyNumberFormat="0" applyFill="1" applyBorder="0" applyAlignment="1"><alignment horizontal="center" vertical="bottom" textRotation="0" wrapText="false" shrinkToFit="false"/></xf><xf xfId="0" fontId="0" numFmtId="0" fillId="2" borderId="0" applyFont="0" applyNumberFormat="0" applyFill="1" applyBorder="0" applyAlignment="0"/><xf xfId="0" fontId="2" numFmtId="0" fillId="3" borderId="1" applyFont="1" applyNumberFormat="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" textRotation="0" wrapText="false" shrinkToFit="false"/></xf><xf xfId="0" fontId="0" numFmtId="0" fillId="0" borderId="1" applyFont="0" applyNumberFormat="0" applyFill="0" applyBorder="1" applyAlignment="0"/><xf xfId="0" fontId="0" numFmtId="49" fillId="0" borderId="1" applyFont="0" applyNumberFormat="1" applyFill="0" applyBorder="1" applyAlignment="0"/><xf xfId="0" fontId="0" numFmtId="0" fillId="0" borderId="1" applyFont="0" applyNumberFormat="0" applyFill="0" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="bottom" textRotation="0" wrapText="false" shrinkToFit="false"/></xf><xf xfId="0" fontId="0" numFmtId="164" fillId="0" borderId="1" applyFont="0" applyNumberFormat="1" applyFill="0" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="bottom" textRotation="0" wrapText="false" shrinkToFit="false"/></xf><xf xfId="0" fontId="3" numFmtId="0" fillId="4" borderId="1" applyFont="1" applyNumberFormat="0" applyFill="1" applyBorder="1" applyAlignment="0"/><xf xfId="0" fontId="3" numFmtId="49" fillId="4" borderId="1" applyFont="1" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="0"/><xf xfId="0" fontId="3" numFmtId="0" fillId="4" borderId="1" applyFont="1" applyNumberFormat="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="bottom" textRotation="0" wrapText="false" shrinkToFit="false"/></xf><xf xfId="0" fontId="3" numFmtId="164" fillId="4" borderId="1" applyFont="1" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="bottom" textRotation="0" wrapText="false" shrinkToFit="false"/></xf><xf xfId="0" fontId="2" numFmtId="0" fillId="5" borderId="1" applyFont="1" applyNumberFormat="0" applyFill="1" applyBorder="1" applyAlignment="0"/><xf xfId="0" fontId="2" numFmtId="49" fillId="5" borderId="1" applyFont="1" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="0"/><xf xfId="0" fontId="2" numFmtId="0" fillId="5" borderId="1" applyFont="1" applyNumberFormat="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="bottom" textRotation="0" wrapText="false" shrinkToFit="false"/></xf><xf xfId="0" fontId="2" numFmtId="164" fillId="5" borderId="1" applyFont="1" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="bottom" textRotation="0" wrapText="false" shrinkToFit="false"/></xf><xf xfId="0" fontId="2" numFmtId="0" fillId="6" borderId="1" applyFont="1" applyNumberFormat="0" applyFill="1" applyBorder="1" applyAlignment="0"/><xf xfId="0" fontId="2" numFmtId="49" fillId="6" borderId="1" applyFont="1" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="0"/><xf xfId="0" fontId="2" numFmtId="0" fillId="6" borderId="1" applyFont="1" applyNumberFormat="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="bottom" textRotation="0" wrapText="false" shrinkToFit="false"/></xf><xf xfId="0" fontId="2" numFmtId="164" fillId="6" borderId="1" applyFont="1" applyNumberFormat="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="bottom" textRotation="0" wrapText="false" shrinkToFit="false"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles><dxfs count="0"/><tableStyles defaultTableStyle="TableStyleMedium9" defaultPivotStyle="PivotTableStyle1"/></styleSheet>';

    /**
     * Beri warna latar dan huruf tebal pada baris-baris ringkasan.
     *
     * Memanggil getStyle()->...->set*() untuk tiap baris itu lambat: setiap
     * pemanggilan memeriksa 22 sel, menggandakan gayanya, lalu mencari gaya
     * kembar di workbook, dan baris ringkasan bisa ribuan. Karena semua baris
     * data memiliki gaya per kolom yang sama (border + format kolom), cukup
     * baris pertama yang diberi gaya dengan cara biasa; baris berikutnya
     * tinggal memakai indeks gaya (xf) yang sama per kolom.
     */
    private function warnaiBaris(Worksheet $sheet, array $baris, string $warna, bool $miring): void
    {
        if (!$baris) {
            return;
        }

        $kolom  = range('A', 'V');
        $contoh = array_shift($baris);

        $sheet->getStyle("A{$contoh}:V{$contoh}")->applyFromArray([
            'font' => ['bold' => true, 'italic' => $miring],
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['argb' => $warna],
            ],
        ]);

        $xf = [];
        foreach ($kolom as $col) {
            $xf[$col] = $sheet->getCell("{$col}{$contoh}")->getXfIndex();
        }

        foreach ($baris as $row) {
            foreach ($xf as $col => $index) {
                $sheet->getCell("{$col}{$row}")->setXfIndex($index);
            }
        }
    }
}
