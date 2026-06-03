<?php

declare(strict_types=1);

namespace Innoweb\Fastly\Extensions;

use Innoweb\Fastly\Fastly;
use SilverStripe\Core\Extension;

class DMSFileExtension extends Extension
{
    public function onAfterWrite(): void
    {
        Fastly::flushURL($this->getOwner()->DMSDownloadLink());
    }
}
