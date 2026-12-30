<?php

namespace App\Http\Controllers;

use App\Jobs\MoveImport;
use App\Models\Activity;
use App\Models\Import;
use App\Models\Machine;
use App\Models\Workspace;
use App\Support\Audit\Audited;
use App\Support\Imports\Coolify\CoolifyApi;
use App\Support\Imports\Dokploy\DokployApi;
use App\Support\Imports\Dokploy\DokployBundle;
use App\Support\Imports\Dokploy\DokployData;
use App\Support\Imports\Dokploy\DokployMove;
use App\Support\Imports\Imports;
use App\Support\Imports\Platform;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Moving another platform's projects into ServerOS, starting with reading
 * them: a Dokploy or Coolify install through its API, or a project Dokploy
 * exported. Reading takes a workspace admin, since it brings in every app's
 * secrets.
 */
class ImportController extends Controller
{
    #[Audited]
    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        $platform = in_array($request->input('platform'), Platform::ALL, true) ? (string) $request->input('platform') : Platform::DOKPLOY;
        $data = $request->validate([
            'platform' => ['nullable', 'string', Rule::in(Platform::ALL)],
            'source' => ['required', Rule::in(Platform::sources($platform))],
            'url' => ['required_if:source,api', 'nullable', 'string', 'max:500'],
            'api_key' => ['required_if:source,api', 'nullable', 'string', 'max:500'],
            'file' => ['required_if:source,file', 'nullable', 'file', 'max:'.DokployBundle::MAX_UPLOAD_KB],
            'passphrase' => ['required_if:source,file', 'nullable', 'string', 'min:12', 'max:500'],
            'machine' => ['nullable', 'integer', Rule::exists('machines', 'id')->where('workspace_id', $workspace->id)],
        ], [
            'passphrase.min' => __('Dokploy’s export passphrases are at least 12 characters.'),
        ]);

        if ($data['source'] === 'api') {
            $coolify = $platform === Platform::COOLIFY;
            $url = $coolify ? CoolifyApi::normalise((string) $data['url']) : DokployApi::normalise((string) $data['url']);
            if ($url === null) {
                throw ValidationException::withMessages(['url' => $coolify
                    ? __('Enter the address you open Coolify at, like https://coolify.example.com.')
                    : __('Enter the address you open Dokploy at, like https://dokploy.example.com.')]);
            }
            // It's kept as the import's label, to read it again from.
            if (mb_strlen($url) > 255) {
                throw ValidationException::withMessages(['url' => $coolify
                    ? __('That address is too long. Use the one Coolify opens at, like https://coolify.example.com.')
                    : __('That address is too long. Use the one Dokploy opens at, like https://dokploy.example.com.')]);
            }
            $credentials = ['url' => $url, 'key' => trim((string) $data['api_key'])];
            $label = $url;
        } else {
            /** @var UploadedFile $file */
            $file = $data['file'];
            $contents = (string) file_get_contents($file->getRealPath());
            if (! DokployBundle::looksLikeOne($contents)) {
                throw ValidationException::withMessages(['file' => __('That isn’t a Dokploy export. In Dokploy, open the project and choose Export to get a .dokploy file.')]);
            }
            $credentials = ['bundle' => $contents, 'passphrase' => (string) $data['passphrase']];
            $label = $file->getClientOriginalName();
        }

        // One read at a time: each can be large.
        if (Imports::reading($workspace)) {
            throw ValidationException::withMessages(['source' => __('An import is still being read. Wait for it to finish, then start another.')]);
        }
        $machine = isset($data['machine']) ? $workspace->machines()->whereKey($data['machine'])->first() : null;
        $import = Imports::start($workspace, $request->user(), $machine, $data['source'], $label, $credentials, $platform);
        Activity::record($workspace, 'import.create', $import->label, meta: ['platform' => $platform, 'source' => $import->source]);

