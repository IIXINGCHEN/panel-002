<?php

namespace App\Support\Deploys;

use App\Models\DaemonJob;
use App\Support\DaemonJobQueue;
use App\Support\Updates\PanelPorts;
use Illuminate\Support\Str;

final class DeployFailure
{
    public const DOCKER_PACKAGES = ['docker.io', 'docker-buildx', 'docker-compose-v2'];

    private const LOG_LINES = 60;

    /**
     * @return array{cause: string, fix: string, command?: string, alternative?: string, install?: array{label: string, packages: list<string>}, docker?: bool, settings?: string, cleanup?: bool}|null
     */
    public static function explain(DaemonJob $job): ?array
    {
        if (! in_array($job->state, ['failed', 'timed_out', 'refused'], true) || in_array($job->kind, DaemonJob::CONSOLE_KINDS, true)) {
            return null;
        }

        $error = is_array($job->error) ? $job->error : [];

        if (! in_array($job->kind, ['deploy', 'rollback'], true)) {
            return self::general(
                (is_string($error['message'] ?? null) ? $error['message'] : '')."\n".implode("\n", array_slice(array_values(array_filter($job->log ?? [], 'is_string')), -self::LOG_LINES)),
                $job->state === 'timed_out',
            );
        }

        $spec = (array) ($job->command['job'] ?? []);

        return self::fromError(
            is_string($error['phase'] ?? null) ? $error['phase'] : '',
            is_string($error['message'] ?? null) ? $error['message'] : '',
            [
                ...array_slice(array_values(array_filter($job->log ?? [], 'is_string')), -self::LOG_LINES),
                ...array_values(array_filter(is_array($error['output_tail'] ?? null) ? $error['output_tail'] : [], 'is_string')),
            ],
            $job->state === 'timed_out',
            is_string($spec['build']['method'] ?? null) ? $spec['build']['method'] : null,
            DaemonJobQueue::canDeployBuild($job->machine),
            is_array($spec['health'] ?? null) ? (int) ($spec['health']['expected_status'] ?? 200) : null,
        );
    }

