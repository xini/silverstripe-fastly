<?php

declare(strict_types=1);

namespace Innoweb\Fastly\Extensions;

use Innoweb\Fastly\Fastly;
use SilverStripe\Assets\Image;
use SilverStripe\Core\Extension;

class FileExtension extends Extension
{
    public function onAfterWrite(): void
    {
        if ($this->getOwner() instanceof Image) {
            Fastly::flushImage($this->getOwner()->ID);
        } else {
            Fastly::flushFile($this->getOwner()->ID);
        }
    }
}
