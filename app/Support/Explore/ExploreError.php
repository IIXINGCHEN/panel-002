<?php

namespace App\Support\Explore;

use RuntimeException;

/** Something wrong with a query, in words for whoever wrote it. */
final class ExploreError extends RuntimeException
{
    /** @param  int|null  $at  how far into the text it went wrong, when it was written as text */
    public function __construct(string $message, public readonly ?int $at = null)
    {
        parent::__construct($message);
    }
}
