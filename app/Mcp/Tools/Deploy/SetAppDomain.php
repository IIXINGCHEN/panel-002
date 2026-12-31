<?php

namespace App\Mcp\Tools\Deploy;

use App\Mcp\McpContext;
use App\Mcp\Present;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Deploys\AppDomainChange;
use App\Support\Deploys\DeployRequest;

final class SetAppDomain extends Tool
{
    public function __construct(
        private readonly Deploys $deploys,
        private readonly AppDomainChange $change,
    ) {}

    public function name(): string
    {
        return 'set_app_domain';
    }

    public function title(): string
    {
        return 'Change an app’s domain';
    }

    public function description(): string
    {
        return 'Moves an app ServerOS deployed from code or a prebuilt image to a new domain, or adds other domains it also answers on, as the dashboard’s “Change domain” on its page does: the same code or image and settings are deployed as a fresh release served at https://<domain> (the machine gets the certificate itself once DNS points there: check with check_domain first and tell the person which record to add). Once it passes its health check it takes over and the old domain stops serving it. '
            .'Check with the person first. move_settings (default true, as in the dashboard) also changes settings that mention the old domain (like APP_URL or PUBLIC_URL) to the new one; get_app lists which settings mention it. '
            .'Apps built from a Git repository or an image deploy their live commit or image again, beside the running container with no downtime on an up-to-date daemon (an older one replaces it in place, a moment of downtime; an app that writes to a volume is stopped first and is down while the new container starts, unless its build settings have overlap on); apps uploaded as a .zip need their uploaded code still on hand. Returns the queued job; follow it with get_job or list_deploys.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine(),
            'app' => Schema::string('The app: the name it was deployed as (like shop), or app:<name>.', maxLength: 300),
            'domain' => Schema::string('The new domain, like shop.example.com.', maxLength: 253),
            'wildcard' => Schema::boolean('Also serve every subdomain one level under it (*.domain), each getting its own certificate the first time it’s visited. Needs a wildcard DNS record (*.domain) pointing at the machine. Left out, the app keeps its current setting.'),
            'others' => Schema::array(Schema::string('A domain, like www.example.com.', maxLength: 253), 'Other domains the app also answers on, beside the main one, each with its own certificate. Send the whole list: an empty list removes them all. Left out, the app keeps the ones it has.', AppDomainChange::MAX_OTHER_DOMAINS),
            'move_settings' => Schema::boolean('Also change settings that mention the old main domain to the new one (default true).'),
            'wait' => Deploys::waitSchema(),
        ], ['machine', 'app', 'domain']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $args = $this->validate($arguments, [
            'machine' => ['required', Deploys::reference()],
            'app' => ['required', Deploys::reference()],
            'domain' => ['required', 'string', 'max:300'],
            'wildcard' => ['sometimes', 'boolean'],
            'others' => ['sometimes', 'array', 'max:'.AppDomainChange::MAX_OTHER_DOMAINS],
            'others.*' => ['string', 'max:300'],
            'move_settings' => ['sometimes', 'boolean'],
            'wait' => Deploys::waitRules(),
        ]);

        $machine = $context->machine($args['machine']);
        $app = Deploys::appName($context, $machine, $args['app']);

        $data = $this->validate(['domain' => DeployRequest::bareDomain($args['domain'])], [
            'domain' => ['required', 'string', 'max:253', 'regex:'.DeployRequest::DOMAIN_PATTERN],
        ], ['domain.regex' => 'Enter a domain like app.example.com.']);

        $last = AppDomainChange::liveDeployOf($machine, $app);
        if ($last === null) {
            throw new ToolError('This service wasn’t deployed from code or an image.');
        }
        $old = array_values((array) ($last->command['job']['domains'] ?? []));
        $this->deploys->requireAvailable($machine);

        $changed = $this->change->job(
            $machine,
            $last,
            $data['domain'],
            array_key_exists('wildcard', $args) ? (bool) $args['wildcard'] : null,
            array_key_exists('others', $args) ? array_values((array) $args['others']) : null,
            (bool) ($args['move_settings'] ?? true),
        );
        $wildcard = DeployRequest::isWildcard($changed['domains']);
        $moved = $changed['moved'];

        $proxy = Deploys::check(fn () => DeployRequest::proxy($machine, $data['domain'], null));
        $record = $this->deploys->deploy($context, $machine, DeployRequest::withProxy($changed['job'], is_string($proxy) ? $proxy : null));
        $record = $context->waitForJob($record, (int) ($args['wait'] ?? 0));

        return [
            'jobId' => $record->id,
            'state' => $record->state,
            'machine' => ['id' => $machine->id, 'name' => $machine->name],
            'app' => $app,
            'domain' => $data['domain'],
            'wildcard' => $wildcard,
            'domains' => $changed['domains'],
            'previousDomains' => $old,
            'url' => "https://{$data['domain']}",
            'movedSettings' => $moved,
            'job' => Present::job($record, 20),
            'deploymentsUrl' => $context->url("/machines/{$machine->id}?job={$record->id}"),
            'next' => 'It deploys as a fresh release and takes over once healthy; HTTPS starts once the domain’s DNS points at '.($machine->ip_address ?: 'the machine').' (check_domain)'.($wildcard ? ', and every subdomain once a *.'.$data['domain'].' record does too: each gets its certificate on its first visit' : '').'. Follow it with get_job (id '.$record->id.').',
        ];
    }
}
