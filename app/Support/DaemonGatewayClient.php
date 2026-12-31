<?php

namespace App\Support;

use App\Models\Machine;
use GuzzleHttp\Exception\ConnectException as GuzzleConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class DaemonGatewayClient
{
    /** @param  array<string, mixed>  $control */
    public function control(Machine $machine, array $control): void
    {
        $base = config('daemon.gateway_internal_url');
        $secret = config('daemon.gateway_secret');
        if (! is_string($base) || $base === '' || ! is_string($secret) || $secret === '' || $machine->uid === null) {
            throw new RuntimeException('Daemon controls are not configured on this panel.');
        }

        try {
            $response = Http::timeout(5)->acceptJson()->withHeaders(['X-Gateway-Secret' => $secret])
                ->post(rtrim($base, '/').'/machines/'.$machine->uid.'/control', ['control' => $control]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('The daemon gateway is unreachable.', previous: $e);
        }
        if (! $response->successful()) {
            throw new RuntimeException($response->status() === 404 ? 'The daemon is offline.' : 'The gateway turned it down ('.$response->status().').');
        }
    }

    /**
     * Asks a machine how a job it was sent before went. A machine that gets a
     * job's id again answers with how that one went, and doesn't look at what
     * the job says to do. In case it has no record of the id, that's reading
     * the logs of a service no machine has, which changes nothing and can't
     * be taken for the job having worked.
     */
    public function ask(Machine $machine, string $id): bool
    {
        $base = config('daemon.gateway_internal_url');
        $secret = config('daemon.gateway_secret');
        if (! is_string($base) || $base === '' || ! is_string($secret) || $secret === '' || $machine->uid === null) {
            throw new RuntimeException('Daemon commands are not configured on this panel.');
        }

        try {
            return Http::timeout(5)->withoutRedirecting()->acceptJson()->withHeaders(['X-Gateway-Secret' => $secret])
                ->post(rtrim($base, '/').'/machines/'.$machine->uid.'/commands', ['id' => $id, 'command' => [
                    'actor' => ['kind' => 'panel', 'name' => 'ServerOS'],
                    'job' => ['type' => 'service_logs', 'service' => 'serveros:how-did-it-go', 'lines' => 1],
                ]])->status() === 202;
        } catch (ConnectionException $e) {
            throw new RuntimeException('The daemon gateway is unreachable.', previous: $e);
        }
    }

    /** @param array<string, mixed> $command */
    public function dispatch(Machine $machine, string $id, array $command): void
    {
        $base = config('daemon.gateway_internal_url');
        $secret = config('daemon.gateway_secret');
        if (! config('daemon.commands_enabled') || ! is_string($base) || $base === '' || ! is_string($secret) || $secret === '') {
            throw new RuntimeException('Daemon commands are not configured on this panel.');
        }
        if ($machine->uid === null) {
            throw new RuntimeException('This machine has no connected daemon.');
        }

        try {
            // Straight to the gateway, one attempt each: a redirect isn't followed (nothing past the gateway should send one), so a
            // failure to connect can only be this request's own, never a later hop's after the gateway read it.
            $client = Http::timeout(5)->withoutRedirecting()->acceptJson()->withHeaders(['X-Gateway-Secret' => $secret]);
            $url = rtrim($base, '/').'/machines/'.$machine->uid;
            $mode = $client->post($url.'/control', [
                'control' => ['type' => 'reconfigure', 'mode' => 'managed'],
            ]);
            if (! $mode->successful()) {
                throw new RuntimeException($mode->status() === 404 ? 'The daemon is offline. Reconnect it before deploying.' : 'The gateway could not enable daemon commands.');
            }

            try {
                $response = $client->post($url.'/commands', ['id' => $id, 'command' => $command]);
            } catch (ConnectionException $e) {
                // Only a failure before the request could go out (name lookup, connecting, TLS handshake, or a timeout
                // while connecting) proves the gateway never got it. After that, a timeout, reset or empty reply may
                // come after the gateway took the job, so it's unconfirmed, not refused.
                if ($e->getPrevious() instanceof GuzzleConnectException) {
                    throw $e;
                }
                throw new DispatchUnconfirmed('The gateway didn’t answer, so it isn’t known yet whether the machine got the job.', previous: $e);
            }
            if ($response->status() !== 202) {
                throw new RuntimeException($response->status() === 404 ? 'The daemon disconnected before the job could be queued.' : 'The gateway could not queue the deploy job.');
            }
        } catch (ConnectionException $e) {
            throw new RuntimeException('The daemon gateway is unreachable.', previous: $e);
        }
    }
}
