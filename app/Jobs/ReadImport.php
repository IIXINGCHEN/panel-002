<?php

namespace App\Jobs;

use App\Models\Import;
use App\Support\Imports\Coolify\CoolifyApi;
use App\Support\Imports\Dokploy\DokployApi;
use App\Support\Imports\Dokploy\DokployBundle;
use App\Support\Imports\Dokploy\DokploySnapshot;
use App\Support\Imports\ImportFailed;
use App\Support\Imports\Platform;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Reads what an import was given (a Dokploy or Coolify address and key, or a
 * Dokploy export file and its passphrase) into its snapshot. Opening an export takes
 * several seconds of scrypt, and an API with many services takes a request
 * each, so it runs here rather than in the request.
 *
 * @phpstan-import-type Snapshot from DokploySnapshot
 */
class ReadImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $importId) {}

    public function handle(): void
    {
        $import = Import::query()->find($this->importId);
        if ($import === null || $import->status !== Import::READING) {
            return;
        }
        $credentials = $import->credentials ?? [];
        $coolify = $import->platform === Platform::COOLIFY;

        try {
            $snapshot = match (true) {
                $coolify && $import->source === 'api' => (new CoolifyApi((string) ($credentials['url'] ?? ''), (string) ($credentials['key'] ?? '')))->read(),
                $coolify => throw new ImportFailed('Unknown import source.'),
                $import->source === 'api' => (new DokployApi((string) ($credentials['url'] ?? ''), (string) ($credentials['key'] ?? '')))->read(),
                $import->source === 'file' => self::fromFile((string) ($credentials['bundle'] ?? ''), (string) ($credentials['passphrase'] ?? '')),
                default => throw new ImportFailed('Unknown import source.'),
            };
            // Kept, and decrypted on every look at it, so it has to stay a reasonable size.
            if (strlen((string) json_encode($snapshot)) > DokploySnapshot::MAX_BYTES) {
                throw new ImportFailed($coolify
                    ? self::t('That’s more than ServerOS keeps in one import. Make a token in Coolify for a team with fewer projects and import with that.')
                    : self::t('That’s more than ServerOS keeps in one import. Export one project from Dokploy and import the file instead.'));
            }
            // A new export of the same project, not another one in its place.
            $before = array_column($import->snapshot['projects'] ?? [], 'id');
            if ($import->source === 'file' && $before !== [] && array_intersect($before, array_column($snapshot['projects'], 'id')) === []) {
                throw new ImportFailed(self::t('That export is of another project. Export the same project from Dokploy, then read it again.'), 'file');
            }
            if (DokploySnapshot::count($snapshot) === 0) {
                throw new ImportFailed($coolify
                    ? self::t('Coolify has no apps, databases or services to import there. Check the token is for the team that has them.')
                    : self::t('Dokploy has no services to import there. Add the key of an owner or admin, who sees every project.'), $import->source === 'api' ? 'api_key' : null);
            }
            $import->forceFill([
                'status' => Import::READY,
                'snapshot' => $snapshot,
                'version' => $snapshot['version'] === null ? null : mb_substr($snapshot['version'], 0, 40),
                'error' => null,
                'error_field' => null,
                'read_at' => now(),
                // Not kept once it's read: nothing reads it again, so a key or a passphrase would only sit there.
                'credentials' => null,
            ])->save();
        } catch (ImportFailed $e) {
            self::stop($import, $e->getMessage(), $e->field);
        } catch (\Throwable $e) {
            Log::warning('Reading an import failed', ['import' => $import->id, 'error' => $e->getMessage()]);
            self::stop($import, self::t('Something went wrong reading it. Try again, and if it keeps happening, let us know.'));
        }
    }

    public function failed(\Throwable $e): void
    {
        // Only once its time is up: a second delivery of a read that's still
        // running fails too, and mustn't mark it failed under the first.
        $import = Import::query()->whereKey($this->importId)->where('status', Import::READING)
            ->where('updated_at', '<', now()->subSeconds($this->timeout))->first();
        if ($import !== null) {
            self::stop($import, self::t('Reading it took too long. Try again.'));
        }
    }

    /**
     * A read that didn't finish. One read before keeps what it read then, so
     * what moved from it still has where it came from: only the new read is
     * lost, and it says why.
     */
    public static function stop(Import $import, string $error, ?string $field = null): void
    {
        $set = ['error' => $error, 'error_field' => $field, 'credentials' => null, 'updated_at' => now()];
        // Only a read still underway: one that finished meanwhile keeps what it found.
        $reading = fn () => Import::query()->whereKey($import->id)->where('status', Import::READING);
        $reading()->whereNull('snapshot')->update([...$set, 'status' => Import::FAILED]);
        $reading()->whereNotNull('snapshot')->update([...$set, 'status' => Import::READY]);
        $import->refresh();
    }

    /** @return Snapshot */
    private static function fromFile(string $bundle, string $passphrase): array
    {
        $tree = DokployBundle::open($bundle, $passphrase);

        return DokploySnapshot::make([$tree], [], null, $tree['warnings']);
    }

    private static function t(string $text): string
    {
        return is_string($line = __($text)) ? $line : $text;
    }
}
