<?php

namespace Modules\Ticketing\Enums;

enum FiscalizationStatus: string
{
    case Pending = 'pending';
    case InProgress = 'in_progress';
    case Success = 'success';
    case Failed = 'failed';
}