    /**
     * @param  list<string>  $output
     * @return array{cause: string, fix: string, command?: string, alternative?: string, install?: array{label: string, packages: list<string>}, docker?: bool, settings?: string, cleanup?: bool}|null
     */
    public static function fromError(string $phase, string $message, array $output, bool $timedOut = false, ?string $method = null, bool $installsDocker = false, ?int $expected = null): ?array
    {
        $text = $message."\n".implode("\n", $output);
        $has = fn (string $pattern): bool => preg_match($pattern, $text) === 1;

        if ($phase === PanelPorts::PHASE) {
            return [
                'cause' => 'This server couldn’t be set up to share ports 80 and 443 between your ServerOS panel and your apps, so nothing was deployed.',
                'fix' => 'Try again. If it keeps failing, deploy the app without an address and give it one later from its page.',
            ];
        }
        if ($phase === 'docker' && $has('/Docker is installed but isn[\'’]t running/i')) {
            return [
                'cause' => 'Docker is installed on this machine but isn’t running, so nothing could be built or started.',
                'fix' => 'Start it on the machine as root, then deploy again:',
                'command' => 'systemctl enable --now docker',
            ];
        }
        if ($has('/Failed to find executable docker|docker: (command )?not found|docker is not installed|Docker isn[\'’]t installed on this machine/i')) {
            return $installsDocker ? [
                'cause' => 'Docker isn’t installed on this machine, and every deploy needs it.',
                'fix' => 'Install it here (it takes a few minutes), then deploy again.',
                'docker' => true,
            ] : [
                'cause' => 'Docker isn’t installed on this machine, and every deploy needs it.',
                'fix' => 'Install it here and ServerOS retries the deploy, or run this on the machine as root, then retry:',
                'command' => 'curl -fsSL https://get.docker.com | sh',
                'install' => ['label' => 'Install Docker', 'packages' => self::DOCKER_PACKAGES],
            ];
        }
        if ($has("/buildx component is missing|docker: 'compose' is not a docker command|unknown command: docker compose|Docker Compose isn['’]t installed|needs Docker's buildx plugin/i")) {
            return [
                'cause' => 'Docker is installed, but without its build and Compose plugins (Ubuntu’s docker.io leaves them out).',
                'fix' => 'Run this on the machine as root, then retry:',
                'command' => 'apt-get install -y docker-buildx docker-compose-v2',
                'alternative' => 'With Docker’s own packages instead: apt-get install -y docker-buildx-plugin docker-compose-plugin',
                'install' => ['label' => 'Install the plugins', 'packages' => ['docker-buildx', 'docker-compose-v2']],
            ];
        }

        if ($phase === 'dump' || $phase === 'snapshot') {
            if ($has('/is not running|No such container/i')) {
                return [
                    'cause' => 'The snapshot before deploying couldn’t be taken: the app’s container isn’t running, so its data can’t be copied. Nothing was deployed.',
                    'fix' => 'Start the service and deploy again, or turn off “Snapshot data before each deploy” on the app’s page.',
                ];
            }
            if ($has('/no space left on device/i')) {
                return [
                    'cause' => 'The machine ran out of disk space taking the snapshot before deploying. Nothing was deployed.',
                    'fix' => 'Free some space (old Docker images are often the biggest: “docker system prune”), or turn off “Snapshot data before each deploy” on the app’s page.',
                    'command' => 'docker system prune',
                ];
            }

            return null;
        }

        if ($phase === 'disk' || $has('/no space left on device|disk (is )?full|not enough (free )?space/i')) {
            return [
                'cause' => $phase === 'disk' ? 'The machine has too little free disk space to build, so the deploy stopped before starting.' : 'The machine ran out of disk space during the deploy.',
                'fix' => 'Free some space, then retry. Old Docker images and build cache are often the biggest: clean them up on the machine’s page, or run',
                'command' => 'docker system prune',
                'cleanup' => true,
            ];
        }

        if ($phase === 'release' || $has('/release command (failed|exited|timed out)/i')) {
            return [
                'cause' => 'The release command failed, so the new version was never started. The live one, if any, keeps serving.',
                'fix' => 'The lines above show what it printed. Fix it (or what it runs, like a migration), or change the release command in the app’s build settings, then deploy again.',
                'settings' => 'release_command',
            ];
        }

        if ($method === BuildSettings::RAILPACK && $has('/could not (determine|detect) how to build|couldn[\'’]t tell how to (build|start)|no provider (matched|found|detected)|failed to (generate|create) (a )?build plan|unable to (determine|detect)|no start command|could not find a start command/i')) {
            return [
                'cause' => 'Railpack couldn’t tell how to build or start this app: it found no language it knows, or nothing to run.',
                'fix' => 'Set a start command in the app’s build settings (like npm start or python main.py), or add a Dockerfile to the repository and build with that.',
                'settings' => 'start_command',
            ];
        }
        if ($method === BuildSettings::IMAGE || $phase === 'pull') {
            if ($has('/unauthorized|authentication required|denied: |incorrect username or password|failed to authorize|wouldn[\'’]t let this machine pull/i')) {
                return [
                    'cause' => 'The registry turned down the login for this image, so it couldn’t be pulled.',
                    'fix' => 'Check the login for its registry in Settings › General › Container registries (a token needs permission to read packages), then deploy again.',
                ];
            }
            if ($has('/pull access denied|manifest unknown|manifest for \S+ not found|not found|repository does not exist|invalid reference format|isn[\'’]t in its registry/i')) {
                return [
                    'cause' => 'The image couldn’t be pulled: its name or tag is wrong, or it’s private.',
                    'fix' => 'Check the image in the app’s build settings. For a private one, add a login for its registry in Settings › General › Container registries, then deploy again.',
                    'settings' => 'image',
                ];
            }
        }
        if ($has('/JavaScript heap out of memory|Cannot allocate memory|\bENOMEM\b|exit code:? 137|exited 137|\bOOMKilled\b|^\s*Killed\s*$/im')) {
            return [
                'cause' => 'The build ran out of memory, so Linux stopped it.',
                'fix' => 'Add swap or move to a machine with more memory. For Node builds, setting NODE_OPTIONS=--max-old-space-size to a bit under the machine’s memory can help.',
            ];
        }

        if ($phase === 'fetch' && $has('/Permission denied|could not read Username|Repository not found|Authentication failed/i')) {
            return [
                'cause' => 'The repository couldn’t be read: it’s private, or the address is wrong.',
                'fix' => 'If it’s private, connect GitHub in Settings → General and give the ServerOS app access to this repository, then deploy again. Otherwise check the address opens in a private browser window.',
            ];
        }
        if ($has('/Could not resolve host|Temporary failure in name resolution|getaddrinfo (EAI_AGAIN|ENOTFOUND)|Network is unreachable|i\/o timeout|TLS handshake timeout/i')) {
            return [
                'cause' => 'The machine couldn’t reach the internet to download what the build needs.',
                'fix' => 'Check the machine’s DNS and outbound network (try “curl -I https://github.com” on it), then retry.',
            ];
        }

        if ($has('/toomanyrequests|You have reached your (unauthenticated )?pull rate limit/i')) {
            return [
                'cause' => 'Docker Hub refused to send the image: this machine hit its download limit.',
                'fix' => 'Wait a few hours and retry, or add a Docker Hub login in Settings → General → Container registries for a higher limit.',
            ];
        }
        if ($phase === 'build' && $has('/unauthorized: incorrect username or password|unauthorized: authentication required|error from registry: (unauthorized|denied)|failed to fetch oauth token|failed to authorize: /i')) {
            return [
                'cause' => 'A registry turned down the login for an image the deploy needs.',
                'fix' => 'Check the login for that registry in Settings → General → Container registries (a token needs permission to read packages), then retry.',
            ];
        }
        if ($has('/pull access denied|manifest unknown|manifest for \S+ not found|repository does not exist or may require|denied: requested access to the resource is denied/i')) {
            return [
                'cause' => 'An image the deploy needs couldn’t be downloaded: the name or tag is wrong, or the image is private.',
                'fix' => 'If it’s private, add a login for its registry (Docker Hub, ghcr.io or your own) in Settings → General → Container registries, then retry. Otherwise check the FROM lines in the Dockerfile (or the images in the Compose file) exist with that tag.',
            ];
        }

        if ($phase === 'proxy' && $has('/will not stop it|address already in use/i')) {
            return [
                'cause' => 'Ports 80 and 443 are already in use. ServerOS did not stop that program, and did not start its own reverse proxy.',
                'fix' => 'Choose None as the reverse proxy and point your tunnel or proxy at the app’s port, or free ports 80 and 443 and deploy again.',
                'command' => 'ss -ltnp',
            ];
        }
        if ($has('/port is already allocated|address already in use|EADDRINUSE/i')) {
            return [
                'cause' => 'The port the app needs is already taken by something else on this machine.',
                'fix' => 'Pick another port for the app, or stop what’s using it. “ss -ltnp” on the machine shows what’s listening where.',
                'command' => 'ss -ltnp',
            ];
        }
        if ($has('/failed to bind host port .*cannot assign requested address/i')) {
            return [
                'cause' => 'The app was set to listen on an address this machine doesn’t have (Docker’s network is set up differently here).',
                'fix' => 'Deploy it again from the one-click app: ServerOS now finds the right address for each machine.',
            ];
        }

        if ($phase === 'proxy' && $has('/\b(nginx|apache2|traefik) is not running and would not start/i')) {
            $unit = $has('/\bnginx is not running/i') ? 'nginx' : ($has('/\bapache2 is not running/i') ? 'apache2' : 'traefik');
            $name = ['nginx' => 'nginx', 'apache2' => 'Apache', 'traefik' => 'Traefik'][$unit];

            return [
                'cause' => "The app is running, but {$name} (the web server that gives it HTTPS) isn’t, so its domain couldn’t be switched on.",
                'fix' => "Start {$name} on the machine and retry. If it won’t start, something else is probably using port 80 or 443 (“ss -ltnp” shows what), or “journalctl -u {$unit}” says why.",
                'command' => "systemctl enable --now {$unit}",
            ];
        }
        if ($phase === 'proxy' && $has('/localhost:2019.*connection refused|is not running and would not start/i')) {
            return [
                'cause' => 'The app is running, but Caddy (the web server that gives it HTTPS) isn’t, so its domain couldn’t be switched on.',
                'fix' => 'Start Caddy on the machine and retry. If it won’t start, something else is probably using port 80 or 443 (“ss -ltnp” shows what), or “journalctl -u caddy” says why.',
                'command' => 'systemctl enable --now caddy',
            ];
        }

        // What a build prints only explains a failure in the build: once it
        // has been checked or served, earlier build lines are history.
        if (! in_array($phase, ['health', 'verify', 'proxy', 'release'], true)) {
            if ($has('/Missing script: "?build"?/i')) {
                return [
                    'cause' => 'The build runs “npm run build”, but package.json has no build script.',
                    'fix' => 'Add a "build" script to package.json, or remove the build step from the Dockerfile, then push and redeploy.',
                ];
            }
            if ($has('/can only install packages when your package\.json and package-lock\.json.* are in sync|npm ci.* can only install with an existing package-lock/is')) {
                return [
                    'cause' => 'package-lock.json is missing or doesn’t match package.json, so “npm ci” won’t install.',
                    'fix' => 'Run “npm install” locally, commit the updated package-lock.json, push and redeploy.',
                ];
            }
            if ($has('/The engine "node" is incompatible|Unsupported engine|requires Node\.js|Node\.js version .* is required/i')) {
                return [
                    'cause' => 'The project needs a different version of Node.js than the build used.',
                    'fix' => 'Change the Node version in the Dockerfile’s FROM line (for example node:22-alpine) to one the project supports.',
                ];
            }
            if ($has('/requires php [^\n]*your php version|Root composer\.json requires php/i')) {
                return [
                    'cause' => 'The project needs a different version of PHP than the build used.',
                    'fix' => 'Change the PHP version in the Dockerfile’s FROM line to the one composer.json asks for.',
                ];
            }
            if ($has('/Your requirements could not be resolved|Your lock file does not contain a compatible set of packages/i')) {
                return [
                    'cause' => 'Composer couldn’t install the PHP packages: composer.lock doesn’t fit this PHP version or its extensions.',
                    'fix' => 'The lines above say which package and why. Usually it’s a missing PHP extension to add in the Dockerfile, or a lock file to update with “composer update” locally.',
                ];
            }
            if ($has('/No matching distribution found for|Could not find a version that satisfies the requirement/i')) {
                return [
                    'cause' => 'pip couldn’t find a Python package the project needs, at that version.',
                    'fix' => 'Check requirements.txt: the version may not exist, or may need a newer Python in the Dockerfile.',
                ];
            }
            if ($has('/failed to compute cache key|COPY failed|failed to calculate checksum of ref .*not found/i')) {
                return [
                    'cause' => 'The Dockerfile copies a file that isn’t in the repository.',
                    'fix' => 'It’s often ignored by .gitignore or .dockerignore, or only exists on your computer. Commit it, or change the COPY line, then push and redeploy.',
                ];
            }
        }

        $variable = self::missingVariable($text);
        if ($variable !== null) {
            return [
                'cause' => $variable !== '' ? "The app needs the environment variable {$variable}, and it isn’t set." : 'The app needs an environment variable that isn’t set.',
                'fix' => 'Add it to the app’s environment variables, then deploy again.',
            ];
        }

        if ($phase === 'health') {
            if ($has('/(?:not|nothing is) accepting connections|Connection refused/i')) {
                return [
                    'cause' => 'The app started, but nothing answered on its port, so the new version was never switched in. The old one, if any, is still running.',
                    'fix' => 'Make the app listen on 0.0.0.0 (not localhost or 127.0.0.1) and on the port set for it (the PORT setting), or change the port in the app’s build settings. Its logs show whether it crashed on start.',
                    'settings' => 'port',
                ];
            }
            if ($has('/(?:returned|answered) HTTP 5\d\d/i')) {
                return [
                    'cause' => 'The app started but answers with an error, so the new version was never switched in. The old one, if any, is still running.',
                    'fix' => 'The app’s logs say why. Usually it’s a missing environment variable, or a database it can’t reach.',
                ];
            }
            if (preg_match('/(?:returned|answered) HTTP ([1-4]\d\d)/i', $text, $status) === 1) {
                return [
                    'cause' => "The app answers its health check with HTTP {$status[1]}".($expected !== null && $expected > 0 ? ", not the {$expected} it was set to expect" : '').', so the new version was never switched in. The old one, if any, is still running.',
                    'fix' => 'Change the health check path to one the app answers, or let it pass on any answer, in the app’s build settings.',
                    'settings' => 'health',
                ];
            }
            if ($has('/timed out|timeout|deadline exceeded|no answer/i')) {
                return [
                    'cause' => 'The app didn’t answer its health check in time, so the new version was never switched in. The old one, if any, is still running.',
                    'fix' => 'If it’s slow to start, give it a longer start period in the app’s build settings. Its logs show whether it crashed on start or listens on another port.',
                    'settings' => 'health',
                ];
            }

            return [
                'cause' => 'The new version never answered its health check, so it was never switched in. The old one, if any, is still running.',
                'fix' => 'Check the app listens on 0.0.0.0 on its port, answers the health check path, and starts within about a minute. Its logs show what it did.',
            ];
        }

        if ($timedOut || $phase === 'timeout' || $has('/ timed out$/m')) {
            return [
                'cause' => 'The deploy took too long and was stopped.',
                'fix' => 'Builds that download a lot or compile from source can be slow on small machines. Retry once (later builds reuse what was downloaded), or slim the build down.',
            ];
        }

        return null;
    }

