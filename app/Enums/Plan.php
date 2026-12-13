<?php

namespace App\Enums;

use App\Models\Workspace;
use App\Support\Extensions\Prices;

enum Plan: string
{
    case Essential = 'starter';
    case Pro = 'pro';
    case Business = 'business';

    public function label(): string
    {
        return match ($this) {
            self::Essential => 'Essential',
            self::Pro => 'Pro',
            self::Business => 'Scale',
        };
    }

    public function machineLimit(): int
    {
        return match ($this) {
            self::Essential => 2,
            self::Pro => 10,
            self::Business => 25,
        };
    }

    public function mcpCallLimit(): int
    {
        return match ($this) {
            self::Essential => 500,
            self::Pro => 2500,
            self::Business => 10000,
        };
    }

    public function hasStaffRoles(): bool
    {
        return true;
    }

    public function hasCustomRoles(): bool
    {
        return true;
    }

    public function hasSso(): bool
    {
        return true;
    }

    public function hasScim(): bool
    {
        return true;
    }

    public function hasCustomDomains(): bool
    {
        return $this === self::Business;
    }

    public function hasOwnLogStorage(): bool
    {
        return $this === self::Business;
    }

    public function hasFleetStatusPage(): bool
    {
        return $this === self::Business;
    }

    public function logRetentionDays(): int
    {
        return match ($this) {
            self::Essential => 3,
            self::Pro => 14,
            self::Business => 30,
        };
    }

    public function logLinesPerDay(): int
    {
        return match ($this) {
            self::Essential => 200_000,
            self::Pro => 1_000_000,
            self::Business => 2_000_000,
        };
    }

    public function statusSubscriberLimit(): int
    {
        return match ($this) {
            self::Essential => 100,
            self::Pro => 1_000,
            self::Business => 10_000,
        };
    }

    public function activityRetentionDays(): int
    {
        // The record auditors ask for is a year, on every plan.
        return 365;
    }

    public function monitorLimit(): int
    {
        return match ($this) {
            self::Essential => 10,
            self::Pro => 50,
            self::Business => 250,
        };
    }

    public function minMonitorInterval(): int
    {
        return match ($this) {
            self::Essential => 180,
            self::Pro => 60,
            self::Business => 30,
        };
    }

    public function summary(): string
    {
        return self::translated(match ($this) {
            self::Essential => 'For individual developers.',
            self::Pro => 'For developers and small teams.',
            self::Business => 'For agencies and MSPs.',
        });
    }

    private static function translated(string $text): string
    {
        $line = __($text);

        return is_string($line) ? $line : $text;
    }

    /** @return list<string> */
    public function features(): array
    {
        return array_map(self::translated(...), match ($this) {
            self::Essential => [
                'Import existing servers',
                'Unlimited apps and sites',
                'Deployments and backups',
                'Monitoring and alerts',
                'Single sign-on, SCIM and custom roles',
            ],
            self::Pro => [
                'Everything in Essential',
                'Workflows',
                'Server and coding agents',
                'Status pages for each machine',
            ],
            self::Business => [
                'Everything in Pro',
                'One status page for every machine',
                'Logs in your own database',
                'SLA',
            ],
        });
    }

    /** @return array{value: string, label: string, summary: string, monthlyPrice: int|null, annualPrice: int|null, machineLimit: int, mcpCallLimit: int, monitorLimit: int, minMonitorInterval: int, logRetentionDays: int, logLinesPerDay: int, activityRetentionDays: int, features: list<string>} */
    public function toPageProps(Currency $currency = Currency::GBP, ?Workspace $workspace = null): array
    {
        $prices = app(Prices::class);

        return [
            'value' => $this->value,
            'label' => $this->label(),
            'summary' => $this->summary(),
            'monthlyPrice' => $prices->plan($this, BillingInterval::Monthly, $currency, $workspace),
            'annualPrice' => $prices->plan($this, BillingInterval::Annual, $currency, $workspace),
            'machineLimit' => $this->machineLimit(),
            'mcpCallLimit' => $this->mcpCallLimit(),
            'monitorLimit' => $this->monitorLimit(),
            'minMonitorInterval' => $this->minMonitorInterval(),
            'logRetentionDays' => $this->logRetentionDays(),
            'logLinesPerDay' => $this->logLinesPerDay(),
            'activityRetentionDays' => $this->activityRetentionDays(),
            'features' => $this->features(),
        ];
    }
}
