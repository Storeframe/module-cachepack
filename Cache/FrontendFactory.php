<?php
declare(strict_types=1);

namespace Storeframe\Cachepack\Cache;

use Magento\Framework\App\Cache\Frontend\Factory;
use Magento\Framework\App\Cache\Frontend\Pool;

/**
 * The frontend Pool's factory: wraps the "default" cache frontend, and only that one, in the pack decorator, as the
 * outermost layer. Given to the Pool as its constructor argument in etc/di.xml; every other user of the core Factory
 * keeps the core class, and there is no class preference.
 *
 * Why not a plugin on the core Factory: Magento reads its plugin list from the cache, and the cache comes from the
 * Pool. A plugin on anything the Pool calls while it builds its frontends makes the plugin list ask the Pool for a
 * frontend before the Pool has one, and Magento stops with "Cache frontend 'default' is not recognized". That happens
 * wherever the code is not compiled: a first install, setup:upgrade before setup:di:compile, developer mode.
 *
 * Why not the Factory "decorators" argument: it is set in app/etc/di.xml (primary scope), and a module's argument of
 * the same name replaces it as a whole, so Magento's own TagScope and Logger decorators would be gone. A decorator
 * also cannot see which frontend it wraps, and the core Factory applies the list twice.
 */
class FrontendFactory extends Factory
{
    public function create(array $options)
    {
        $frontend = parent::create($options);
        if (($options['frontend_id'] ?? null) !== Pool::DEFAULT_FRONTEND_ID) {
            return $frontend;
        }
        return new PackFrontend($frontend);
    }
}
