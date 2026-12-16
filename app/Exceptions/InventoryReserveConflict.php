<?php

namespace App\Exceptions;

use RuntimeException;

/** La réserve a été modifiée ailleurs depuis la lecture du client (409) : il reçoit la liste à jour du niveau. */
class InventoryReserveConflict extends RuntimeException
{
    /** @param  array<string, mixed>  $current  le résultat de InventoryReserves::show() */
    public function __construct(public readonly array $current)
    {
        parent::__construct('inventory reserve conflict');
    }
}
