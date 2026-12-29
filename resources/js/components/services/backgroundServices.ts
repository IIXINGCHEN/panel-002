import type { WorkspaceService } from '@/components/machines/serviceFilters';
import { statusGroup } from '@/components/machines/serviceFormat';

/**
 * Units that come with the system or with ServerOS, not something a person put there to run.
 * Only names we know: anything else run by systemd may be somebody's own app, so it stays in the list.
 */
const units =
    /^(docker|containerd|podman|multipathd|packagekit|qemu-guest-agent|fail2ban|cron|crond|ssh|sshd|rsyslog|dbus|dbus-broker|polkit|udisks2|upower|accounts-daemon|irqbalance|chronyd?|ntpd?|snapd|unattended-upgrades|networkd-dispatcher|networkmanager|modemmanager|thermald|ufw|firewalld|auditd|cloud-init|cloud-config|cloud-final|certbot|tailscaled|(prometheus-)?node[-_]exporter|do-agent|droplet-agent|google-guest-agent|amazon-ssm-agent|walinuxagent|serverosd|serveros-local-hosts|serveros-tunnel|systemd-.+|getty@.+|serial-getty@.+|user@.+)$/i;

function unitName(service: WorkspaceService): string | null {
    return service.key.startsWith('systemd:')
        ? service.key.slice('systemd:'.length).replace(/\.service$/, '')
        : null;
}

/** One that has failed isn't background any more: it needs seeing. */
export function isBackground(service: WorkspaceService): boolean {
    const unit = unitName(service);

    return (
        unit !== null &&
        units.test(unit) &&
        !service.app &&
        !service.label &&
        statusGroup(service) !== 'problems'
    );
}

/** Two units can share a name (Docker's containerd is reported as docker), so these go by their own. */
export function backgroundName(service: WorkspaceService): string {
    return unitName(service) ?? service.name;
}
