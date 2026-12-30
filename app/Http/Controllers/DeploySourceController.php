<?php

namespace App\Http\Controllers;

use App\Models\DeploySource;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Audit\NotAudited;
use App\Support\DeploySources\DeploySourcePacker;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DeploySourceController extends Controller
{
    #[NotAudited('Stages an upload; the deploy that uses it is recorded, naming the file')]
    public function start(Request $request, Workspace $workspace, Machine $machine): JsonResponse
    {
        $this->authorize($workspace, $machine);

        $data = $request->validate([
            'filename' => ['required', 'string', 'max:255', 'regex:/\.zip$/i'],
            'size' => ['required', 'integer', 'min:1', 'max:'.DeploySource::MAX_BYTES],
        ], [
            'filename.regex' => 'Upload a .zip of your project folder.',
            'size.max' => 'That zip is over 1 GB. Leave out node_modules and build folders.',
        ]);

        $userId = $request->user()->id;
        $source = Cache::lock("deploy-sources:user:{$userId}", 10)->block(5, fn () => Cache::lock("deploy-sources:workspace:{$workspace->id}", 10)->block(5, fn () => $this->stage($workspace, $userId, $data['filename'], (int) $data['size'])));
        File::ensureDirectoryExists($source->directory());

        return response()->json(['id' => $source->token, 'chunk' => DeploySource::CHUNK_BYTES], 201);
    }

    #[NotAudited('Stages an upload; the deploy that uses it is recorded, naming the file')]
    public function chunk(Request $request, Workspace $workspace, Machine $machine, string $token): JsonResponse
    {
        $this->authorize($workspace, $machine);
        $offset = (int) $request->query('offset', '-1');
        $body = $request->getContent();

        // One at a time for each upload, reading how far it is once it's this one's turn: two that both
        // read it first would both be let in.
        try {
            return Cache::lock('deploy-sources:upload:'.hash('sha256', $token), 60)->block(10, fn () => $this->append($this->uploading($workspace, $token), $offset, $body));
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'The last piece is still being saved. Try again.'], 409);
        }
    }

    private function append(DeploySource $source, int $offset, string $body): JsonResponse
    {
        if ($offset < 0 || $offset !== $source->received) {
            return response()->json(['message' => 'Out of order.', 'received' => $source->received], 409);
        }
        if ($body === '' || strlen($body) > DeploySource::CHUNK_BYTES || $source->received + strlen($body) > $source->size) {
            throw ValidationException::withMessages(['file' => 'That upload got mixed up. Try again.']);
        }

        // Written where it belongs rather than at the end, so what a request that died left behind is written over.
        $file = fopen($source->zipPath(), 'c');
        abort_if($file === false, 500);
        try {
            $written = ftruncate($file, $offset) && fseek($file, $offset) === 0 ? fwrite($file, $body) : false;
        } finally {
            fclose($file);
        }
        abort_if($written !== strlen($body), 500);
        $source->forceFill(['received' => $source->received + strlen($body)])->save();

        return response()->json(['received' => $source->received]);
    }

    #[NotAudited('Stages an upload; the deploy that uses it is recorded, naming the file')]
    public function finish(Workspace $workspace, Machine $machine, string $token, DeploySourcePacker $packer): JsonResponse
    {
        $this->authorize($workspace, $machine);
        $source = $this->uploading($workspace, $token);

        set_time_limit(600);

        if ($source->received !== $source->size) {
            throw ValidationException::withMessages(['file' => 'The upload didn’t finish. Try again.']);
        }

        try {
            $packer->pack($source);
        } catch (ValidationException $e) {
            $source->forceFill(['status' => 'failed'])->save();
            File::deleteDirectory($source->directory());

            throw $e;
        }

        return response()->json([
            ...$source->detection,
            'repo' => $source->repoUrl(),
            'branch' => $source->filename,
            'commit' => $source->commit,
            'upload' => ['filename' => $source->filename, 'files' => $source->files, 'expiresAt' => $source->expires_at->toIso8601String()],
        ]);
    }

    private function stage(Workspace $workspace, int $userId, string $filename, int $size): DeploySource
    {
        $recent = fn (string $column, int $id) => (int) DeploySource::query()
            ->where($column, $id)
            ->where('created_at', '>', now()->subHours(DeploySource::KEEP_HOURS))
            ->sum('size');
        if (max($recent('workspace_id', $workspace->id), $recent('user_id', $userId)) + $size > DeploySource::DAILY_BYTES) {
            throw ValidationException::withMessages(['size' => 'You’ve uploaded 5 GB of zips today, the most for a day. Try again tomorrow, or deploy from Git.']);
        }

        $source = new DeploySource([
            'token' => Str::random(48),
            'filename' => basename($filename),
            'size' => $size,
            'expires_at' => now()->addHours(DeploySource::KEEP_HOURS),
        ]);
        $source->workspace()->associate($workspace);
        $source->forceFill(['user_id' => $userId])->save();

        return $source;
    }

    private function authorize(Workspace $workspace, Machine $machine): void
    {
        Gate::authorize('manageMachines', $workspace);
        abort_unless($machine->workspace_id === $workspace->id, 404);
    }

    private function uploading(Workspace $workspace, string $token): DeploySource
    {
        $source = DeploySource::query()
            ->where('workspace_id', $workspace->id)
            ->where('token', $token)
            ->where('status', 'uploading')
            ->first();
        abort_if($source === null || $source->expires_at->isPast(), 404);

        return $source;
    }
}
