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
    public static function url(): string
    {
        return (string) config('serveros.license.url');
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
        return ['url' => self::url(), 'prices' => self::prices()];
    }
}
