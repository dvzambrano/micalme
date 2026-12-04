<?php

namespace App\Console\Commands;

use App\Services\SqlBackup;
use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class BackupDatabase extends Command
{
    protected $signature = 'database:backup';

    protected $description = 'Create a rotating SQL backup and email it when a recipient is configured';

    public function handle(SqlBackup $backup): int
    {
        $directory = storage_path('app/backups');
        $filename = 'backup_'.now()->format('Y-m-d_His_u').'.zip';
        $path = $directory.'/'.$filename;
        $sql = null;

        try {
            $sql = $backup->dump(DB::connection()->getConfig(), $directory, config('database-backup.binary'));
            $backup->archive($sql, $path, (string) config('database-backup.password'));
            $backup->prune($directory.'/backup_*.zip', (int) config('database-backup.keep'));
            $this->info('Respaldo guardado: '.$filename);

            $recipient = trim((string) config('mail.mailers.smtp.username'));
            if ($recipient !== '') {
                $this->sendBackup($path, $filename, $recipient);
                $this->info('Respaldo enviado por correo.');
            }
        } catch (Throwable $exception) {
            report($exception);
            $this->error($exception->getMessage());

            return self::FAILURE;
        } finally {
            if ($sql !== null) {
                File::delete($sql);
            }
        }

        return self::SUCCESS;
    }

    private function sendBackup(string $path, string $filename, string $recipient): void
    {
        if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('La dirección MAIL_USERNAME no es válida.');
        }
        if (filesize($path) > (int) config('database-backup.max_mail_mb') * 1024 * 1024) {
            throw new RuntimeException('El ZIP supera el límite de correo.');
        }

        $sent = Mail::raw(
            'Se adjunta el respaldo SQL de '.config('app.name').' ('.config('app.env').').',
            function (Message $message) use ($recipient, $path, $filename): void {
                $message->to($recipient)
                    ->subject('['.config('app.name').'] Respaldo de base de datos ('.config('app.env').')')
                    ->attach($path, ['as' => $filename, 'mime' => 'application/zip']);
            },
        );

        if ($sent === null) {
            throw new RuntimeException('El correo de respaldo no fue enviado.');
        }
    }
}
