<?php

namespace Modules\Ticketing\Enums;

enum OrderStatus: string
{
    case Paid = 'paid';
    case Cancelled = 'cancelled';
}
