<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import Tile from '@/components/workspace/Tile.vue';
import { SolarShieldCheck as ShieldCheck } from '@/lib/solarIcons';
import { timeAgo } from '@/lib/timeAgo';

type Heartbeat = { ok: boolean; last_run: string | null };

type Certificate = {
    status:
        | 'ok'
        | 'expiring'
        | 'expired'
        | 'local'
        | 'cloudflare'
        | 'plain'
        | 'mismatch'
        | 'unreachable';
    host: string;
    expiresAt: string | null;
    daysLeft: number | null;
    issuer: string | null;
    checkedAt: string;
};

export type PanelHealthState = {
    disk: { percent: number | null; low: boolean };
    scheduler: Heartbeat | null;
    worker: Heartbeat | null;
    certificate: Certificate;
    gateway: Certificate | { status: 'pending' } | null;
    tunnel: {
        status: 'connected' | 'down' | 'unknown';
        connections: number | null;
        checkedAt: string;
    } | null;
};

type Tone = 'good' | 'warn' | 'bad' | 'muted';
type Row = { label: string; value: string; detail: string; tone: Tone };

const props = defineProps<{ state: PanelHealthState }>();

const dateFormat = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' });

function certificateRow(cert: Certificate, gateway = false): Row {
    const label = gateway ? trans('Gateway') : trans('Certificate');
    const checked = trans('Checked :time.', { time: timeAgo(cert.checkedAt) });
    const expires = cert.expiresAt
        ? dateFormat.format(new Date(cert.expiresAt))
        : '';
    const issuer = cert.issuer
        ? trans('From :issuer.', { issuer: cert.issuer })
        : '';

    switch (cert.status) {
        case 'ok':
            return {
                label,
                value: trans('Valid until :date', { date: expires }),
                detail: [issuer, checked].filter(Boolean).join(' '),
                tone: 'good',
            };
        case 'expiring':
            return {
                label,
                value: trans('Expires in :days days', {
                    days: String(cert.daysLeft ?? 0),
                }),
                detail: [
                    trans(
                        'On :date. It should renew by itself, so check the web container’s logs if it doesn’t.',
                        { date: expires },
                    ),
                    checked,
                ].join(' '),
                tone: 'warn',
            };
        case 'expired':
            return {
                label,
                value: trans('Expired on :date', { date: expires }),
                detail: [
                    gateway
                        ? trans(
                              'Machines can’t connect until the gateway certificate renews.',
                          )
                        : trans(
                              'Browsers and machines won’t trust the panel until it renews. Check the web container’s logs.',
                          ),
                    checked,
                ].join(' '),
                tone: 'bad',
            };
        case 'mismatch':
            return {
                label,
                value: trans('Answers with a certificate for another name'),
                detail: checked,
                tone: 'bad',
            };
        case 'local':
            return {
                label,
                value: trans('Local certificate'),
                detail: trans(
                    'Caddy issues it on this server and renews it by itself.',
                ),
                tone: 'good',
            };
        case 'cloudflare':
            return {
                label,
                value: trans('Served by Cloudflare'),
                detail: trans(
                    'Cloudflare does HTTPS for the panel and renews its certificate.',
                ),
                tone: 'good',
            };
        case 'plain':
            return {
                label,
                value: trans('No HTTPS'),
                detail: trans('The panel’s address starts with http://.'),
                tone: 'muted',
            };
        default:
            return {
                label,
                value: gateway ? trans('Unreachable') : trans('Unknown'),
                detail: [
                    trans('Couldn’t read the certificate for :host.', {
                        host: cert.host,
                    }),
                    checked,
                ].join(' '),
                tone: gateway ? 'bad' : 'muted',
            };
    }
}

