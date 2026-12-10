<?php
declare(strict_types=1);

namespace Storeframe\Cachepack\Plugin;

use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Storeframe\Cachepack\Model\Engine;

/**
 * Query cache (on with the main switch; cachepack:query-cache-off switches it off). While it is off, or the request is
 * not a learned storefront or admin page, every statement goes straight on to the next plugin and core.
 */
class DbQuery
{
    public function aroundQuery(Mysql $subject, callable $proceed, $sql, $bind = [])
    {
        if (!Engine::$dbOn) {
            return $proceed($sql, $bind);
        }
        return Engine::query($subject, $proceed, $sql, $bind);
    }

    public function afterSetQueryHook(Mysql $subject, $result, $hook = null)
    {
        Engine::queryHook($subject, $hook);
        return $result;
    }
}
