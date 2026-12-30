<?php

namespace App\Logging;

use DateTimeZone;
use Illuminate\Log\Logger;

class SetJapanTimezone
{
    public function __invoke(Logger $logger): void
    {
        $logger->getLogger()->setTimezone(new DateTimeZone('Asia/Tokyo'));
    }
}
