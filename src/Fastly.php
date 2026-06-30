<?php

declare(strict_types=1);

namespace Innoweb\Fastly;

use GuzzleHttp\Client as GuzzleClient;
use Psr\Log\LoggerInterface;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Flushable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Versioned\Versioned;

class Fastly implements Flushable
{
    use Configurable;
    use Injectable;

    const SITETREE_STRATEGY_SINGLE = 'single';

    const SITETREE_STRATEGY_PARENTS = 'parents';

    const SITETREE_STRATEGY_ALL = 'all';

    const SITETREE_STRATEGY_SMART = 'smart';

    const SITETREE_STRATEGY_EVERYTING = 'everything';

    private static bool $flush_on_dev_build = true;

    private static string $sitetree_flush_strategy = self::SITETREE_STRATEGY_SMART;

    // classes to always flush, e.g. sitemap
    private static array $always_include_in_sitetree_flush = [];

    private static string $api_url = 'https://api.fastly.com';

    private static string $service_id = '';

    private static string $api_token = '';

    private static bool $soft_purge = true;

    private static bool $verify_ssl = true;

    private static string $debug_log = '';

    private static bool $ignore_log = false;

    /**
     * Implementation of Flushable::flush()
     * Is triggered on dev/build and ?flush=1.
     */
    public static function flush()
    {
        if (Config::inst()->get(self::class, 'flush_on_dev_build')) {
            return static::flushAll();
        }
    }

    public static function flushAll(): bool
    {
        return static::performFlush();
    }

    public static function flushImage($imageID)
    {
        $image = Image::get()->byID($imageID);
        if ($image && $image->exists()) {
            // flush the file path
            $url = $image->getURL();
            $result = static::performFlush($url);
            // flush published version
            if ($image->isPublished()) {
                $liveRecord = Versioned::get_by_stage(Image::class, Versioned::LIVE)->byID($image->ID);
                if ($liveRecord && $liveRecord->exists() && ($liveURL = $liveRecord->getURL()) && $liveURL !== $url) {
                    $result = static::performFlush($liveURL) && $result;
                }
            }
            // flush the file name as surrogate key, see readme
            $result = static::performFlush(null, [$image->Name]) && $result;
            return $result;
        }

        return false;
    }

    public static function flushFile($fileID)
    {
        $file = File::get()->byID($fileID);
        if ($file && $file->exists() && ($url = $file->getURL())) {
            $result = static::performFlush($url);
            if ($file->isPublished()) {
                $liveRecord = Versioned::get_by_stage(File::class, Versioned::LIVE)->byID($file->ID);
                if ($liveRecord && $liveRecord->exists() && ($liveURL = $liveRecord->getURL()) && $liveURL !== $url) {
                    $result = static::performFlush($liveURL) && $result;
                }
            }
            return $result;
        }
        return false;
    }

    public static function flushSiteTree($sitetreeID, $smartStrategy = null)
    {
        $surrogateKeys = [];
        $urls = [];

        // load page and determine flush strategy
        $sitetree = SiteTree::get()->byID($sitetreeID);
        if ($sitetree && $sitetree->exists()) {
            // get strategy config
            $strategy = Config::inst()->get(self::class, 'sitetree_flush_strategy');
            // set smart strategy if set
            if ($strategy == Fastly::SITETREE_STRATEGY_SMART && $smartStrategy) {
                $strategy = $smartStrategy;
            }

            switch ($strategy) {
                case Fastly::SITETREE_STRATEGY_SINGLE:
                    $urls[] = $sitetree->Link();
                    break;

                case Fastly::SITETREE_STRATEGY_PARENTS:
                    $surrogateKeys[] = $sitetree->getPageSurrogateKey();
                    break;

                case Fastly::SITETREE_STRATEGY_ALL:
                    $surrogateKeys[] = 'page-all';
                    break;

                case Fastly::SITETREE_STRATEGY_EVERYTING:
                default:
                    // leave empty to flush everything
                    break;
            }
        }

        // load pages that are always flushed
        $classes = Config::inst()->get(self::class, 'always_include_in_sitetree_flush');
        if ($classes && count($classes) > 0) {
            foreach ($classes as $class) {
                if (class_exists($class) && is_subclass_of($class, 'DataObject')) {
                    $pages = $class::get();
                    if ($pages && $pages->exists()) {
                        foreach ($pages as $page) {
                            $urls[] = $page->Link();
                        }
                    }
                }
            }
        }

        $success = true;
        if ($surrogateKeys !== []) {
            $success = $success && static::performFlush(null, $surrogateKeys);
        }

        foreach ($urls as $url) {
            $success = $success && static::performFlush($url);
        }

        if ($urls === [] && $surrogateKeys === []) {
            return $success && static::performFlush();
        }

        return $success;
    }

