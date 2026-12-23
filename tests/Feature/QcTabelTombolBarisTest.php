<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Tombol aksi di tabel QC harus ikut unit di barisnya.
 *
 * Dulu tombolnya memakai wire:ignore dan barisnya tanpa wire:key: setelah pindah
 * halaman, "Add to Gudang" di baris -2 memproses unit -10.
 */
class QcTabelTombolBarisTest extends TestCase
{
    #[Test]
    #[DataProvider('tabel')]
    public function tombol_terikat_ke_unit_dan_urutan_daftar_tetap(string $view, string $komponen): void
    {
        $isi = preg_replace('/\{\{--.*?--\}\}/s', '', file_get_contents(resource_path("views/livewire/quality/{$view}.blade.php")));
        $baris = substr($isi, strpos($isi, '@forelse($qcList'), strpos($isi, '</tbody>') - strpos($isi, '@forelse($qcList'));

        $this->assertStringContainsString('wire:key="qc-{{ $item->id }}"', $baris);
        $this->assertStringNotContainsString('wire:ignore', $baris);
        // data-feather hanya diganti saat halaman dimuat; di baris baru ikonnya hilang.
        $this->assertStringNotContainsString('data-feather', $baris);

        $this->assertMatchesRegularExpression(
            "/orderBy\('created_at', 'desc'\)\s*(\/\/[^\n]*\s*)?->orderBy\('id'\)/s",
            file_get_contents(app_path("Livewire/Quality/{$komponen}.php"))
        );
    }

    public static function tabel(): array
    {
        return [
            'setengah jadi' => ['qc-produk-setengah-jadi-table', 'QcProdukSetengahJadiTable'],
            'produk jadi' => ['qc-produk-jadi-table', 'QcProdukJadiTable'],
        ];
    }
}