    /**
     * @return array{cause: string, fix: string, command?: string}|null
     */
    public static function general(string $text, bool $timedOut = false): ?array
    {
        $has = fn (string $pattern): bool => preg_match($pattern, $text) === 1;

        return match (true) {
            $has('/no space left on device/i') => [
                'cause' => 'The machine ran out of disk space.',
                'fix' => 'Free some space, then retry. Old Docker images and build cache are often the biggest:',
                'command' => 'docker system prune',
            ],
            $has('/Cannot allocate memory|\bENOMEM\b|\bOOMKilled\b|^\s*Killed\s*$/im') => [
                'cause' => 'The machine ran out of memory, so Linux stopped it.',
                'fix' => 'Stop something else on the machine, add swap, or move to a machine with more memory, then retry.',
            ],
            $has('/Could not get lock|Unable to acquire the dpkg frontend lock|dpkg was interrupted/i') => [
                'cause' => 'Another install or update is already running on the machine, so the package manager is locked.',
                'fix' => 'Wait a few minutes and retry. If it stays locked, an earlier install was cut off; this on the machine as root repairs it:',
                'command' => 'dpkg --configure -a',
            ],
            $has('/Unable to locate package|has no installation candidate/i') => [
                'cause' => 'The machine’s package list doesn’t have that package.',
                'fix' => 'Check the name is right for this version of Linux, or refresh the list on the machine and retry:',
                'command' => 'apt-get update',
            ],
            $has('/port is already allocated|address already in use|EADDRINUSE/i') => [
                'cause' => 'The port is already taken by something else on this machine.',
                'fix' => 'Pick another port, or stop what’s using it. This shows what’s listening where:',
                'command' => 'ss -ltnp',
            ],
            $has('/Could not resolve host|Temporary failure in name resolution|getaddrinfo (EAI_AGAIN|ENOTFOUND)|Network is unreachable|i\/o timeout|TLS handshake timeout/i') => [
                'cause' => 'The machine couldn’t reach the internet.',
                'fix' => 'Check the machine’s DNS and outbound network (try “curl -I https://github.com” on it), then retry.',
            ],
            $timedOut => [
                'cause' => 'It took too long and was stopped.',
                'fix' => 'The machine may be busy or slow to answer. Retry once; if it happens again, check the machine’s load on its page.',
            ],
            default => null,
        };
    }

