<?php

namespace App\Exceptions;

use RuntimeException;

/** Cette réserve n'existe pas à ce niveau, pour ce propriétaire (404) : même réponse si elle est celle d'un autre. */
class InventoryReserveNotFound extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('inventory reserve not found');
    }
}
