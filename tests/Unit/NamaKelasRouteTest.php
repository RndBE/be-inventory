<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Huruf besar-kecil nama controller di route harus sama dengan nama berkasnya.
 *
 * Di Windows "Controllers\API" tetap ketemu walaupun foldernya "Api", tapi di
 * server Linux tidak: seluruh /api/dashboard/* pernah 500 karena itu.
 */
class NamaKelasRouteTest extends TestCase
{
    #[Test]
    public function controller_di_route_sama_persis_dengan_nama_berkasnya(): void
    {
        $berkas = [];
        $isi = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Http/Controllers'), \FilesystemIterator::SKIP_DOTS));

        foreach ($isi as $satu) {
            $relatif = substr($satu->getPathname(), strlen(app_path()) + 1, -4);
            $berkas['App\\' . strtr($relatif, '/', '\\')] = true;
        }

        $salah = [];

        foreach (Route::getRoutes() as $route) {
            $kelas = ltrim(explode('@', $route->getAction('controller') ?? '')[0], '\\');

            if (str_starts_with($kelas, 'App\\Http\\Controllers\\') && ! isset($berkas[$kelas])) {
                $salah[$kelas] = $route->uri();
            }
        }

        $this->assertSame([], $salah);
    }
}