        return to_route('workspace.imports.show', [$workspace, $import]);
    }

    public function show(Workspace $workspace, Import $import): Response
    {
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);

        return Inertia::render('workspace/ImportShow', [
            'workspace' => $workspace->toPageProps(),
            'summary' => Imports::present($import),
            'preview' => fn () => Imports::preview($import),
            'moves' => fn () => Imports::moves($import),
            'canCopyData' => DokployData::enabled(),
            'machines' => $workspace->machines()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Machine $machine) => ['id' => $machine->id, 'name' => $machine->name])->values(),
        ]);
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace, Import $import): RedirectResponse
    {
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        $data = $request->validate([
            'machine' => ['nullable', 'integer', Rule::exists('machines', 'id')->where('workspace_id', $workspace->id)],
        ]);
        if ($import->status === Import::READING) {
            throw ValidationException::withMessages(['machine' => __('Wait until it’s read, then change it.')]);
        }
        if (($data['machine'] ?? null) !== $import->machine_id && Imports::inUse($import)) {
            throw ValidationException::withMessages(['machine' => __('It’s still moving. Wait for it to finish, then change it.')]);
        }
        // What's moved is on that machine: the rest has to go there too.
        if ($import->items()->whereNotNull('service')->exists() && ($data['machine'] ?? null) !== $import->machine_id) {
            throw ValidationException::withMessages(['machine' => __('Services have moved to this machine already, so the rest move there too.')]);
        }

        $import->forceFill(['machine_id' => $data['machine'] ?? null])->save();
        $import->load('machine');
        Activity::record($workspace, 'import.update', $import->label, meta: ['machine' => $import->machine?->name]);

        return back();
    }

    /**
     * Reads it again, from the same install or a new export of the same
     * project: what's read isn't kept with what it was read with, so the key,
     * or the file and its passphrase, come again.
     */
    #[Audited]
    public function read(Request $request, Workspace $workspace, Import $import): RedirectResponse
    {
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        $data = $request->validate($import->source === 'api' ? [
            'api_key' => ['required', 'string', 'max:500'],
        ] : [
            'file' => ['required', 'file', 'max:'.DokployBundle::MAX_UPLOAD_KB],
            'passphrase' => ['required', 'string', 'min:12', 'max:500'],
        ], [
            'passphrase.min' => __('Dokploy’s export passphrases are at least 12 characters.'),
        ]);
        if ($import->status === Import::READING || Imports::reading($workspace)) {
            throw ValidationException::withMessages(['import' => __('An import is still being read. Wait for it to finish, then start another.')]);
        }

        if (Imports::inUse($import)) {
            throw ValidationException::withMessages(['import' => __('It’s still moving. Wait for it to finish, then read it again.')]);
        }

        if ($import->source === 'api') {
            $url = ($import->platform === Platform::COOLIFY ? CoolifyApi::normalise($import->label) : DokployApi::normalise($import->label))
                ?? throw ValidationException::withMessages(['import' => __('ServerOS can’t read that address again. Import it again from the Projects page.')]);
            $credentials = ['url' => $url, 'key' => trim((string) $data['api_key'])];
        } else {
            /** @var UploadedFile $file */
            $file = $data['file'];
            $contents = (string) file_get_contents($file->getRealPath());
            if (! DokployBundle::looksLikeOne($contents)) {
                throw ValidationException::withMessages(['file' => __('That isn’t a Dokploy export. In Dokploy, open the project and choose Export to get a .dokploy file.')]);
            }
            $credentials = ['bundle' => $contents, 'passphrase' => (string) $data['passphrase']];
        }
        Imports::readAgain($import, $credentials);
        Activity::record($workspace, 'import.read', $import->label, meta: ['source' => $import->source, 'platform' => $import->platform]);

        return back();
    }

    #[Audited]
    public function move(Request $request, Workspace $workspace, Import $import): RedirectResponse
    {
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        // It deploys onto a machine, which takes what deploying does.
        Gate::authorize('manageMachines', $workspace);
        if ($import->status !== Import::READY) {
            throw ValidationException::withMessages(['import' => __('Wait until it’s read, then move it.')]);
        }
        if (Imports::cleared($import)) {
            throw ValidationException::withMessages(['import' => Imports::clearedMessage()]);
        }
        if ($import->machine === null) {
            throw ValidationException::withMessages(['machine' => __('Choose the machine to move it to first.')]);
        }
        try {
            DokployMove::assertOwnMachine($import, $import->machine);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['machine' => $e->getMessage()]);
        }

        // On the page it's the person's own Compose file going onto their own machine.
        if (! MoveImport::start($import, $request->user(), compose: true)) {
            throw ValidationException::withMessages(['import' => __('It’s already moving. Move it again once that’s done.')]);
        }
        Activity::record($workspace, 'import.move', $import->label, $import->machine);

        return back();
    }

    #[Audited]
    public function copyData(Request $request, Workspace $workspace, Import $import, DokployData $data): RedirectResponse
    {
        abort_unless(DokployData::enabled(), 404);
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        // It runs in containers on the machine, which takes what managing machines does.
        Gate::authorize('manageMachines', $workspace);
        if (! $import->items()->where('state', 'done')->whereNotNull('service')->exists()) {
            throw ValidationException::withMessages(['import' => __('Move the services first, then copy their data.')]);
        }

        try {
            $started = $data->start($import, $request->user());
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['import' => $e->getMessage()]);
        }
        if ($started === 0) {
            // Each database's row says why: skipped, already copying, or what's missing.
            throw ValidationException::withMessages(['import' => __('No copy started. Each database’s row says why.')]);
        }
        Activity::record($workspace, 'import.copy', $import->label, $import->machine, meta: ['databases' => $started]);

        return back();
    }

    #[Audited]
    public function destroy(Workspace $workspace, Import $import): RedirectResponse
    {
        $this->owned($workspace, $import);
        Gate::authorize('manageSettings', $workspace);
        // Its items are what lets go of the old container a copy adopted: deleted, it would stay ServerOS's.
        // Without its machine, there's nothing left to let go of.
        if ($import->items()->where(fn ($q) => $q->whereIn('data_state', DokployData::BUSY)
            ->when($import->machine_id !== null, fn ($q) => $q->orWhereNotNull('data_adopted')))->exists()) {
            throw ValidationException::withMessages(['import' => __('Wait until its data has copied and ServerOS has let go of :platform’s database containers, then discard it.', ['platform' => Platform::name($import->platform)])]);
        }

        $import->delete();
        Activity::record($workspace, 'import.delete', $import->label);

        return to_route('workspace.services.index', $workspace);
    }

    private function owned(Workspace $workspace, Import $import): void
    {
        abort_unless($import->workspace_id === $workspace->id, 404);
    }
}
