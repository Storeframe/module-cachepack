<?php
declare(strict_types=1);

namespace Storeframe\Cachepack\Cache;

use Magento\Framework\Cache\CacheConstants;
use Magento\Framework\Cache\Frontend\Decorator\Bare;
use Magento\Framework\Cache\FrontendInterface;
use Storeframe\Cachepack\Model\Engine;

/**
 * Cache frontend decorator around the "default" frontend (added by Cache\FrontendFactory).
 * Only the instance the frontend Pool hands out as "default" is ever active, and only while
 * the engine is active. Every other instance, and every instance while the engine is passive, forwards to the inner frontend.
 * Passive cost per call: one static int check and one identity check.
 */
class PackFrontend extends Bare
{
    public function __construct(FrontendInterface $frontend)
    {
        parent::__construct($frontend);
    }

    /** the decorated frontend (used by the engine to reach the chain below) */
    public function inner(): FrontendInterface
    {
        return $this->_getFrontend();
    }

    public function load($identifier)
    {
        if (Engine::$state === 0) {
            Engine::boot();
        }
        if (Engine::$state === 1 && Engine::$front === $this) {
            return Engine::$i->load($identifier);
        }
        return parent::load($identifier);
    }

    public function save($data, $identifier, array $tags = [], $lifeTime = null)
    {
        if (Engine::$state === 1 && Engine::$front === $this) {
            Engine::$i->forget($identifier);
        }
        return parent::save($data, $identifier, $tags, $lifeTime);
    }

    public function remove($identifier)
    {
        if (Engine::$state === 1 && Engine::$front === $this) {
            Engine::$i->forget($identifier);
        }
        return parent::remove($identifier);
    }

    public function clean($mode = CacheConstants::CLEANING_MODE_ALL, array $tags = [])
    {
        if (Engine::$state === 1 && Engine::$front === $this) {
            Engine::$i->forgetAll();
        }
        $result = parent::clean($mode, $tags);
        // every clean of the default cache, in any area and also while the engine is passive, moves the clean stamp:
        // a request that started before it must not write back what it read
        Engine::bump($this->_getFrontend());
        return $result;
    }

    public function getBackend()
    {
        if (Engine::$state === 1 && Engine::$front === $this) {
            Engine::off('getBackend');
        }
        return parent::getBackend();
    }

    public function getLowLevelFrontend()
    {
        $low = parent::getLowLevelFrontend();
        if (Engine::$state === 1 && Engine::$front === $this) {
            return Engine::$i->lowLevel($low);
        }
        return $low;
    }
}