const tunnelRow = computed<Row | null>(() => {
    const tunnel = props.state.tunnel;
    if (!tunnel) {
        return null;
    }
    const label = trans('Cloudflare Tunnel');
    const checked = trans('Checked :time.', {
        time: timeAgo(tunnel.checkedAt),
    });

    switch (tunnel.status) {
        case 'connected':
            return {
                label,
                value: trans('Connected'),
                detail: [
                    trans('cloudflared has :count connections to Cloudflare.', {
                        count: String(tunnel.connections ?? 0),
                    }),
                    checked,
                ].join(' '),
                tone: 'good',
            };
        case 'down':
            return {
                label,
                value: trans('Not connected'),
                detail: [
                    trans(
                        'cloudflared is running but can’t reach Cloudflare, so visitors can’t open the panel. Check its token and the cloudflared container’s logs.',
                    ),
                    checked,
                ].join(' '),
                tone: 'bad',
            };
        default:
            return {
                label,
                value: trans('Unknown'),
                detail: [
                    trans(
                        'The panel couldn’t reach cloudflared’s ready check. Check the cloudflared container is running.',
                    ),
                    checked,
                ].join(' '),
                tone: 'muted',
            };
    }
});

function heartbeatRow(label: string, beat: Heartbeat): Row {
    return {
        label,
        value: beat.ok ? trans('Running') : trans('No recent heartbeat'),
        detail: beat.last_run
            ? trans('Last heartbeat :when.', { when: timeAgo(beat.last_run) })
            : trans('No data yet'),
        tone: beat.ok ? 'good' : 'bad',
    };
}

const rows = computed<Row[]>(() => {
    const { disk, scheduler, worker } = props.state;
    const result = [certificateRow(props.state.certificate)];
    const gateway = props.state.gateway;
    if (gateway?.status === 'pending') {
        result.push({
            label: trans('Gateway'),
            value: trans('Not checked yet'),
            detail: '',
            tone: 'muted',
        });
    } else if (gateway) {
        const row = certificateRow(gateway, true);
        if (gateway.status !== 'unreachable') {
            row.detail = [gateway.host, row.detail].join(' · ');
        }
        result.push(row);
    }
    if (tunnelRow.value) {
        result.push(tunnelRow.value);
    }
    result.push({
        label: trans('Disk'),
        value:
            disk.percent === null
                ? trans('Unknown')
                : trans(':percent% used', { percent: String(disk.percent) }),
        detail: trans('The volume that holds the panel’s storage folder.'),
        tone: disk.percent === null ? 'muted' : disk.low ? 'warn' : 'good',
    });
    if (scheduler) result.push(heartbeatRow(trans('Scheduler'), scheduler));
    if (worker) result.push(heartbeatRow(trans('Queue worker'), worker));
    return result;
});

const dotClass: Record<Tone, string> = {
    good: 'bg-status-live',
    warn: 'bg-status-pending',
    bad: 'bg-status-down',
    muted: 'bg-status-stopped',
};
</script>

<template>
    <Tile
        id="health"
        :title="$t('Panel health')"
        :icon="ShieldCheck"
        guide="/guides/self-hosting#checking-on-your-install"
        :guide-label="$t('What gets checked?')"
    >
        <dl class="flex flex-col gap-3">
            <div
                v-for="row in rows"
                :key="row.label"
                class="flex flex-col gap-1 sm:flex-row sm:gap-4"
            >
                <dt class="w-40 shrink-0 text-[13px]/5 text-(--ds-text-muted)">
                    {{ row.label }}
                </dt>
                <dd class="flex max-w-xl min-w-0 flex-col gap-1 wrap-anywhere">
                    <span
                        class="flex items-center gap-2 text-[13px]/5 font-medium"
                    >
                        <span
                            class="size-2 shrink-0 rounded-full"
                            :class="dotClass[row.tone]"
                            aria-hidden="true"
                        />
                        {{ row.value }}
                    </span>
                    <span
                        v-if="row.detail"
                        class="text-[13px]/5 text-(--ds-text-muted)"
                    >
                        {{ row.detail }}
                    </span>
                </dd>
            </div>
        </dl>
    </Tile>
</template>
