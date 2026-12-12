<?php

namespace App\Exceptions;

use LogicException;

/** La purge ne supprime pas ce compte : relu au moment de le faire, il ne remplit plus les conditions. */
class AccountNotPurgeable extends LogicException {}
