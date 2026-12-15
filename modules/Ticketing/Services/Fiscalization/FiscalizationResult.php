<?php

namespace Modules\Ticketing\Services\Fiscalization;

final class FiscalizationResult
{
    public function __construct(
        public readonly string $confirmationNumber,
    ) {}
}
