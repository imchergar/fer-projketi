<?php

namespace Modules\Ticketing\Exceptions;

use RuntimeException;

class PaymentVerificationException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Potpis plaćanja nije moguće potvrditi.');
    }
}
