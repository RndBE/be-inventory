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
