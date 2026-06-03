<?php

declare(strict_types=1);

namespace Innoweb\Fastly\Extensions;

use SilverStripe\Control\Middleware\HTTPCacheControlMiddleware;
use SilverStripe\Core\Extension;

class DMSDocumentControllerExtension extends Extension
{
    public function onBeforeInit(): void
    {
        // update default page caching
        $this->getOwner()->invokeWithExtensions('updateCacheControl');

        // update vary header
        $this->getOwner()->invokeWithExtensions('updateVaryHeader');
    }

    public function updateCacheControl(): void
    {
        HTTPCacheControlMiddleware::singleton()->publicCache();
        HTTPCacheControlMiddleware::singleton()->setMaxAge(2592000); // 1 Month
    }

    public function updateVaryHeader(): void
    {
        // add vary if geo ip request headers found
        $request = $this->getOwner()->getRequest();
        $response = $this->getOwner()->getResponse();

        if ($request->getHeader('client-geo-country')) {
            $response->addHeader('Vary', $response->getHeader('Vary') . ' client-geo-country');
        }

        if ($request->getHeader('client-geo-continent')) {
            $response->addHeader('Vary', $response->getHeader('Vary') . ' client-geo-continent');
        }
    }
}
