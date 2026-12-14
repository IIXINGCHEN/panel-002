<?php

namespace App\Console\Commands;

use App\Support\Updates\PanelBackupCipher;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Opens a backup sent to a destination: the recovery key on the first line
 * of stdin, then the .tar.enc file; the tar comes out on stdout. It needs no
 * database, so it works on a new install before anything is restored.
 * serveros-panel decrypt runs it.
 */
class PanelBackupDecrypt extends Command
{
    protected $signature = 'panel:backup-decrypt';

    protected $description = 'Decrypt a backup of the install: the recovery key on the first line of stdin, then the backup';

    /** Where the key and backup are read from, and the tar goes; tests point them at files. */
    public static string $source = 'php://stdin';

    public static string $target = 'php://stdout';

    public function handle(): int
    {
        $stdin = fopen(self::$source, 'rb');
        // Straight to the stream: the console's output isn't made for binary.
        $stdout = fopen(self::$target, 'wb');
        try {
            if ($stdin === false || $stdout === false) {
                throw new RuntimeException('Couldn’t read the backup.');
            }
            $key = fgets($stdin, 512);
            PanelBackupCipher::decrypt($stdin, function (string $plain) use ($stdout): void {
                if (fwrite($stdout, $plain) !== strlen($plain)) {
                    throw new RuntimeException('Couldn’t write the opened backup out.');
                }
            }, $key === false ? '' : $key);
        } catch (Throwable $e) {
            if (! $e instanceof RuntimeException) {
                report($e);
            }
            // Not on stdout: that's the tar.
            $this->output->getErrorStyle()->writeln($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
