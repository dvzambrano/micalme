<?php

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

class SqlBackup
{
    public function dump(array $connection, string $directory, string $binary, array $tables = []): string
    {
        if (! in_array($connection['driver'], ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('SQL backups require MySQL or MariaDB.');
        }

        $path = $this->temporaryFile($directory);
        try {
            $arguments = [
                $binary, '--no-defaults', '--single-transaction', '--quick', '--no-tablespaces',
                '--triggers', '--skip-dump-date', '--hex-blob', '--order-by-primary',
                '--default-character-set='.($connection['charset'] ?? 'utf8mb4'),
                '--user='.$connection['username'],
                '--result-file='.$path,
            ];
            if (! empty($connection['unix_socket'])) {
                $arguments[] = '--socket='.$connection['unix_socket'];
            } else {
                $arguments[] = '--host='.$connection['host'];
                $arguments[] = '--port='.($connection['port'] ?? 3306);
            }
            if ($tables === []) {
                $arguments[] = '--routines';
                $queueTables = [
                    config('queue.connections.database.table', 'jobs'),
                    config('queue.failed.table', 'failed_jobs'),
                    config('queue.batching.table', 'job_batches'),
                ];
                foreach ($queueTables as $table) {
                    $arguments[] = '--ignore-table-data='.$connection['database'].'.'.$table;
                }
            }

            $process = new Process(
                [...$arguments, '--', $connection['database'], ...$tables],
                env: ['MYSQL_PWD' => (string) ($connection['password'] ?? '')],
                timeout: 300,
            );
            $process->mustRun();
            clearstatcache(true, $path);
            if (filesize($path) === 0) {
                throw new RuntimeException('The database dump is empty.');
            }

            return $path;
        } catch (\Throwable $exception) {
            File::delete($path);

            throw $exception;
        }
    }

    public function archive(string $sql, string $destination, string $password, ?Closure $addFiles = null): void
    {
        $temporary = $this->temporaryFile(dirname($destination));
        $zip = new ZipArchive;

        try {
            if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Unable to open the backup ZIP.');
            }

            $this->addFile($zip, $sql, 'database.sql', $password);
            if ($addFiles !== null) {
                $addFiles($zip);
            }

            if (! $zip->close() || ! rename($temporary, $destination)) {
                throw new RuntimeException('Unable to save the backup ZIP.');
            }
        } finally {
            File::delete($temporary);
        }
    }

    public function addFile(ZipArchive $zip, string $path, string $name, string $password): void
    {
        if (! $zip->addFile($path, $name)
            || ($password !== '' && ! $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password))) {
            throw new RuntimeException('Unable to add or encrypt '.$name.' in the backup ZIP.');
        }
    }

    private function temporaryFile(string $directory): string
    {
        File::ensureDirectoryExists($directory, 0700);
        $path = tempnam($directory, '.backup-');
        if ($path === false) {
            throw new RuntimeException('Unable to reserve a private backup file.');
        }

        return $path;
    }

    public function prune(string $pattern, int $keep): void
    {
        $files = File::glob($pattern);
        rsort($files, SORT_STRING);
        File::delete(array_slice($files, max(1, $keep)));
    }
}
