<?php
declare(strict_types=1);

namespace Storeframe\Cachepack\Plugin;

use Magento\Config\App\Config\Type\System;
use Storeframe\Cachepack\Model\Engine;

/**
 * Settings subset: a learned page gets the settings it always reads from the pack, instead of the whole configuration.
 * Anything else goes on to the next plugin and core.
 */
class SystemConfig
{
    public function aroundGet(System $subject, callable $proceed, $path = '')
    {
        if ($path === '' || Engine::$state === 2) {
            return $proceed($path);
        }
        if (Engine::$state === 0) {
            Engine::boot();
            if (Engine::$state !== 1) {
                return $proceed($path);
            }
        }
        return Engine::cfg($proceed, (string)$path);
    }

    /** a config save (reinit) cleans the system config: the pack's settings and store-data parts go with it */
    public function afterClean(System $subject, $result)
    {
        Engine::configCleaned();
        return $result;
    }
}