    public static function flushURL($url)
    {
        if ($url) {
            return static::performFlush($url);
        }

        return false;
    }

    protected static function performFlush($url = null, $surrogateKeys = []): bool
    {
        if (!static::checkConfig()) {
            return false;
        }

        // check parameters
        if ($url && count($surrogateKeys) > 0) {
            Injector::inst()->get(LoggerInterface::class)->error('Fastly::performFlush :: only one of the parameters url OR surrogateKeys is allowed');
        }

        $ignore404 = false;

        // get request headers and options
        $options = [
            'verify' => Config::inst()->get(self::class, 'verify_ssl'),
            'headers' => [
                'Fastly-Key' => Config::inst()->get(self::class, 'api_token'),
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'http_errors' => false,
        ];

        // get default flush method and options
        $fastlyMethod = 'purge_all';
        $httpMethod = 'POST';
        $requestURL = Controller::join_links(
            Config::inst()->get(self::class, 'api_url'),
            'service',
            Config::inst()->get(self::class, 'service_id'),
            $fastlyMethod
        );

        // determinte flush methods
        if ($url) {
            // if a single url is given, use the PURGE method
            $fastlyMethod = 'purge';
            $requestURL = Controller::join_links(
                Config::inst()->get(self::class, 'api_url'),
                $fastlyMethod,
                str_replace(["http://", "https://", "/"], "", Director::absoluteBaseURL()),
                $url
            );

            // ignore 404 error (url not Fastly in cache)
            $ignore404 = true;

            // set to soft purge if configured
            $soft_purge = Config::inst()->get(self::class, 'soft_purge');
            if ($soft_purge) {
                $options['headers']['Fastly-Soft-Purge'] = 1;
            }
        } elseif (count($surrogateKeys) > 0) {
            // if surrogate keys are given, use POST method
            $fastlyMethod = 'purge';
            if (count($surrogateKeys) === 1) {
                $requestURL = Controller::join_links(
                    Config::inst()->get(self::class, 'api_url'),
                    'service',
                    Config::inst()->get(self::class, 'service_id'),
                    $fastlyMethod,
                    $surrogateKeys[0]
                );
            } else {
                $requestURL = Controller::join_links(
                    Config::inst()->get(self::class, 'api_url'),
                    'service',
                    Config::inst()->get(self::class, 'service_id'),
                    $fastlyMethod
                );
                $options['json'] = ['surrogate_keys' => array_values($surrogateKeys)];
            }

            // set to soft purge if configured
            $soft_purge = Config::inst()->get(self::class, 'soft_purge');
            if ($soft_purge) {
                $options['headers']['Fastly-Soft-Purge'] = 1;
            }
        }

        // enable debug log
        $debug_log = Config::inst()->get(self::class, 'debug_log');
        if ($debug_log && (string) $debug_log !== '') {
            $options['debug'] = fopen($debug_log, "a+");
        }

        // create client and make request
        $client = new GuzzleClient();
        $response = $client->request($httpMethod, $requestURL, $options);
        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            return true;
        } elseif ($ignore404 && $response->getStatusCode() == 404) {
            return true;
        }

        // scramble fastly key in logs
        if (isset($options['headers']['Fastly-Key'])) {
            $options['headers']['Fastly-Key'] = '***';
        }
        Injector::inst()->get(LoggerInterface::class)->error(
            'Fastly::performFlush :: '.$response->getStatusCode().': '.$response->getReasonPhrase() . '.'
            . ' url: ' . $requestURL
            . ' options: ' . print_r($options, true)
        );

        return false;
    }

    protected static function checkConfig(): bool
    {
        $missing = [];
        // check config
        $api_url = Config::inst()->get(self::class, 'api_url');
        if (!isset($api_url) || strlen($api_url) < 1) {
            $missing[] = 'Fastly.api_url';
        }

        $service_id = Config::inst()->get(self::class, 'service_id');
        if (!isset($service_id) || strlen($service_id) < 1) {
            $missing[] = 'Fastly.service_id';
        }

        $api_token = Config::inst()->get(self::class, 'api_token');
        if (!isset($api_token) || (!is_array($api_token) && strlen((string) $api_token) < 1)) {
            $missing[] = 'Fastly.api_token';
        }

        if ($missing !== []) {
            if (!Director::isDev() && Config::inst()->get(self::class, 'ignore_log') === false) {
                Injector::inst()->get(LoggerInterface::class)->error('Fastly:: config parameters missing: ' . implode(', ', $missing));
            }

            return false;
        }

        return true;
    }
}
