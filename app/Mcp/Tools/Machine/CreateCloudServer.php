<?php

namespace App\Mcp\Tools\Machine;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Extensions\Extensions;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\Servers\CloudServers;
use App\Support\Integrations\Servers\NewServer;
use App\Support\Integrations\Servers\ServerOperations;
use App\Support\Tags\Tags;
use Illuminate\Validation\ValidationException;

final class CreateCloudServer extends Tool
{
    public function __construct(
        private readonly ServerOperations $operations,
        private readonly Extensions $extensions,
    ) {}

    public function name(): string
    {
        return 'create_cloud_server';
    }

    public function title(): string
    {
        return 'Make a cloud server';
    }

    public function callTitle(array $arguments): string
    {
        return is_string($arguments['name'] ?? null) ? "Make the cloud server {$arguments['name']}" : $this->title();
    }

    public function description(): string
    {
        return 'Makes a server in a connected cloud account and connects it to this workspace as a machine. The provider bills the account’s owner for it until it’s deleted (delete_cloud_server), so say what it costs and get the person’s go-ahead first. Pick account from list_cloud_accounts, and location, type, image and sshKeys (ids) from get_cloud_account_options. '
            .'It starts with Docker and ServerOS installed. Tags (names that aren’t tags yet are made) and policy (from list_machine_policies) apply as it joins. setup runs one of list_setup_profiles as root after the ServerOS install, with its values: they’re sent to the server and never kept here. '
            .'Refused when the workspace has reached its machine limit. Returns the operation: follow it with get_cloud_server_operation until its state is done or failed. Done means the machine has joined; a setup profile may still be running on it.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'account' => GetCloudAccountOptions::accountSchema(),
            'name' => Schema::string('The server’s name and hostname: letters, numbers and dashes, like web-3.', maxLength: 63),
            'location' => Schema::string('A location’s id, like fsn1.', maxLength: 40),
            'type' => Schema::string('A type’s id, like cx22. It has to be one that can be made in the location.', maxLength: 40),
            'image' => Schema::string('An image’s id, like ubuntu-24.04, with the type’s architecture.', maxLength: 80),
            'sshKeys' => Schema::array(Schema::string('An SSH key’s id.', maxLength: 200), 'SSH keys kept at the provider to let in.', 20),
            'tags' => Schema::array(Schema::string('A tag: its id or name.', maxLength: 100), 'Tags to put on the machine as it joins.', 30),
            'policy' => Schema::string('The machine policy it follows: an id or name from list_machine_policies, or "default". Leave it out to follow the first policy whose rules match it, else the workspace’s default.', maxLength: 60),
            'setup' => [
                ...Schema::object([
                    'profile' => Schema::string('The profile’s key.', maxLength: 40),
                    'values' => ['type' => 'object', 'description' => 'The profile’s fields, by name. Kept out of logs.', 'additionalProperties' => ['type' => 'string']],
                ], ['profile']),
                'description' => 'A setup profile from list_setup_profiles to run after the ServerOS install.',
            ],
        ], ['account', 'name', 'location', 'type', 'image']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function openWorld(): bool
    {
        return true;
    }

    public function handle(McpContext $context, #[\SensitiveParameter] array $arguments): array
    {
        $data = $this->validate(ServerWork::trimmed($arguments, 'name'), [
            'account' => ['required', ServerWork::reference()],
            'name' => ['required', 'string', 'max:63', 'regex:'.NewServer::NAME],
            'location' => ['required', 'string', 'max:40'],
            'type' => ['required', 'string', 'max:40'],
            'image' => ['required', 'string', 'max:80'],
            'sshKeys' => ['sometimes', 'array', 'list', 'max:20'],
            'sshKeys.*' => ['string', 'max:200'],
            'tags' => ['sometimes', 'array', 'list', 'max:30'],
            'policy' => ['sometimes', 'nullable'],
            'setup' => ['sometimes', 'nullable', 'array:profile,values', 'required_array_keys:profile'],
            'setup.profile' => ['string', 'max:40'],
            'setup.values' => ['sometimes', 'array'],
        ], ['name.regex' => 'The name takes letters, numbers and dashes, like web-3.']);
        ServerWork::throttle($context, 'cloud-server', 10);

        $account = CloudAccounts::find($context, $data['account']);
        $manager = CloudServers::manager($account) ?? throw new ToolError('This account can’t make servers.');
        $setup = isset($data['setup']) ? $this->setup($data['setup']) : null;
        $policy = filled($data['policy'] ?? null) ? MachinePolicyRefs::find($context, $data['policy']) : null;
        $name = strtolower($data['name']);
        $keys = array_values($data['sshKeys'] ?? []);

        try {
            $plans = $manager->plans($account);
            $refusals = $plans->refusals($data['location'], $data['type'], $data['image'], $keys);
            if ($refusals !== []) {
                throw ValidationException::withMessages($refusals);
            }
            $tags = Tags::resolve($context->workspace, $data['tags'] ?? [], create: true);
            $operation = $this->operations->create(
                $account,
                $context->user,
                new NewServer(name: $name, location: $data['location'], type: $data['type'], image: $data['image'], keys: $keys),
                $setup,
                $policy,
                array_values($tags->all()),
            );
        } catch (IntegrationFailed $e) {
            throw new ToolError($e->getMessage());
        }

        $context->record('machine.server_create', $name, meta: array_filter([
            'provider' => $account->provider()->name(),
            'account' => $account->label,
            'type' => $plans->type($data['type'])?->label,
            'location' => $plans->location($data['location'])?->city,
            'setup' => $data['setup']['profile'] ?? null,
        ]));

        return [
            ...CloudServerView::operation($operation),
            'next' => 'Call get_cloud_server_operation with this operation’s id until its state is done or failed.',
        ];
    }

    /** @param  array{profile: string, values?: array<array-key, mixed>}  $setup */
    private function setup(#[\SensitiveParameter] array $setup): string
    {
        $profile = $this->extensions->setupProfiles()[$setup['profile']]
            ?? throw new ToolError("There’s no setup profile “{$setup['profile']}” here. list_setup_profiles shows them.");

        return $profile->script($setup['values'] ?? []);
    }
}
