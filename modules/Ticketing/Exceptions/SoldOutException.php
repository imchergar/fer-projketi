<?php

namespace Modules\Ticketing\Exceptions;

use RuntimeException;

class SoldOutException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Nema dovoljno dostupnih ulaznica za ovaj događaj.');
    }
}
