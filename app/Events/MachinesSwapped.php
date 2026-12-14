<?php

namespace App\Events;

use App\Models\Machine;

/**
 * A move of a whole machine swapped the hardware two machine rows describe
 * (MachineIdentity): each row now has the other's daemon, address and
 * provider. Listeners run in the transaction that swaps them, so links of
 * their own to the hardware can follow it.
 */
final readonly class MachinesSwapped
{
    public function __construct(
        public Machine $first,
        public Machine $second,
    ) {}
}
