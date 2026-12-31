<?php

namespace App\Support\Explore;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

/**
 * SQL put together from what the sources declare: their columns, their
 * figures and the numbers of a time window. Nothing anyone typed is ever in
 * it: a filter's value is always bound, and its field has to be one of the
 * source's own.
 */
final readonly class Sql implements Expression
{
    public function __construct(private string $sql) {}

    public function getValue(Grammar $grammar): string
    {
        return $this->sql;
    }
}
