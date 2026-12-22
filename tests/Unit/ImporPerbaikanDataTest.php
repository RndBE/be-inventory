<?php

namespace Tests\Unit;

use App\Exceptions\PerbaikanDataDitolak;
use App\Services\ImporPerbaikanData;
use App\Services\PerbaikanDataService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Impor baris perubahan Perbaikan Data dari Excel.
 *
 * Yang dijaga: baris yang ditunjuk harus tepat, dan yang meragukan ditolak
 * dengan sebab yang bisa dikerjakan, bukan ditebak.
 */
class ImporPerbaikanDataTest extends TestCase
{
    private const JUDUL = ['Jenis *', 'Kode Transaksi *', 'Kode Bahan / Serial Number', 'Kolom yang Dikoreksi *', 'Nilai Baru *', 'Alasan *'];

    private ImporPerbaikanData $impor;

    private array $berkas = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->impor = new ImporPerbaikanData(new PerbaikanDataService());
        $this->siapkanModulUji();

        $induk = ImporUjiInduk::create(['kode_transaksi' => 'KBM-001', 'tgl_masuk' => '2026-01-12 15:41:51']);
        $lain = ImporUjiInduk::create(['kode_transaksi' => 'KBM-002']);
        $mouse = ImporUjiBahan::create(['kode_bahan' => 'GA - 0001', 'nama_bahan' => 'Mouse']);
        $kabel = ImporUjiBahan::create(['kode_bahan' => 'GA-0001', 'nama_bahan' => 'Kabel']);

