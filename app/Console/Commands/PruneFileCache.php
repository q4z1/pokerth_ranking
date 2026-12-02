<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Laravel's file cache driver never removes expired entries on its own: a file
 * is only dropped when that exact key is read again. Keys that are never read
 * again (per-player, per-IP, old lock keys …) pile up forever.
 *
 * Each cache file starts with a 10-digit expiry timestamp (9999999999 =
 * forever). This deletes the files whose timestamp is in the past, then the
 * empty two-level hash directories.
 */
class PruneFileCache extends Command
{
    protected $signature = 'cache:prune-file {--dry-run : Only count, delete nothing}';

    protected $description = 'Delete expired entries of the file cache store';

    public function handle(): int
    {
        $dir = rtrim((string) config('cache.stores.file.path'), '/');
        if ($dir === '' || !is_dir($dir)) {
            $this->error("Cache directory not found: {$dir}");
            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $now = time();
        $deleted = 0; $kept = 0; $bytes = 0;

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $path = $file->getPathname();
            if ($file->isDir()) {
                // Remove emptied hash directories (not in a dry run).
                if (!$dry) @rmdir($path); // fails silently if not empty
                continue;
            }
            if ($file->getFilename() === '.gitignore') continue;

            $h = @fopen($path, 'rb');
            if ($h === false) continue;
            $head = fread($h, 10);
            fclose($h);

            // Not a cache entry (no 10-digit expiry prefix): leave it alone.
            if ($head === false || strlen($head) !== 10 || !ctype_digit($head)) { $kept++; continue; }

            if ((int) $head < $now) {
                $size = $file->getSize();
                if ($dry || @unlink($path)) { $deleted++; $bytes += $size; }
            } else {
                $kept++;
            }
        }

        $this->info(sprintf(
            '%s %d expired file(s), %.1f MB; %d kept.',
            $dry ? 'Would delete' : 'Deleted', $deleted, $bytes / 1048576, $kept
        ));
        return self::SUCCESS;
    }
}
