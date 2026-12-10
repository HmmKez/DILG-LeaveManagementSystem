<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Task 1.9: `files:make-private` moves existing uploads off the public disk. */
class MakeFilesPrivateCommandTest extends TestCase
{
    use RefreshDatabase;

    /** Temporary stand-in for public/, so the test never touches real uploads. */
    private string $legacyRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->legacyRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lms-legacy-'.uniqid();
        mkdir($this->legacyRoot.DIRECTORY_SEPARATOR.'signatures', 0777, true);
        file_put_contents($this->legacyRoot.DIRECTORY_SEPARATOR.'signatures'.DIRECTORY_SEPARATOR.'ancient.png', 'OLD');

        Storage::fake('local');
        Storage::fake('public');

        Storage::disk('public')->put('leave_files/a.pdf', 'A');
        Storage::disk('public')->put('signatures/b.png', 'B');
        Storage::disk('public')->put('profile_images/c.png', 'C'); // not sensitive, stays public
    }

    public function test_dry_run_changes_nothing(): void
    {
        $this->artisan('files:make-private', ['--dry-run' => true, '--legacy-root' => $this->legacyRoot])->assertSuccessful();

        Storage::disk('public')->assertExists(['leave_files/a.pdf', 'signatures/b.png']);
        Storage::disk('local')->assertMissing(['leave_files/a.pdf', 'signatures/b.png']);
    }

    public function test_moves_attachments_and_signatures_and_is_safe_to_rerun(): void
    {
        $this->artisan('files:make-private', ['--legacy-root' => $this->legacyRoot])->assertSuccessful();
        $this->artisan('files:make-private', ['--legacy-root' => $this->legacyRoot])->assertSuccessful();

        Storage::disk('local')->assertExists(['leave_files/a.pdf', 'signatures/b.png']);
        Storage::disk('public')->assertMissing(['leave_files/a.pdf', 'signatures/b.png']);
        Storage::disk('public')->assertExists('profile_images/c.png');
        $this->assertSame('A', Storage::disk('local')->get('leave_files/a.pdf'));

        // Very old uploads under public/signatures are moved too.
        $this->assertSame('OLD', Storage::disk('local')->get('signatures/ancient.png'));
        $this->assertFileDoesNotExist($this->legacyRoot.DIRECTORY_SEPARATOR.'signatures'.DIRECTORY_SEPARATOR.'ancient.png');
    }

    public function test_does_not_overwrite_a_different_private_file(): void
    {
        Storage::disk('local')->put('leave_files/a.pdf', 'DIFFERENT');

        $this->artisan('files:make-private', ['--legacy-root' => $this->legacyRoot])->assertFailed();

        $this->assertSame('DIFFERENT', Storage::disk('local')->get('leave_files/a.pdf'));
        Storage::disk('public')->assertExists('leave_files/a.pdf');
    }
}
