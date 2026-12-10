<?php
declare(strict_types=1);

namespace Storeframe\Cachepack\Console\Command;

use Magento\Framework\App\Cache\Frontend\Pool;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Cache\CacheConstants;
use Storeframe\Cachepack\Model\Engine;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * cachepack:status, cachepack:on, cachepack:off, cachepack:admin-on, cachepack:admin-off, cachepack:query-cache-on,
 * cachepack:query-cache-off (one class, registered once per command in etc/di.xml)
 *  status shows the switch files and whether the module can work
 *  on     creates var/cachepack/enabled (the pack works from the next request), with admin pages and the query cache
 *  off    removes it and cleans the pack's own cache tag CACHEPACK
 *  admin-off / admin-on  create or remove var/cachepack/admin-off: admin pages are left alone while it exists
 *  query-cache-off / query-cache-on  create or remove var/cachepack/answers-off: no query results are cached while it
 *         exists. The old names cachepack:answers-off / cachepack:answers-on still work.
 */
class CachepackCommand extends Command
{
    public function __construct(
        private readonly DirectoryList $dirs,
        private readonly Pool $pool,
        private readonly string $action = 'status'
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $about = [
            'status' => 'Cachepack: shows the switch and whether the module can work',
            'on' => 'Cachepack: switches the module on, with the query cache and admin pages (creates var/cachepack/enabled)',
            'off' => 'Cachepack: switches the module off and cleans what it remembered',
            'admin-on' => 'Cachepack: speeds up admin pages again (the default)',
            'admin-off' => 'Cachepack: stops touching admin pages (creates var/cachepack/admin-off)',
            'query-cache-on' => 'Cachepack: caches query results of Magento\'s own tables again (the default; also after the self-check switched it off)',
            'query-cache-off' => 'Cachepack: stops caching query results (creates var/cachepack/answers-off)',
        ];
        $this->setName('cachepack:' . $this->action)->setDescription($about[$this->action] ?? 'Cachepack');
        if (str_starts_with($this->action, 'query-cache-')) {
            // the names before 0.2.7
            $this->setAliases(['cachepack:answers-' . substr($this->action, 12)]);
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dir = $this->dirs->getPath(DirectoryList::VAR_DIR) . '/' . Engine::DIR;
        $on = $dir . '/' . Engine::ENABLED;
        switch ($this->action) {
            case 'on':
                if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
                    $output->writeln('<error>cannot create ' . $dir . '</error>');
                    return 1;
                }
                // nothing remembered before this moment may be used (a switch file removed by hand leaves packs behind)
                $this->pool->get(Pool::DEFAULT_FRONTEND_ID)->clean(CacheConstants::CLEANING_MODE_MATCHING_TAG, [Engine::TAG]);
                // a person switches it on: what the self-check wrote before no longer counts
                foreach ([Engine::TRIPPED, Engine::ANSWERS_TRIPPED, Engine::STRIKE_FILE, 'admin', 'answers'] as $old) {
                    if (is_file($dir . '/' . $old)) {
                        unlink($dir . '/' . $old);
                    }
                }
                if (!touch($on)) {
                    $output->writeln('<error>cannot create ' . $on . '</error>');
                    return 1;
                }
                $output->writeln('Cachepack on (' . $on . ')');
                return 0;
            case 'off':
                if (is_file($on) && !unlink($on)) {
                    $output->writeln('<error>cannot remove ' . $on . '</error>');
                    return 1;
                }
                $this->pool->get(Pool::DEFAULT_FRONTEND_ID)->clean(CacheConstants::CLEANING_MODE_MATCHING_TAG, [Engine::TAG]);
                $output->writeln('Cachepack off; cache tag ' . Engine::TAG . ' cleaned');
                return 0;
            case 'admin-on':
            case 'admin-off':
            case 'query-cache-on':
            case 'query-cache-off':
                $do = substr($this->action, strrpos($this->action, '-') + 1);
                $part = $this->action[0] === 'a' ? 'admin' : 'answers';
                $offFile = $dir . '/' . ($part === 'admin' ? Engine::ADMIN_OFF : Engine::ANSWERS_OFF);
                if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
                    $output->writeln('<error>cannot create ' . $dir . '</error>');
                    return 1;
                }
                // "on" also takes away what the self-check wrote for this part: a person decides to try again
                $gone = $do === 'on' ? [$offFile] : [];
                if ($do === 'on' && $part === 'answers') {
                    $gone[] = $dir . '/' . Engine::ANSWERS_TRIPPED;
                    $gone[] = $dir . '/' . Engine::STRIKE_FILE;
                }
                foreach ($gone as $f) {
                    if (is_file($f) && !unlink($f)) {
                        $output->writeln('<error>cannot remove ' . $f . '</error>');
                        return 1;
                    }
                }
                if ($do === 'off' && !touch($offFile)) {
                    $output->writeln('<error>cannot create ' . $offFile . '</error>');
                    return 1;
                }
                $this->pool->get(Pool::DEFAULT_FRONTEND_ID)->clean(CacheConstants::CLEANING_MODE_MATCHING_TAG, [Engine::TAG]);
                $output->writeln('Cachepack ' . ($part === 'admin' ? 'for admin pages ' : 'query cache ') . $do
                    . ($do === 'on' && !is_file($on) ? '; the main switch is off, run cachepack:on' : ''));
                return 0;
            case 'status':
                $trip = static fn(string $f): string => is_file($f) ? ' SWITCHED OFF BY THE SELF-CHECK: ' . trim((string)file_get_contents($f)) : '';
                $output->writeln('switch: ' . (is_file($on) ? 'on' : 'off') . ' (' . $on . ')' . $trip($dir . '/' . Engine::TRIPPED));
                $t = $trip($dir . '/' . Engine::ANSWERS_TRIPPED);
                $output->writeln('query cache: ' . ($t !== '' ? 'off.' . $t . ' (cachepack:query-cache-on switches it on again)'
                    : (is_file($dir . '/' . Engine::ANSWERS_OFF) ? 'off (cachepack:query-cache-on)' : 'on (cachepack:query-cache-off)')));
                $output->writeln('admin pages: ' . (is_file($dir . '/' . Engine::ADMIN_OFF) ? 'off (cachepack:admin-on)' : 'on (cachepack:admin-off)'));
                $every = is_file($dir . '/' . Engine::SELFCHECK) ? (int)file_get_contents($dir . '/' . Engine::SELFCHECK) : Engine::SELF_EVERY;
                $output->writeln('self-check: ' . ($every > 0 ? 'one request in ' . $every : 'off') . '; strikes in the last 24 hours: '
                    . count(array_filter(@file($dir . '/' . Engine::STRIKE_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], static fn($l) => (int)$l > time() - Engine::STRIKE_WINDOW)));
                $output->writeln('verify: ' . (is_file($dir . '/' . Engine::VERIFY) ? 'on' : 'off') . ' (' . $dir . '/' . Engine::VERIFY . ')');
                $output->writeln('igbinary: ' . (extension_loaded('igbinary') ? 'loaded' : 'MISSING (pack stays passive)'));
                // plugins need Magento's generated wrapper class: without it (a class built with "new") that part stays off
                $om = \Magento\Framework\App\ObjectManager::getInstance();
                $db = $om->get(\Magento\Framework\App\ResourceConnection::class)->getConnection();
                $output->writeln('database hook: ' . (str_ends_with(get_class($db), '\\Interceptor') ? 'in place' : 'MISSING on ' . get_class($db) . ' (no query cache)'));
                $cfg = $om->get(\Magento\Config\App\Config\Type\System::class);
                $output->writeln('settings hook: ' . (str_ends_with(get_class($cfg), '\\Interceptor') ? 'in place' : 'MISSING on ' . get_class($cfg) . ' (no settings subset, config saves not followed)'));
                $front = $this->pool->get(Pool::DEFAULT_FRONTEND_ID);
                $output->writeln('cache hook: ' . ($front instanceof \Storeframe\Cachepack\Cache\PackFrontend ? 'in place' : 'not outermost: ' . get_class($front)));
                $output->writeln('log: ' . $this->dirs->getPath(DirectoryList::LOG) . '/' . Engine::LOG);
                return 0;
        }
        $output->writeln('<error>unknown action</error>');
        return 2;
    }
}