        $baris = ['uji_induk_id' => $induk->id, 'qty' => 2, 'unit_price' => 100.5, 'sub_total' => 201];
        ImporUjiBaris::create($baris + ['uji_bahan_id' => $mouse->id]);
        ImporUjiBaris::create($baris + ['uji_bahan_id' => $kabel->id]);
        ImporUjiBaris::create($baris + ['serial_number' => '2611101002037029']);
        // Dua baris bahan yang sama dalam satu transaksi.
        ImporUjiBaris::create(['uji_induk_id' => $lain->id, 'uji_bahan_id' => $mouse->id, 'qty' => 1]);
        ImporUjiBaris::create(['uji_induk_id' => $lain->id, 'uji_bahan_id' => $mouse->id, 'qty' => 5]);
    }

    protected function tearDown(): void
    {
        foreach ($this->berkas as $satu) {
            @unlink($satu);
        }

        foreach (['impor_uji_baris', 'impor_uji_induk', 'impor_uji_bahan'] as $tabel) {
            Schema::dropIfExists($tabel);
        }

        parent::tearDown();
    }

    #[Test]
    public function baris_ditunjuk_lewat_kode_bahan_dan_nilai_lama_dibaca_dari_database(): void
    {
        $hasil = $this->pratinjau([['Uji Impor', 'KBM-001', 'GA-0001', 'Harga', '417261,26', 'Sesuai invoice']]);

        $this->assertSame('siap', $hasil[0]['status']);
        $this->assertSame('2', $hasil[0]['modul_id']);
        $this->assertSame('unit_price', $hasil[0]['field']);
        $this->assertSame('100.5', $hasil[0]['nilai_lama']);
        $this->assertSame('417261.26', $hasil[0]['nilai_baru']);
        $this->assertSame(2, $hasil[0]['baris']);
    }

    /** "GA - 0001" dan "GA-0001" di master bahan adalah dua barang berbeda. */
    #[Test]
    public function kode_bahan_yang_beda_spasi_tidak_tertukar(): void
    {
        $hasil = $this->pratinjau([
            ['Uji Impor', 'KBM-001', 'ga - 0001', 'Jumlah', '3', 'x'],
            ['Uji Impor', 'KBM-001', 'GA -0001', 'Jumlah', '3', 'x'],
        ]);

        $this->assertSame('1', $hasil[0]['modul_id']);
        $ditolak = $this->yangDitolak($hasil);
        $this->assertStringContainsString('tidak ada di KBM-001', $ditolak[0]['pesan']);
    }

    #[Test]
    public function nama_bahan_dan_serial_number_juga_bisa_menunjuk_baris(): void
    {
        $hasil = $this->pratinjau([
            ['Uji Impor', 'KBM-001', 'Mouse', 'Sisa', '1', 'x'],
            ['Uji Impor', 'KBM-001', '2611101002037029', 'Sisa', '1', 'x'],
        ]);

        $this->assertSame(['1', '3'], array_column($hasil, 'modul_id'));
    }

    /** Label "Keterangan" ada di dokumen dan di baris; Kode Bahan yang menentukan. */
    #[Test]
    public function kode_bahan_kosong_berarti_dokumennya(): void
    {
        $hasil = $this->pratinjau([
            ['Uji Impor', 'KBM-001', '', 'Keterangan', 'dokumen', 'x'],
            ['Uji Impor', 'KBM-001', 'Mouse', 'Keterangan', 'baris', 'x'],
        ]);

        $this->assertSame(['impor_uji_induk', 'impor_uji_baris'], array_column($hasil, 'modul'));
    }

    #[Test]
    public function baris_yang_cocok_ke_dua_record_ditolak(): void
    {
        $hasil = $this->pratinjau([['Uji Impor', 'KBM-002', 'GA - 0001', 'Jumlah', '3', 'x']]);

        $this->assertSame('ditolak', $hasil[0]['status']);
        $this->assertStringContainsString('2 baris cocok', $hasil[0]['pesan']);
    }

    #[Test]
    #[DataProvider('barisSalah')]
    public function baris_salah_ditolak_dengan_sebabnya(array $baris, string $pesan): void
    {
        $hasil = $this->pratinjau([$baris]);

        $this->assertSame('ditolak', $hasil[0]['status']);
        $this->assertStringContainsString($pesan, $hasil[0]['pesan']);
    }

    public static function barisSalah(): array
    {
        return [
            'jenis asing' => [['Entah', 'KBM-001', 'Mouse', 'Jumlah', '3', 'x'], 'tidak dikenal'],
            'jenis kosong' => [['', 'KBM-001', 'Mouse', 'Jumlah', '3', 'x'], 'Jenis belum diisi'],
            'kode tidak ada' => [['Uji Impor', 'KBM-999', 'Mouse', 'Jumlah', '3', 'x'], 'tidak ditemukan'],
            'kolom tidak ada' => [['Uji Impor', 'KBM-001', 'Mouse', 'Warna', '3', 'x'], 'tidak ada di Uji Impor'],
            'kolom bahan tanpa bahan' => [['Uji Impor', 'KBM-001', '', 'Jumlah', '3', 'x'], 'milik baris bahan'],
            'kolom dokumen dengan bahan' => [['Uji Impor', 'KBM-001', 'Mouse', 'Tanggal Masuk', '12/01/2026', 'x'], 'milik dokumennya'],
            'nilai kosong' => [['Uji Impor', 'KBM-001', 'Mouse', 'Jumlah', '', 'x'], 'Nilai Baru belum diisi'],
            'alasan kosong' => [['Uji Impor', 'KBM-001', 'Mouse', 'Jumlah', '3', ''], 'Alasan belum diisi'],
            'bukan angka' => [['Uji Impor', 'KBM-001', 'Mouse', 'Jumlah', 'tiga', 'x'], 'bukan angka'],
            'angka ambigu' => [['Uji Impor', 'KBM-001', 'Mouse', 'Harga', '1.500', 'x'], 'ambigu'],
            'tanggal tidak ada' => [['Uji Impor', 'KBM-001', '', 'Tanggal Masuk', '31/02/2026', 'x'], 'bukan tanggal'],
            'serial number jadi angka' => [['Uji Impor', 'KBM-001', 2611101002037029, 'Jumlah', '3', 'x'], 'dibulatkan Excel'],
        ];
    }

    /** Sel angka 1,234 bukan "1.234" yang ambigu, dan form harus menerimanya lagi. */
    #[Test]
    public function sel_angka_dibaca_apa_adanya_dan_lolos_pemeriksaan_form(): void
    {
        $hasil = $this->pratinjau([['Uji Impor', 'KBM-001', 'Mouse', 'Harga', 1.234, 'x']]);

        $this->assertSame('siap', $hasil[0]['status']);
        $this->assertSame('1.2340', $hasil[0]['nilai_baru']);
        $this->assertSame('1.234', (new PerbaikanDataService())->angkaDariForm($hasil[0]['nilai_baru'], 'Harga'));
    }

    #[Test]
    public function tanggal_dibaca_hari_bulan_tahun_atau_dari_sel_tanggal(): void
    {
        $teks = $this->pratinjau([['Uji Impor', 'KBM-001', '', 'Tanggal Masuk', '02/03/2026', 'x']]);
        $sel = $this->pratinjau([['Uji Impor', 'KBM-001', '', 'Tanggal Masuk', 46083.5, 'x']]);

        $this->assertSame('2026-03-02 00:00:00', $teks[0]['nilai_baru']);
        $this->assertSame('2026-03-02 12:00:00', $sel[0]['nilai_baru']);
    }

    #[Test]
    public function nilai_yang_sama_dilewati_dan_kolom_yang_diulang_ditolak(): void
    {
        $hasil = $this->pratinjau([
            ['Uji Impor', 'KBM-001', 'Mouse', 'Harga', '100,50', 'x'],
            ['Uji Impor', 'KBM-001', 'Kabel', 'Sisa', '1', 'x'],
            ['Uji Impor', 'KBM-001', 'GA-0001', 'Sisa', '2', 'x'],
        ]);

        $this->assertSame(['dilewati', 'siap', 'ditolak'], array_column($hasil, 'status'));
        $this->assertStringContainsString('baris 3', $hasil[2]['pesan']);
    }

    #[Test]
    public function sub_total_diusulkan_dari_harga_dan_jumlah_yang_baru(): void
    {
        $hasil = $this->pratinjau([
            ['Uji Impor', 'KBM-001', 'Mouse', 'Harga', '200,25', 'invoice'],
            ['Uji Impor', 'KBM-001', 'Mouse', 'Jumlah', '3', 'invoice'],
        ]);

        $this->assertCount(3, $hasil);
        $this->assertSame(['sub_total', '201', '600.75', 'invoice'], [
            $hasil[2]['field'], $hasil[2]['nilai_lama'], $hasil[2]['nilai_baru'], $hasil[2]['alasan'],
        ]);
        $this->assertArrayNotHasKey('_record', $hasil[0]);
    }

    #[Test]
    public function sub_total_tidak_diusulkan_kalau_diisi_sendiri_atau_bukan_hasil_kali(): void
    {
        $sendiri = $this->pratinjau([
            ['Uji Impor', 'KBM-001', 'Mouse', 'Harga', '200', 'x'],
            ['Uji Impor', 'KBM-001', 'Mouse', 'Sub Total', '390', 'x'],
        ]);
        $this->assertSame(['200', '390'], array_column($sendiri, 'nilai_baru'));

        ImporUjiBaris::whereKey(1)->update(['sub_total' => 150]);
        $potongan = $this->pratinjau([['Uji Impor', 'KBM-001', 'Mouse', 'Harga', '200', 'x']]);
        $this->assertCount(1, $potongan);
        $this->assertStringContainsString('tidak dihitung otomatis', $potongan[0]['pesan']);
    }

    #[Test]
    public function urutan_kolom_boleh_berubah_dan_kolom_tambahan_diabaikan(): void
    {
        $berkas = $this->tulis([
            ['Judul bebas'],
            ['Alasan', 'Nilai Lama', 'Nilai Baru', 'Kolom yang Dikoreksi', 'Kode Bahan / Serial Number', 'Kode Transaksi', 'Jenis'],
            ['x', '999', '3', 'Jumlah', 'Mouse', 'KBM-001', 'Uji Impor'],
        ]);

        $hasil = $this->impor->pratinjau($berkas)['baris'];
        $this->assertSame(['siap', '2', 3], [$hasil[0]['status'], $hasil[0]['nilai_lama'], $hasil[0]['baris']]);
    }

    #[Test]
    #[DataProvider('berkasSalah')]
    public function berkas_yang_tidak_bisa_dipakai_ditolak(?array $isi, string $pesan): void
    {
        if ($isi === null) {
            $berkas = $this->berkas[] = tempnam(sys_get_temp_dir(), 'pdi');
            file_put_contents($berkas, 'bukan excel');
        } else {
            $berkas = $this->tulis($isi);
        }

        $this->expectException(PerbaikanDataDitolak::class);
        $this->expectExceptionMessage($pesan);
        $this->impor->pratinjau($berkas);
    }

    public static function berkasSalah(): array
    {
        $baris = ['Uji Impor', 'KBM-001', 'Mouse', 'Jumlah', '3', 'x'];

        return [
            'bukan excel' => [null, 'tidak terbaca'],
            'judul kurang' => [[['Jenis', 'Kode Transaksi'], ['a', 'b']], 'Judul kolom tidak lengkap'],
            'kosong' => [[self::JUDUL], 'belum berisi'],
            'terlalu banyak' => [[self::JUDUL, ...array_fill(0, 1001, $baris)], 'lebih dari 1000 baris'],
        ];
    }

    /** Template yang baru diunduh harus terbaca lagi, dan labelnya tidak boleh kembar. */
    #[Test]
    public function template_bisa_dibaca_balik_dan_label_kolomnya_unik(): void
    {
        $berkas = $this->berkas[] = tempnam(sys_get_temp_dir(), 'pdi');
        $buku = $this->impor->template();
        $buku->getSheetByName(ImporPerbaikanData::SHEET_ISI)
            ->fromArray(['Uji Impor', 'KBM-001', 'Mouse', 'Jumlah', '3', 'x'], null, 'A2');
        (new Xlsx($buku))->save($berkas);

        $this->assertSame('siap', $this->impor->pratinjau($berkas)['baris'][0]['status']);

        foreach ($this->impor->kolomPerJenis() as $jenis => $kolom) {
            $label = array_map(fn ($k) => ($k['rinci'] ? 'baris ' : 'dokumen ') . mb_strtolower($k['label']), $kolom);
            $this->assertSame(array_values(array_unique($label)), $label, "Label kembar di {$jenis}.");
        }
    }

    // ================= Alat bantu =================

    private function pratinjau(array $baris): array
    {
        return $this->impor->pratinjau($this->tulis([self::JUDUL, ...$baris]))['baris'];
    }

    private function yangDitolak(array $hasil): array
    {
        return array_values(array_filter($hasil, fn ($b) => $b['status'] === 'ditolak'));
    }

    private function tulis(array $isi): string
    {
        $buku = new Spreadsheet();
        $lembar = $buku->getActiveSheet();

        foreach ($isi as $r => $baris) {
            foreach ($baris as $c => $nilai) {
                $lembar->getCell([$c + 1, $r + 1])->setValueExplicit(
                    $nilai,
                    is_string($nilai) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC
                );
            }
        }

        $berkas = $this->berkas[] = tempnam(sys_get_temp_dir(), 'pdi');
        (new Xlsx($buku))->save($berkas);

        return $berkas;
    }

    private function siapkanModulUji(): void
    {
        Schema::create('impor_uji_bahan', function (Blueprint $tabel) {
            $tabel->id();
            $tabel->string('kode_bahan');
            $tabel->string('nama_bahan');
        });

        Schema::create('impor_uji_induk', function (Blueprint $tabel) {
            $tabel->id();
            $tabel->string('kode_transaksi');
            $tabel->dateTime('tgl_masuk')->nullable();
            $tabel->string('keterangan')->nullable();
        });

        Schema::create('impor_uji_baris', function (Blueprint $tabel) {
            $tabel->id();
            $tabel->unsignedBigInteger('uji_induk_id');
            $tabel->unsignedBigInteger('uji_bahan_id')->nullable();
            $tabel->decimal('qty', 15, 2)->nullable();
            $tabel->decimal('unit_price', 15, 4)->nullable();
            $tabel->decimal('sisa', 15, 2)->nullable();
            $tabel->decimal('sub_total', 15, 2)->nullable();
            $tabel->string('keterangan')->nullable();
            $tabel->string('serial_number')->nullable();
        });

        config()->set('perbaikan_data.modul.impor_uji_induk', [
            'label' => 'Transaksi Uji',
            'model' => ImporUjiInduk::class,
            'kode' => 'kode_transaksi',
            'jenis' => ['Uji Impor'],
            'field' => [
                'tgl_masuk' => ['label' => 'Tanggal Masuk', 'tipe' => 'datetime'],
                'keterangan' => ['label' => 'Keterangan', 'tipe' => 'string'],
            ],
        ]);

        config()->set('perbaikan_data.modul.impor_uji_baris', [
            'label' => 'Bahan',
            'model' => ImporUjiBaris::class,
            'jenis' => ['Uji Impor'],
            'induk' => ['relasi' => 'induk', 'kode' => 'kode_transaksi'],
            'label_relasi' => ['relasi' => 'dataBahan', 'kolom' => 'nama_bahan'],
            'field' => [
                'qty' => ['label' => 'Jumlah', 'tipe' => 'decimal'],
                'unit_price' => ['label' => 'Harga', 'tipe' => 'decimal'],
                'sisa' => ['label' => 'Sisa', 'tipe' => 'decimal'],
                'sub_total' => ['label' => 'Sub Total', 'tipe' => 'decimal'],
                'keterangan' => ['label' => 'Keterangan', 'tipe' => 'string'],
                'serial_number' => ['label' => 'Serial Number', 'tipe' => 'string'],
            ],
            'turunan' => ['sub_total' => ['qty', 'unit_price']],
        ]);
    }
}

class ImporUjiInduk extends Model
{
    protected $table = 'impor_uji_induk';

    public $timestamps = false;

    protected $guarded = [];
}

class ImporUjiBahan extends Model
{
    protected $table = 'impor_uji_bahan';

    public $timestamps = false;

    protected $guarded = [];
}

class ImporUjiBaris extends Model
{
    protected $table = 'impor_uji_baris';

    public $timestamps = false;

    protected $guarded = [];

    public function induk()
    {
        return $this->belongsTo(ImporUjiInduk::class, 'uji_induk_id');
    }

    public function dataBahan()
    {
        return $this->belongsTo(ImporUjiBahan::class, 'uji_bahan_id');
    }
}
