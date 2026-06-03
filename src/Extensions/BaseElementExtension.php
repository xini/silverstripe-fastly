<?php

declare(strict_types=1);

namespace Innoweb\Fastly\Extensions;

use DNADesign\Elemental\Extensions\TopPageSiteTreeExtension;
use Innoweb\Fastly\Fastly;
use SilverStripe\Core\Extension;

class BaseElementExtension extends Extension
{

    public function onAfterPublish($original): void
    {
        if ($this->getOwner()->hasExtension(TopPageSiteTreeExtension::class)
            && ($page = $this->getOwner()->getTopPage())
            && $page->exists()
        ) {
            Fastly::flushSiteTree($page->ID, Fastly::SITETREE_STRATEGY_SINGLE);
        }
    }
}
