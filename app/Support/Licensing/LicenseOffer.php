<?php

namespace App\Support\Licensing;

use Illuminate\Support\Number;

/**
 * What a self-hosted install is offered when it runs without a ServerOS
 * license: where to buy one and what it costs a year. It all comes from
 * config, so every place that offers a license says the same.
 */
final class LicenseOffer
{
    /** Thirty minutes with the people who build ServerOS, for anyone who'd rather ask first. */
    public const string CALL = 'https://cal.com/serveros/30min';

    /** Where to buy one. `$from` says which place in the panel the link is in, and nothing about who opened it. */
    public static function url(?string $from = null): string
    {
        $url = (string) config('serveros.license.url');

        return $from === null || $url === '' ? $url : $url.(str_contains($url, '?') ? '&' : '?').'from='.$from;
    }

    public static function currency(): string
    {
        return strtoupper((string) config('serveros.license.currency', 'GBP'));
    }

    /** @return list<array{machines: int, price: int, label: string}> */
    public static function prices(): array
    {
        $prices = [];
        foreach ((array) config('serveros.license.prices', []) as $band) {
            $machines = is_array($band) ? (int) ($band['machines'] ?? 0) : 0;
            $price = is_array($band) ? (int) ($band['price'] ?? 0) : 0;
            if ($machines > 0 && $price > 0) {
                $prices[] = ['machines' => $machines, 'price' => $price, 'label' => self::format($price)];
            }
        }
        usort($prices, fn (array $a, array $b) => $a['machines'] <=> $b['machines']);

        return $prices;
    }

    /** The lowest price a year, written out ("£199"), or null when none is set. */
    public static function from(): ?string
    {
        $prices = array_column(self::prices(), 'price');

        return $prices === [] ? null : self::format(min($prices));
    }

    public static function format(int $minor): string
    {
        return (string) Number::currency($minor / 100, in: self::currency(), locale: app()->getLocale(), precision: 0);
    }

    /** @return array{url: string, prices: list<array{machines: int, price: int, label: string}>} */
    public static function props(): array
    {
        return ['url' => self::url('settings'), 'prices' => self::prices()];
    }
}
