<?php

namespace Tests\Feature;

use Tests\TestCase;

class PengambilanBahanApprovalAwalTest extends TestCase
{
    public function test_level_tiga_dengan_manager_tidak_di_auto_approve(): void
    {
        $source = file_get_contents(app_path('Http/Controllers/PengambilanBahanController.php'));

        // store() dan update() sama-sama punya cabang level 3.
        $this->assertSame(
            2,
            substr_count(
                $source,
                'if ($user->job_level == 3 && $user->atasan_level3_id === null && $user->atasan_level2_id === null) {'
            ),
            'Auto-approve level 3 hanya boleh jika atasan level 3 dan level 2 sama-sama kosong.'
        );

        // Level 3 tanpa atasan level 3 tetapi punya Manager menunggu Manager.
        $this->assertSame(
            2,
            substr_count(
                $source,
                "} elseif (\$user->job_level == 3 && \$user->atasan_level3_id === null) {\n"
                . "                // Job level 3 tanpa atasan level 3 tetapi punya Manager"
            )
        );

        // Cabang lama yang meng-auto-approve semua level 3 tanpa atasan level 3 sudah hilang.
        $this->assertStringNotContainsString(
            "if (\$user->job_level == 3 && \$user->atasan_level3_id === null) {\n"
            . "                // Job level 3 dan atasan_level3_id null\n"
            . "                \$status_leader = 'Disetujui';",
            $source
        );
    }
}
