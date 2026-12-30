<?php

namespace App\Mcp\Tools\Import;

use App\Enums\WorkspacePermission;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\Import;
use App\Support\Imports\Dokploy\DokployApi;
use App\Support\Imports\Imports;
use App\Support\Imports\Platform;

final class ImportFromDokploy extends Tool
{
    public function name(): string
    {
        return 'import_from_dokploy';
    }

    public function title(): string
    {
        return 'Import from Dokploy';
    }

    public function description(): string
    {
        return 'Reads a Dokploy install through its API, as Import from Dokploy on the Projects page does: every project, environment and service, with their domains, env and mounts. It only reads: nothing in Dokploy or on any machine changes, and nothing moves yet. Needs Dokploy’s address and an API key an owner or admin made in Dokploy (Settings, Profile, API keys); the key isn’t kept once it’s read. To read an import again after changing something in Dokploy, give its id as import with a key: what it read stays until the new read is in. Reading runs in the background: follow it with get_import, which shows what each service would become in ServerOS and what it needs first.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'url' => Schema::string('The address Dokploy opens at, like https://dokploy.example.com. Not needed with import.', maxLength: 500),
            'api_key' => Schema::string('A Dokploy API key.', maxLength: 500),
            'machine' => Schema::machine('The machine the services would move to: its id or name. Leave it out to choose later.'),
            'import' => Schema::integer('An import read from Dokploy’s address before, to read again from the same address. Not with url or machine.', minimum: 1),
        ], ['api_key']);
    }

    /** It calls the Dokploy address it's given. */
    public function openWorld(): bool
    {
        return true;
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function permission(): WorkspacePermission
    {
        return WorkspacePermission::ManageSettings;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'url' => ['required_without:import', 'nullable', 'string', 'max:500'],
            'api_key' => ['required', 'string', 'max:500'],
            'machine' => ['sometimes', 'nullable'],
            'import' => ['sometimes', 'integer', 'min:1', 'prohibits:url,machine'],
        ]);
        if (isset($data['import'])) {
            return $this->readAgain($context, (int) $data['import'], trim($data['api_key']));
        }
        $url = DokployApi::normalise($data['url']);
        if ($url === null) {
            throw new ToolError('That isn’t an address ServerOS can read. Give the one Dokploy opens at, like https://dokploy.example.com.');
        }
        if (mb_strlen($url) > 255) {
            throw new ToolError('That address is too long. Give the one Dokploy opens at, like https://dokploy.example.com.');
        }
        $machine = filled($data['machine'] ?? null) ? $context->machine($data['machine']) : null;

        if (Imports::reading($context->workspace)) {
            throw new ToolError('An import is still being read. Wait for it to finish (get_import), then start another.');
        }
        $import = Imports::start($context->workspace, $context->user, $machine, 'api', $url, ['url' => $url, 'key' => trim($data['api_key'])]);
        $context->record('import.create', $import->label, null, ['platform' => 'dokploy', 'source' => 'api']);

        return [
            'import' => Imports::present($import),
            'url' => $context->url("/imports/{$import->id}"),
            'note' => 'Reading runs in the background, usually for a few seconds. Call get_import with this id for what would move.',
        ];
    }

    /** @return array<string, mixed> */
    private function readAgain(McpContext $context, int $id, string $key): array
    {
        $import = Import::query()->where('workspace_id', $context->workspace->id)->whereKey($id)->first();
        if ($import === null) {
            throw new ToolError("No import #{$id} in this workspace. get_import lists recent ones.");
        }
        if ($import->source !== 'api') {
            throw new ToolError('That import was read from an export file, so it reads again from a new export, on the import page.');
        }
        if ($import->platform !== Platform::DOKPLOY) {
            throw new ToolError('That import is from '.Platform::name($import->platform).', so it reads again on the import page.');
        }
        if ($import->status === Import::READING || Imports::reading($context->workspace)) {
            throw new ToolError('An import is still being read. Wait for it to finish (get_import), then read it again.');
        }
        if (Imports::inUse($import)) {
            throw new ToolError('That import is still moving. Follow it with get_import, then read it again once that’s done.');
        }
        $url = DokployApi::normalise($import->label) ?? throw new ToolError('ServerOS can’t read that address again. Import it again with import_from_dokploy and its address.');
        $import = Imports::readAgain($import, ['url' => $url, 'key' => $key]);
        $context->record('import.read', $import->label, null, ['source' => 'api']);

        return [
            'import' => Imports::present($import),
            'url' => $context->url("/imports/{$import->id}"),
            'note' => 'Reading runs in the background. What it read before stays until the new read is in; if the new read fails, import.error says why. Call get_import with this id.',
        ];
    }
}