    /** @param  array<mixed>  $lines */
    public static function keyLine(array $lines): ?string
    {
        $clean = array_values(array_filter(
            array_map(fn ($line) => is_string($line) ? trim((string) preg_replace('/\x1b\[[0-9;]*[A-Za-z]/', '', $line)) : '', $lines),
            fn (string $line) => $line !== '' && preg_match('/^(W: |warning\b)/i', $line) !== 1,
        ));
        $telling = array_values(array_filter($clean, fn (string $line) => preg_match('/^E: |\b(error|errors|fail|failed|failure|fatal|denied|not found|unable|cannot|can[\'’]t|couldn[\'’]?t|invalid|refused|no such|missing|timed out|killed)\b/i', $line) === 1));
        $line = $telling !== [] ? end($telling) : end($clean);

        return $line === false ? null : Str::limit($line, 300);
    }

    private static function missingVariable(string $text): ?string
    {
        if (str_contains($text, 'No application encryption key has been specified')) {
            return 'APP_KEY';
        }
        $patterns = [
            '/Missing (?:required )?environment variables?:?\s*["\'`]?([A-Z][A-Z0-9_]{2,})/i',
            '/environment variable\s+["\'`]?([A-Z][A-Z0-9_]{2,})["\'`]?\s+(?:is\s+)?(?:not set|missing|required|undefined)/i',
            '/KeyError: [\'"]([A-Z][A-Z0-9_]{2,})[\'"]/',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $match) === 1) {
                return $match[1];
            }
        }

        return null;
    }
}
