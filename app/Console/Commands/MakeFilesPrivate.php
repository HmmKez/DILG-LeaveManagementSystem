<?php

namespace App\Console\Commands;

use App\Support\PrivateFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Moves leave attachments and signature images out of public storage (flaw S4).
 *
 * Before: storage/app/public/{leave_files,signatures}/...  (served at /storage/... to anyone)
 *         public/signatures/...                            (very old uploads)
 * After:  storage/app/private/{leave_files,signatures}/... (served only by FileController)
 *
 * Stored paths in the database are relative ("leave_files/abc.pdf") and stay the same;
 * PrivateFiles::absolutePath() looks on the private disk first, so no rows change.
 *
 * Safe to run more than once. Each file is copied, verified by size and hash,
 * and only then removed from the public location.
 *
 *   php artisan files:make-private --dry-run   # list what would move
 *   php artisan files:make-private             # move
 */
class MakeFilesPrivate extends Command
{
    protected $signature = 'files:make-private
        {--dry-run : List the files without moving them}
        {--legacy-root= : Folder holding very old uploads (default: the public/ folder)}';

    protected $description = 'Move leave attachments and signatures from public to private storage';

    private const DIRECTORIES = ['leave_files', 'signatures'];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $public = Storage::disk('public');
        $private = Storage::disk(PrivateFiles::DISK);

        $moved = $skipped = $failed = 0;

        $sources = [];
        foreach (self::DIRECTORIES as $directory) {
            foreach ($public->allFiles($directory) as $path) {
                $sources[$path] = $public->path($path);
            }

            // Very old uploads written directly under public/.
            $legacyRoot = $this->option('legacy-root') ?: public_path();
            $legacyDir = rtrim($legacyRoot, '/\\').DIRECTORY_SEPARATOR.$directory;
            if (is_dir($legacyDir)) {
                foreach (File::allFiles($legacyDir) as $file) {
                    $relative = $directory.'/'.str_replace('\\', '/', $file->getRelativePathname());
                    $sources[$relative] ??= $file->getPathname();
                }
            }
        }

        if ($sources === []) {
            $this->info('Nothing to move: no files found in public storage.');

            return self::SUCCESS;
        }

        foreach ($sources as $relative => $absoluteSource) {
            if ($private->exists($relative)) {
                if (hash_file('sha256', $private->path($relative)) === hash_file('sha256', $absoluteSource)) {
                    // Already copied on an earlier run; just remove the public copy.
                    if (! $dryRun) {
                        @unlink($absoluteSource);
                    }
                    $skipped++;
                } else {
                    $this->warn("Skipped {$relative}: a different file with that name is already private.");
                    $failed++;
                }
                continue;
            }

            if ($dryRun) {
                $this->line("would move {$relative}");
                $moved++;
                continue;
            }

            $stream = fopen($absoluteSource, 'rb');
            $written = $stream !== false && $private->writeStream($relative, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }

            if (! $written || hash_file('sha256', $private->path($relative)) !== hash_file('sha256', $absoluteSource)) {
                $this->error("Failed to copy {$relative}; the public copy was left in place.");
                $failed++;
                continue;
            }

            @unlink($absoluteSource);
            $moved++;
        }

        $this->info(($dryRun ? 'Would move' : 'Moved')." {$moved} file(s); {$skipped} already private; {$failed} problem(s).");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
