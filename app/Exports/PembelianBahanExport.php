<?php

namespace App\Exports;

use Carbon\Carbon;
use App\Models\Bahan;
use App\Models\Purchase;
use App\Models\PembelianBahan;
use App\Models\PurchaseDetail;
use App\Models\BahanKeluarDetails;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\Border;
use Maatwebsite\Excel\Concerns\WithHeadings;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class PembelianBahanExport implements FromArray, WithHeadings, WithStyles
{
    protected $startDate;
    protected $endDate;
    protected $companyName;
    protected $divisi;
    protected $statusFilter;

    protected $startDay;
    protected $endDay;
    protected $startMonth;
    protected $endMonth;
    protected $monthYear;

    /** Nomor baris sheet (mulai 1) untuk baris "Total", diisi oleh array(). */
    protected array $barisTotal = [];

    public function __construct($startDate, $endDate, $companyName, $divisi = null, $statusFilter = 'Disetujui')
    {
        $this->startDate = $startDate;
        $this->endDate = $endDate;
        $this->companyName = $companyName;
        $this->divisi = $divisi;
        $this->statusFilter = $statusFilter;
    }

    public function array(): array
    {
        $data = [];

        $this->startDay = Carbon::parse($this->startDate)->format('j');
        $this->endDay = Carbon::parse($this->endDate)->format('j');
        $this->startMonth = Carbon::parse($this->startDate)->format('n');
        $this->endMonth = Carbon::parse($this->startDate)->format('n');
        $this->monthYear = Carbon::parse($this->endDate)->translatedFormat('F Y');

        $formattedPeriod = "Periode $this->startDay-$this->endDay $this->monthYear";

        $divisiLabel = $this->divisi ? " - Divisi {$this->divisi}" : '';
        $data[] = ["Rekap Pengajuan Pembelian " . $this->companyName . $divisiLabel];
        $data[] = ["Periode: " . $formattedPeriod];

        $headers = [
            'No', 'Tgl Pengajuan', 'Divisi', 'Pengaju', 'Jenis/Project', 'Keterangan',
            'Rincian Pengajuan', 'Qty', 'Harga Satuan', 'Total Pengajuan', 'Tgl ACC', 'Harga Satuan', 'Nominal yang dibayar',
        ];

        $data[] = $headers;

        $transactions = PembelianBahan::with(['pembelianBahanDetails.dataBahan', 'dataUser'])
            ->when($this->statusFilter === 'Disetujui', function ($query) {
                $query->where('status', 'Disetujui');
            })
            ->when($this->statusFilter === 'Belum Finance', function ($query) {
                $query->where('status_finance', 'Belum disetujui');
            })
            ->whereBetween('tgl_pengajuan', [$this->startDate, $this->endDate])
            ->when($this->divisi, function ($query) {
                $query->where('divisi', $this->divisi);
            })
            ->orderBy('tgl_pengajuan')
            ->get();

        // Isi data transaksi
        $counter = 1;
        $totalSemua = 0;

        foreach ($transactions as $transaction) {
            $transactionRow = [
                $counter++,
                $transaction->tgl_pengajuan,
                $transaction->divisi,
                $transaction->dataUser->name ?? '-',
                '(' . $transaction->kode_transaksi . ') ' . $transaction->tujuan,
                $transaction->keterangan,
                '-',
                '-',
                '-',
                '-',
                $transaction->tgl_keluar,
                '-',
                '-',
            ];

            $data[] = $transactionRow;

            $totalNominal = 0; // Untuk menghitung total nominal per transaksi

            foreach ($transaction->pembelianBahanDetails as $detail) {
                $details = json_decode($detail->details, true);
                $newdetails = json_decode($detail->new_details, true);
                $unitPrice = $details['unit_price'] ?? '-';
                $newUnitPrice = $newdetails['new_unit_price'] ?? '-';

                $nominalDibayarkan = $detail->new_sub_total && $detail->new_sub_total > 0
                    ? $detail->new_sub_total
                    : ($detail->sub_total ?? 0);

                // Tambahkan nominal dibayarkan ke total nominal
                $totalNominal += $nominalDibayarkan;

                $data[] = [
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    $detail->dataBahan->nama_bahan ?? $detail->nama_bahan ?? '-',
                    $detail->jml_bahan ?? '-',
                    $unitPrice,
                    $detail->sub_total ?? 0,
                    '',
                    $newUnitPrice,
                    $nominalDibayarkan,
                ];
            }

            // Hitung biaya tambahan sesuai jenis pengajuan
            if ($transaction->base_jenis_pengajuan === 'Pembelian Bahan/Barang/Alat Impor') {
                $shippingCostDibayarkan = $transaction->new_shipping_cost && $transaction->new_shipping_cost > 0
                    ? $transaction->new_shipping_cost
                    : ($transaction->shipping_cost ?? 0);
                $fullAmountDibayarkan = $transaction->new_full_amount_fee && $transaction->new_full_amount_fee > 0
                    ? $transaction->new_full_amount_fee
                    : ($transaction->full_amount_fee ?? 0);
                $valueTodayDibayarkan = $transaction->new_value_today_fee && $transaction->new_value_today_fee > 0
                    ? $transaction->new_value_today_fee
                    : ($transaction->value_today_fee ?? 0);

                $totalNominal += $shippingCostDibayarkan + $fullAmountDibayarkan + $valueTodayDibayarkan;

                $data[] = [
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    'Shipping Cost',
                    '',
                    $transaction->shipping_cost ?? '-',
                    '',
                    '',
                    $transaction->new_shipping_cost ?? '-',
                    $shippingCostDibayarkan,
                ];
                $data[] = [
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    'Full Amount Fee',
                    '',
                    $transaction->full_amount_fee ?? '-',
                    '',
                    '',
                    $transaction->new_full_amount_fee ?? '-',
                    $fullAmountDibayarkan,
                ];
                $data[] = [
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    'Value Today Fee',
                    '',
                    $transaction->value_today_fee ?? '-',
                    '',
                    '',
                    $transaction->new_value_today_fee ?? '-',
                    $valueTodayDibayarkan,
                ];
            } elseif ($transaction->base_jenis_pengajuan === 'Pembelian Bahan/Barang/Alat Lokal') {
                $ongkir = $transaction->ongkir ?? 0;
                $asuransi = $transaction->asuransi ?? 0;
                $layanan = $transaction->layanan ?? 0;
                $jasaAplikasi = $transaction->jasa_aplikasi ?? 0;

                $totalNominal += $ongkir + $asuransi + $layanan + $jasaAplikasi;

                $data[] = [
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    'Ongkir',
                    '',
                    $transaction->ongkir ?? '-',
                    '',
                    '',
                    '',
                    $transaction->ongkir ?? '-',
                ];
                $data[] = [
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    'Asuransi',
                    '',
                    $transaction->asuransi ?? '-',
                    '',
                    '',
                    '',
                    $transaction->asuransi ?? '-',
                ];
                $data[] = [
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    'Layanan',
                    '',
                    $transaction->layanan ?? '-',
                    '',
                    '',
                    '',
                    $transaction->layanan ?? '-',
                ];
                $data[] = [
                    '',
                    '',
                    '',
                    '',
                    '',
                    '',
                    'Jasa Aplikasi',
                    '',
                    $transaction->jasa_aplikasi ?? '-',
                    '',
                    '',
                    '',
                    $transaction->jasa_aplikasi ?? '-',
                ];
            }

            // Baris sheet = indeks array + 1, karena headings() kosong.
            $this->barisTotal[] = count($data) + 1;
            $data[] = [
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                '',
                'Total',
                $this->formatRupiah($totalNominal),
            ];
        }


        return $data;
    }

    public function headings(): array
    {
        return [];
    }

    public function styles(Worksheet $sheet)
    {
        $sheet->getStyle('A1:A2')->getFont()->setBold(true);
        $sheet->getStyle('A1:A2')->getFont()->setSize(12);
        $sheet->getStyle('A1:A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $columns = range('A', 'M');
        foreach ($columns as $column) {
            $sheet->mergeCells("{$column}3");
            $sheet->getStyle("{$column}3")->getFont()->setBold(true);
            $sheet->getStyle("{$column}3")->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                ->setVertical(Alignment::VERTICAL_CENTER);
            $sheet->getStyle("{$column}3")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('d2d2db');
        }

        $colIndex = 12;
        $dateHeaders = [];

        $lastColumnIndex = $colIndex;
        $lastColumnLetter = $this->getColumnLetter($lastColumnIndex);

        $sheet->mergeCells("A1:{$lastColumnLetter}1");
        $sheet->mergeCells("A2:{$lastColumnLetter}2");

        $columnLetter = $this->getColumnLetter($colIndex);
        $sheet->mergeCells("{$columnLetter}3");
        $colIndex++;

        $headerFillStyle = [
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => '89D8FC'],
            ],
        ];

        $sheet->getStyle('A1:F1')->applyFromArray($headerFillStyle);
        $sheet->getStyle('A2:F2')->applyFromArray($headerFillStyle);

        $highestRow = $sheet->getHighestRow();
        $highestColumn = $sheet->getHighestColumn();

        $borderStyle = [
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['argb' => '000000'],
                ],
            ],
        ];

        $sheet->getStyle("A3:{$highestColumn}{$highestRow}")->applyFromArray($borderStyle);

        $totalColumns = $colIndex + 2;
        for ($i = 0; $i <= $totalColumns; $i++) {
            $columnLetter = $this->getColumnLetter($i);
            $sheet->getColumnDimension($columnLetter)->setAutoSize(true);
        }

        $sheet->getStyle("L3:L{$highestRow}")
        ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        $sheet->getStyle("M3:M{$highestRow}")
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

        // Baris "Total": tebal + latar kuning di G:M. Baris pertama diberi gaya
        // dengan cara biasa, sisanya memakai indeks gaya (xf) yang sama per
        // kolom. Memanggil getStyle() per baris untuk ratusan transaksi lambat,
        // karena tiap pemanggilan menggandakan gaya lalu mencari kembarannya.
        $barisTotal = $this->barisTotal;
        if ($barisTotal) {
            $contoh = array_shift($barisTotal);
            $sheet->getStyle("G{$contoh}:M{$contoh}")->applyFromArray([
                'font' => ['bold' => true],
                'fill' => [
                    'fillType'   => Fill::FILL_SOLID,
                    'startColor' => ['argb' => 'FFFF00'],
                ],
            ]);
            $sheet->getStyle("L{$contoh}:M{$contoh}")
                ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

            $xf = [];
            foreach (range('G', 'M') as $col) {
                $xf[$col] = $sheet->getCell("{$col}{$contoh}")->getXfIndex();
            }
            foreach ($barisTotal as $row) {
                foreach ($xf as $col => $index) {
                    $sheet->getCell("{$col}{$row}")->setXfIndex($index);
                }
            }
        }
    }

    /**
     * Dulu dideklarasikan sebagai fungsi global di dalam array(), sehingga
     * memanggil array() dua kali dalam satu proses (misalnya dua export
     * berturut-turut di queue worker) berakhir dengan "Cannot redeclare".
     */
    private function formatRupiah($value): string
    {
        return $value ? 'Rp ' . number_format($value, 0, ',', '.') : '-';
    }

    private function getColumnLetter($index)
    {
        $letters = '';
        while ($index >= 0) {
            $letters = chr($index % 26 + 65) . $letters;
            $index = floor($index / 26) - 1;
        }
        return $letters;
    }
}
