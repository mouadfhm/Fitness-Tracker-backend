<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\File;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Dumps the database with mysqldump, gzips it, writes it to the backup disk
 * (config/backup.php) and deletes backups older than keep_days there.
 *
 * Runs nightly from routes/console.php. --single-transaction takes a
 * consistent snapshot without locking tables, so the app keeps working while
 * it runs. The password goes to mysqldump in a temporary options file rather
 * than on the command line, where any process listing would show it.
 */
class BackupDatabase extends Command
{
    protected $signature = 'db:backup {--keep= : Days of backups to keep (default: config backup.keep_days)}';

    protected $description = 'Back up the database to the backup disk and delete old backups';

    private const PREFIX = 'fitness-';
    private const SUFFIX = '.sql.gz';

    public function handle(): int
    {
        $connection = config('database.connections.' . config('database.default'));

        if (!in_array($connection['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            $this->error('db:backup only knows how to dump MySQL or MariaDB.');
            return self::FAILURE;
        }

        $diskName = config('backup.disk');
        $directory = trim((string) config('backup.path'), '/');
        $name = self::PREFIX . Carbon::now('UTC')->format('Ymd-His') . self::SUFFIX;
        $dumpFile = tempnam(sys_get_temp_dir(), 'dump');
        $optionsFile = tempnam(sys_get_temp_dir(), 'mycnf');

        try {
            $this->writeOptionsFile($optionsFile, $connection);
            $this->dump($optionsFile, $connection['database'], $dumpFile);

            $disk = Storage::disk($diskName);
            $disk->putFileAs($directory, new File($dumpFile), $name);

            $size = number_format(filesize($dumpFile) / 1048576, 1);
            $this->info("Backed up to {$diskName}:{$directory}/{$name} ({$size} MB)");

            $deleted = $this->deleteOldBackups($diskName, $directory);
            if ($deleted > 0) {
                $this->line("Deleted {$deleted} backup(s) older than {$this->keepDays()} days.");
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            Log::error('Database backup failed', ['error' => $e->getMessage()]);
            $this->error('Backup failed: ' . $e->getMessage());

            return self::FAILURE;
        } finally {
            @unlink($dumpFile);
            @unlink($optionsFile);
        }
    }

    private function writeOptionsFile(string $path, array $connection): void
    {
        $quote = fn ($value) => '"' . addcslashes((string) $value, "\\\"") . '"';

        $lines = ['[client]', 'user=' . $quote($connection['username'] ?? '')];
        if (($connection['password'] ?? '') !== '') {
            $lines[] = 'password=' . $quote($connection['password']);
        }
        if (!empty($connection['unix_socket'])) {
            $lines[] = 'socket=' . $quote($connection['unix_socket']);
        } else {
            $lines[] = 'host=' . $quote($connection['host'] ?? '127.0.0.1');
            $lines[] = 'port=' . (int) ($connection['port'] ?? 3306);
        }

        chmod($path, 0600);
        file_put_contents($path, implode("\n", $lines) . "\n");
    }

    private function dump(string $optionsFile, string $database, string $target): void
    {
        $process = new Process([
            config('backup.dump_binary'),
            '--defaults-extra-file=' . $optionsFile,
            '--single-transaction',
            '--quick',
            '--no-tablespaces',
            '--default-character-set=utf8mb4',
            $database,
        ]);
        $process->setTimeout(3600);

        $gz = gzopen($target, 'wb6');
        $errors = '';

        $process->run(function ($type, $output) use ($gz, &$errors) {
            if ($type === Process::OUT) {
                gzwrite($gz, $output);
            } else {
                $errors .= $output;
            }
        });
        gzclose($gz);

        if (!$process->isSuccessful()) {
            throw new \RuntimeException(trim($errors) ?: 'mysqldump exited with code ' . $process->getExitCode());
        }
    }

    private function deleteOldBackups(string $diskName, string $directory): int
    {
        $disk = Storage::disk($diskName);
        $cutoff = Carbon::now()->subDays($this->keepDays())->getTimestamp();
        $deleted = 0;

        foreach ($disk->files($directory) as $file) {
            $base = basename($file);
            if (!str_starts_with($base, self::PREFIX) || !str_ends_with($base, self::SUFFIX)) {
                continue;
            }
            if ($disk->lastModified($file) < $cutoff) {
                $disk->delete($file);
                $deleted++;
            }
        }

        return $deleted;
    }

    private function keepDays(): int
    {
        return max(1, (int) ($this->option('keep') ?? config('backup.keep_days')));
    }
}
