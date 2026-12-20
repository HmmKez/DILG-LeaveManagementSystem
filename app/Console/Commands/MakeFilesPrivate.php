<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class MakeFilesPrivate extends Command
{
    protected $signature = 'files:make-private';
    protected $description = 'Move existing signatures and leave attachments to private storage';

    public function handle(): int
    {
        $public = Storage::disk('public');
        $private = Storage::disk('local');
        foreach (['signatures', 'leave_files'] as $directory) {
            foreach ($public->allFiles($directory) as $path) {
                $contents = $public->get($path);
                if ($contents === null || ($private->exists($path) && $private->get($path) !== $contents)) {
                    $this->error("Unable to safely move {$path}");
                    return self::FAILURE;
                }
                if (!$private->exists($path) && !$private->put($path, $contents)) {
                    $this->error("Unable to write {$path}");
                    return self::FAILURE;
                }
                if ($private->get($path) !== $contents || !$public->delete($path)) {
                    $this->error("Unable to finish moving {$path}");
                    return self::FAILURE;
                }
                $this->line("Moved {$path}");
            }
        }
        // Database paths are disk-relative and remain valid on the private disk.
        return self::SUCCESS;
    }
}
