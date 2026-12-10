<?php
declare(strict_types=1);

namespace Storeframe\Cachepack\Model;

use Magento\Framework\App\Cache\Frontend\Pool;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\Cache\Frontend\Adapter\Symfony;
use Magento\Framework\Cache\Frontend\Adapter\Symfony\LowLevelFrontend;
use Magento\Framework\Cache\Frontend\Decorator\Bare;
use Magento\Framework\Cache\Frontend\Decorator\Compression;
use Magento\Framework\Cache\Frontend\Decorator\Logger;
use Magento\Framework\Cache\Frontend\Decorator\TagScope;
use Magento\Framework\Cache\FrontendInterface;
use Storeframe\Cachepack\Cache\LowProxy;
use Storeframe\Cachepack\Cache\PackFrontend;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Storeframe\Cachepack\DB\FakeStatement;

/**
 * Page pack ("Cachepack"). Per page type (full action name + store view, within host and store hint) a small pack is kept
 * in the default cache frontend and read at request start; anything missing takes the normal path and is added.
 *
 *  P1  learned list of cache ids per page type, fetched with ONE multi-get
 *  P2  settings subset: only the config paths the page type reads (System::get), encrypted like Magento's own config cache
 *  P3  query cache: results identical for every request of the page type (class b) or of every page type of the store (class a)
 *  P3c query cache: results per URL (class c)
 *
 * Active only when var/cachepack/enabled exists, in production mode, for storefront GET/HEAD web requests in normal
 * (non-worker) PHP mode, with igbinary loaded and the Symfony Redis adapter below the default frontend. Anything else:
 * passive (pages as without the module). Any Throwable inside pack code switches the pack off for the rest of the request.
 * Shop data (P3, P3c) is remembered only from responses the page cache in front of the shop may hold (HTML sent with a
 * public Cache-Control header) and served only to page types that are held; other requests get cached results from settings tables only.
 * Only results from tables with a forget signal of their own are remembered (signalled()).
 * Forgetting: Magento's own cache tags (X-Magento-Tags of the teaching pages, tags of the remembered rows, generic tags per
 * table), a config clean, and any cleaned cache type (which drops every pack).
 * Learning writes happen at the end of the request, only when something changed; nothing is kept between requests in memory.
 */
final class Engine
{
    public const TAG = 'CACHEPACK';
    /** packs holding settings or store data: cleaned with Magento's config (System::clean(), CONFIG cache type) */
    public const TAG_CFG = 'CACHEPACK_CFG';
    public const ID_PREFIX = 'CACHEPACK_';
    /** changed on every clean of the default cache frontend: a request that sees it change writes nothing (see blocked()) */
    public const GEN = 'CACHEPACK_GEN';
    public const MAX_TAGS = 300, MAX_ROW_TAGS = 200, MAX_CLEAN_TAGS = 100;
    public const TTL = 3600;
    public const DROP_AFTER = 3, MAX_IDS = 400, SAMPLE = 16, MIN_OBS = 4, MAX_KEYS = 800;
    /**
     * Life of a path pointer (path -> page type): two days, so a page that a page cache kept for a day is found again
     * when PHP builds it next. It names a page type only, no shop data; a wrong one is replaced by the next build
     * that answers 200 to a GET.
     */
    public const PTR_LIFE = 172800;
    public const DIR = 'cachepack', ENABLED = 'enabled', VERIFY = 'verify', LOG = 'cachepack.log';
    /** admin pages and the query cache are on with the main switch; these files switch one of them off */
    public const ADMIN_OFF = 'admin-off', ANSWERS_OFF = 'answers-off';
    /**
     * Self-check. One request in SELF_EVERY (or the number in var/cachepack/selfcheck) runs in check mode: it reads the
     * real data next to every remembered answer and serves the real data. A difference drops every pack and counts as a
     * strike; STRIKES strikes inside STRIKE_WINDOW seconds write a file that switches the part off until a person
     * switches it on again: the query cache (ANSWERS_TRIPPED) or, for a settings difference, the whole module (TRIPPED).
     */
    public const SELF_EVERY = 50, STRIKES = 3, STRIKE_WINDOW = 86400;
    public const SELFCHECK = 'selfcheck', STRIKE_FILE = 'strikes', TRIPPED = 'tripped', ANSWERS_TRIPPED = 'answers-tripped';

    /** 0 undecided, 1 active, 2 passive (for the rest of this PHP request) */
    public static int $state = 0;
    public static ?PackFrontend $front = null;
    public static ?Engine $i = null;
    /** counters of this request; read by test rigs only, never sent or logged by the module */
    public static array $st = [];
    public static string $why = '';

    private FrontendInterface $inner;
    private ?object $pool = null;
    private ?\Closure $cleanId = null, $commit = null;
    private array $post = [];
    private string $logFile = '';
    private bool $verify = false;
    private bool $self = false, $struck = false;
    private string $sw = '';
    // P1
    private array $raw = [], $map = [], $hit = [], $askedMissing = [], $missing = [];
    private ?array $list = null;
    // pack state
    private string $scope = '';       // store asked for + run code and type: every pack id is inside it
    private string $url = '';
    private string $path = '';
    private ?string $type = null;     // type read from the pointer at start
    private string $visitor = 'anon';
    private ?array $cfg = null;
    private array $cfgMiss = [];
    private array $db = [], $dbc = [], $dbg = [];
    private ?array $lg = null, $l3 = null, $l3c = null;
    private bool $capture = false;
    private bool $urlOnly = false;    // capturing only to learn this URL's own answers: the type's proven ones are served
    private array $obs = [];
    private array $written = [];
    private bool $dbStop = false;
    private bool $served = false;
    private bool $typeHeld = false;   // this page type's responses are held by the page cache (learned; false once seen otherwise)
    private array $absent = [];       // parts missing at start: p3, p3g, p3c
    private array $born = [];         // unix time each pack (p2, p3, p3g, p3c) was first written: it ends TTL seconds later
    private bool $perUrl = true;      // per-URL parts only for URLs without a query string (a bounded set)
    /** this request is an admin page and admin pages are not switched off (var/cachepack/admin-off) */
    public static bool $adm = false;
    /** query results are cached and served unless switched off (var/cachepack/answers-off) or tripped by the self-check */
    private bool $answers = false;
    private ?string $want = null;     // store code asked for by cookie or parameter, as it was at the start of the request
    private $gen = false;             // clean stamp read at start
    private bool $genChecked = false, $noWrite = false;

    private function __construct(FrontendInterface $inner)
    {
        $this->inner = $inner;
    }

    public static function zero(): array
    {
        return ['state' => 0, 'why' => '', 'trips' => 0, 'pack_bytes' => 0, 'listed' => 0, 'fetched' => 0, 'loads' => 0,
            'p1_served' => 0, 'p2_served' => 0, 'p2_miss' => 0, 'p3_served' => 0, 'p3g_served' => 0, 'p3c_served' => 0,
            'db_real' => 0, 'db_skip' => 0, 'db_ineligible' => 0, 'captured' => 0, 'capture' => 0, 'fake_fallback' => 0,
            'checked' => ['P1' => 0, 'P2' => 0, 'P3' => 0, 'P3g' => 0, 'P3c' => 0], 'mismatch' => [], 'evict' => [],
            'writes' => [], 'error' => '', 'type_start' => '', 'type_end' => '', 'verify' => 0, 'start_ms' => 0.0, 'finish_ms' => 0.0];
    }

    // ------------------------------------------------------------------ switch and boot

    /** the reason to stay passive that needs no object, or '' */
    private static function quickReason(): string
    {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return 'cli';
        }
        if (!empty($_SERVER['FRANKENPHP_WORKER']) || class_exists(\Opengento\Application\Kernel::class, false)) {
            return 'worker';
        }
        $m = $_SERVER['REQUEST_METHOD'] ?? '';
        if ($m !== 'GET' && $m !== 'HEAD') {
            return 'method';
        }
        $p = strtolower(self::requestPath());
        foreach (['/rest/', '/soap/', '/graphql'] as $x) {
            if (str_starts_with($p . '/', $x)) {
                return 'api';
            }
        }
        if (!extension_loaded('igbinary')) {
            return 'igbinary';
        }
        return '';
    }

    private static function requestPath(): string
    {
        $p = (string)strtok($_SERVER['REQUEST_URI'] ?? '/', '?');
        if (str_starts_with($p, '/index.php')) {
            $p = substr($p, 10);
        }
        return $p === '' ? '/' : $p;
    }

    public static function boot(): void
    {
        if (self::$state !== 0) {
            return;
        }
        self::$state = 2;
        self::$st = self::zero();
        $log = '';
        try {
            $why = self::quickReason();
            if ($why === '') {
                $om = ObjectManager::getInstance();
                $dirs = $om->get(DirectoryList::class);
                $sw = $dirs->getPath(DirectoryList::VAR_DIR) . '/' . self::DIR . '/';
                $log = $dirs->getPath(DirectoryList::LOG) . '/' . self::LOG;
                if (!is_file($sw . self::ENABLED)) {
                    $why = 'switch';
                } elseif (is_file($sw . self::TRIPPED)) {
                    $why = 'tripped';
                } elseif ($om->get(\Magento\Framework\App\State::class)->getMode() !== \Magento\Framework\App\State::MODE_PRODUCTION) {
                    $why = 'mode';       // developer and default mode rebuild code and settings on the fly: not supported, stay passive
                } else {
                    $admin = strtolower(trim((string)$om->get(DeploymentConfig::class)->get('backend/frontName'), '/'));
                    $p = strtolower(self::requestPath());
                    $isAdmin = $admin === '' || $p === '/' . $admin || str_starts_with($p, '/' . $admin . '/');
                    if ($isAdmin && ($admin === '' || is_file($sw . self::ADMIN_OFF))) {
                        $why = 'admin';
                    } else {
                        self::$adm = $isAdmin;
                        $front = self::findFront($om->get(Pool::class)->get(Pool::DEFAULT_FRONTEND_ID));
                        if ($front === null) {
                            $why = 'frontend';
                        } else {
                            $e = new self($front->inner());
                            $e->logFile = $log;
                            if (!$e->resolve()) {
                                $why = 'backend';
                            } else {
                                $e->sw = $sw;
                                $e->verify = is_file($sw . self::VERIFY);
                                if (!$e->verify) {
                                    $every = is_file($sw . self::SELFCHECK) ? (int)file_get_contents($sw . self::SELFCHECK) : self::SELF_EVERY;
                                    $e->self = $e->verify = $every > 0 && random_int(1, $every) === 1;
                                }
                                $e->answers = !is_file($sw . self::ANSWERS_OFF) && !is_file($sw . self::ANSWERS_TRIPPED);
                                self::$i = $e;
                                self::$front = $front;
                                self::$state = 1;
                                $e->start();
                            }
                        }
                    }
                }
            }
            if (self::$state !== 1) {
                self::$why = $why;
            }
        } catch (\Throwable $t) {
            self::fail($t, $log);
        }
        self::$st['state'] = self::$state;
        self::$st['why'] = self::$why;
    }

    /** the outermost Cachepack decorator of the default frontend, or null */
    private static function findFront(FrontendInterface $f): ?PackFrontend
    {
        $p = new \ReflectionProperty(Bare::class, '_frontend');
        for ($n = 0; $n < 16; $n++) {
            if ($f instanceof PackFrontend) {
                return $f;
            }
            if (!$f instanceof Bare) {
                return null;
            }
            $f = $p->getValue($f);
        }
        return null;
    }

    /** switch the pack off for the rest of this request (no reads, no writes, no learning) */
    public static function off(string $why): void
    {
        self::$state = 2;
        self::$why = $why;
        self::$st['state'] = 2;
        self::$st['why'] = $why;
        self::$dbOn = false;
        if (self::$i !== null) {
            self::$i->raw = [];
            self::$i->map = [];
            self::$i->obs = [];
            self::$i->db = self::$i->dbc = self::$i->dbg = [];
            self::$i->cfg = null;
            self::$i->cfgMiss = [];
        }
    }

    /** a log line from any state (also while passive: admin, command line, cron) */
    private static function logAny(string $line): void
    {
        try {
            $f = (self::$i !== null && self::$i->logFile !== '') ? self::$i->logFile
                : ObjectManager::getInstance()->get(DirectoryList::class)->getPath(DirectoryList::LOG) . '/' . self::LOG;
            self::writeLog($f, $line);
        } catch (\Throwable $e) {
            // no log directory: nothing more can be done here
        }
    }

    /** an internal error: off for this request, one log line (class and place only; never values) */
    public static function fail(\Throwable $t, string $log = ''): void
    {
        self::off('error');
        $at = basename($t->getFile()) . ':' . $t->getLine();
        self::$st['error'] = get_class($t) . ' ' . $at;
        $log = $log !== '' ? $log : (self::$i !== null ? self::$i->logFile : '');
        if ($log !== '') {
            self::writeLog($log, 'error ' . get_class($t) . ' at ' . $at);
        }
    }

    private static function writeLog(string $file, string $line): void
    {
        $uri = (string)strtok($_SERVER['REQUEST_URI'] ?? '', '?');
        @file_put_contents($file, gmdate('Y-m-d\TH:i:s\Z') . ' ' . $line . ' path=' . substr($uri, 0, 120) . "\n", FILE_APPEND | LOCK_EX);
    }

    private function note(string $kind, string $part, string $what): void
    {
        if ($kind === 'mismatch') {
            self::$st['mismatch'][] = $part . ' ' . $what;
        } else {
            self::$st['evict'][] = $part . ' ' . $what;
        }
        self::writeLog($this->logFile, $kind . ' ' . $part . ' ' . $what);
        // P1 values are read fresh at the start of every request: a difference there is a write during this request
        if ($kind === 'mismatch' && $this->self && !$this->struck && $part !== 'P1') {
            $this->struck = true;
            $this->strike($part);
        }
    }

    /** the self-check found a remembered answer that differs from the real one */
    private function strike(string $part): void
    {
        try {
            self::typeCleaned();     // every pack goes: what is served next is learned again from real data
            $group = $part === 'P2' ? 'all' : 'answers';
            $now = time();
            $keep = [];
            $n = 1;
            foreach (@file($this->sw . self::STRIKE_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
                if ((int)$l > $now - self::STRIKE_WINDOW) {
                    $keep[] = $l;
                    $n += (int)str_ends_with($l, ' ' . $group);
                }
            }
            $keep[] = $now . ' ' . $group;
            if (@file_put_contents($this->sw . self::STRIKE_FILE, implode("\n", $keep) . "\n", LOCK_EX) === false) {
                self::writeLog($this->logFile, 'self-check cannot write ' . self::STRIKE_FILE . ': differences are logged but nothing is switched off');
                return;
            }
            if ($n >= self::STRIKES) {
                $what = $group === 'all' ? 'the module' : 'the query cache';
                file_put_contents($this->sw . ($group === 'all' ? self::TRIPPED : self::ANSWERS_TRIPPED),
                    gmdate('Y-m-d\TH:i:s\Z') . ' self-check: ' . $part . ' differed from the real data ' . $n . ' times in 24 hours' . "\n", LOCK_EX);
                self::writeLog($this->logFile, 'self-check switched off ' . $what . ' after ' . $n . ' differences; see the mismatch lines above');
            }
        } catch (\Throwable $t) {
            self::fail($t);
        }
    }

    // ------------------------------------------------------------------ cache chain

    private function resolve(): bool
    {
        if (!method_exists(Symfony::class, 'getCache') || !method_exists(Symfony::class, 'cleanIdentifier')
            || !method_exists(Symfony::class, 'commitPendingWrites') || !property_exists(Symfony::class, 'hasPendingWrites')) {
            return false;
        }
        $p = new \ReflectionProperty(Bare::class, '_frontend');
        $f = $this->inner;
        $post = [];
        for ($n = 0; ; $n++) {
            if ($n > 16) {
                return false;
            }
            $c = get_class($f);
            if ($c === Symfony::class) {
                break;
            }
            if ($c === Compression::class) {
                $post[] = \Closure::bind(function ($data) {
                    if (is_string($data) && $this->isCompressed($data)) {
                        $x = $this->decompressData($data);
                        if ($x !== false) {
                            return $x;
                        }
                    }
                    return $data;
                }, $f, Compression::class);
            } elseif ($c !== TagScope::class && $c !== Logger::class && !$f instanceof PackFrontend) {
                return false;
            }
            $f = $p->getValue($f);
        }
        $this->post = array_reverse($post);
        $this->pool = \Closure::bind(fn() => $this->getCache(), $f, Symfony::class)();
        $this->cleanId = \Closure::bind(fn($id) => $this->cleanIdentifier($id), $f, Symfony::class);
        $this->commit = \Closure::bind(function () {
            if ($this->hasPendingWrites) {
                $this->commitPendingWrites();
            }
        }, $f, Symfony::class);
        return $this->pool instanceof \Symfony\Component\Cache\Adapter\RedisAdapter;
    }

    private function id(string $kind, string $key): string
    {
        return self::ID_PREFIX . $kind . '_' . hash('xxh128', $this->scope . "\0" . $key);
    }

    /**
     * The store code a storefront request asks for: `___store`, else the `store` cookie, the order Magento
     * reads them in. An absent or empty value is skipped (Magento serves the default store for an empty
     * `___store`; the cookie then names another store, so nothing is stored). Any other value, such as
     * the array form Magento also resolves (`[_data][code]`), gives '?', which no store code equals:
     * finish() then stores nothing for it.
     */
    private static function wantedStore(): ?string
    {
        foreach ([$_GET['___store'] ?? null, $_COOKIE['store'] ?? null] as $value) {
            if ($value === null || $value === '') {
                continue;
            }
            return is_string($value) ? $value : '?';
        }
        return null;
    }

    private function start(): void
    {
        $t = hrtime(true);
        register_shutdown_function([self::class, 'shutdown']);
        // read now: Magento removes a store cookie it does not accept from $_COOKIE during the request
        $this->want = self::$adm ? null : self::wantedStore();
        // the scope holds only what finish() checks before it stores (the store asked for) and what the
        // server sets, so a made-up value cannot open new packs; the admin is one scope: its store
        // parameter picks what is edited, not which shop answers
        $this->scope = self::$adm ? 'adm' : ($this->want ?? '') . '|'
            . (string)($_SERVER['MAGE_RUN_CODE'] ?? '') . '|' . (string)($_SERVER['MAGE_RUN_TYPE'] ?? '');
        $sid = $_COOKIE[self::$adm ? 'admin' : 'PHPSESSID'] ?? '';
        // a visitor is a session; requests without a session cookie all count as ONE visitor ("anon")
        $this->visitor = (is_string($sid) && $sid !== '') ? substr(hash('xxh128', 'v' . $sid), 0, 12) : 'anon';
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $this->path = self::requestPath();
        if (self::$adm) {
            // admin addresses carry a secret key and record ids: the page type pointer is kept per
            // front name/route/controller/action, a set as small as the admin's own list of screens
            $clean = (string)preg_replace('#/key/[0-9a-f]+#i', '', $this->path);
            $this->path = '/' . implode('/', array_slice(array_values(array_filter(explode('/', $clean), 'strlen')), 0, 4));
        }
        parse_str((string)parse_url($uri, PHP_URL_QUERY), $q);
        ksort($q);
        $this->url = $this->path . '?' . http_build_query($q);
        // A URL with a query string (filters, paging, search, tracking parameters) gets no parts of its own: that set has
        // no end, and anyone can add to it. Such a request still uses the parts of its page type and store.
        $this->perUrl = !self::$adm && $q === [];
        // trip 1: pointer (path -> type), the clean stamp and the per-URL parts
        $ids = ['ptr' => $this->id('PTR', $this->path), 'gen' => self::GEN];
        if ($this->perUrl) {
            $ids += ['p3c' => $this->id('P3C', $this->url), 'l3c' => $this->id('L3C', $this->url)];
        }
        $r = $this->fetchMany($ids);
        $this->gen = $r['gen'];
        $this->type = is_string($r['ptr']) ? $r['ptr'] : null;
        self::$st['type_start'] = (string)$this->type;
        $x = $this->perUrl ? $this->unpack('p3c', $r['p3c']) : [];
        $this->dbc = $x ?? [];
        $this->l3c = $this->perUrl ? $this->dec($r['l3c']) : null;
        $this->absent['p3c'] = $x === null;
        // trip 2: the type's parts
        if ($this->type !== null) {
            $store = self::storeOf($this->type);
            $r = $this->fetchMany(['p1' => $this->id('P1', $this->type), 'p2' => $this->id('P2', $this->type),
                'p3' => $this->id('P3', $this->type), 'l3' => $this->id('L3', $this->type),
                'p3g' => $this->id('P3G', $store), 'lg' => $this->id('LG', $store)]);
            $this->list = $this->dec($r['p1']);
            $this->cfg = $this->unpack('p2', $r['p2']);
            $x = $this->unpack('p3', $r['p3']);
            $this->db = $x ?? [];
            $this->absent['p3'] = $x === null;
            $this->l3 = $this->dec($r['l3']);
            $x = $this->unpack('p3g', $r['p3g']);
            $this->dbg = $x ?? [];
            $this->absent['p3g'] = $x === null;
            $this->lg = $this->dec($r['lg']);
        }
        $this->typeHeld = ($this->l3['_h'] ?? 0) === 1;
        $n = $this->l3['_n'] ?? 0;
        $nc = $this->perUrl ? ($this->l3c['_n'] ?? 0) : self::MIN_OBS;
        // a pack that existed (learning record says so) but is gone was cleaned by a tag or expired: rebuild it now
        $gone = (($this->l3['_p'] ?? 0) && ($this->absent['p3'] ?? false)) || (($this->lg['_p'] ?? 0) && ($this->absent['p3g'] ?? false))
            || (($this->l3c['_p'] ?? 0) && $this->absent['p3c']);
        $sampled = random_int(1, self::SAMPLE) === 1;
        $this->capture = $n < self::MIN_OBS || $nc < self::MIN_OBS || $gone || $sampled;
        // a URL still learning its own answers, on a page type that has learned its own: the type's answers are served,
        // everything else is read from the database and recorded as on any capture request
        $this->urlOnly = $n >= self::MIN_OBS && $nc < self::MIN_OBS && !$gone && !$sampled;
        self::$st['rebuild'] = (int)$gone;
        self::$st['capture'] = (int)$this->capture;
        self::$st['url_only'] = (int)$this->urlOnly;
        self::$st['verify'] = (int)$this->verify;
        self::$dbOn = $this->answers;
        // trip 3: P1 cache values
        if ($this->list && !empty($this->list['a'])) {
            self::$st['listed'] = count($this->list['a']);
            $this->prefetch(array_keys($this->list['a']));
        }
        self::$st['start_ms'] = (hrtime(true) - $t) / 1e6;
    }

    public static function storeOf(string $type): string
    {
        $p = strrpos($type, '|');
        return $p === false ? '' : substr($type, $p + 1);
    }

    private function dec($s): ?array
    {
        if (!is_string($s) || $s === '') {
            return null;
        }
        $v = @igbinary_unserialize($s);
        return is_array($v) ? $v : null;
    }

    /** P2 is stored encrypted, serialized with serialize(): Encryptor::decrypt() trims, which would cut igbinary's NUL bytes */
    private function decCfg($s): ?array
    {
        if (!is_string($s) || $s === '') {
            return null;
        }
        $plain = ObjectManager::getInstance()->get(\Magento\Framework\Encryption\Encryptor::class)->decrypt($s);
        $v = @unserialize($plain, ['allowed_classes' => false]);
        return is_array($v) ? $v : null;
    }

    /**
     * A stored pack (p2 is encrypted) without its birth stamp, or null when it is missing, has no stamp (written by an
     * older version) or is older than TTL. The stamp is set at the first write and never renewed, so nothing in a pack
     * outlives TTL, however often the pack is rewritten.
     */
    private function unpack(string $part, $raw): ?array
    {
        $this->born[$part] = 0;
        $v = $part === 'p2' ? $this->decCfg($raw) : $this->dec($raw);
        if ($v === null) {
            return null;
        }
        $b = (int)($v['_b'] ?? 0);
        unset($v['_b']);
        if ($b <= 0 || $b + self::TTL <= time()) {
            return null;
        }
        $this->born[$part] = $b;
        return $v;
    }

    /** [birth stamp, seconds left] for a pack that is about to be written */
    private function life(string $part): array
    {
        $now = time();
        $b = (int)($this->born[$part] ?? 0);
        if ($b <= 0 || $b + self::TTL <= $now) {
            $b = $this->born[$part] = $now;
        }
        return [$b, max(1, $b + self::TTL - $now)];
    }

    private function fetchMany(array $ids): array
    {
        ($this->commit)();
        $by = [];
        foreach ($ids as $k => $id) {
            $by[($this->cleanId)($id)][] = $k;
        }
        $out = array_fill_keys(array_keys($ids), false);
        self::$st['trips']++;
        foreach ($this->pool->getItems(array_keys($by)) as $ck => $item) {
            if (!$item->isHit()) {
                continue;
            }
            $w = $item->get();
            $v = (is_array($w) && array_key_exists('data', $w)) ? $w['data'] : $w;
            if ($v === false || $v === null) {
                continue;
            }
            $v = $this->finishValue($v);
            self::$st['pack_bytes'] += is_string($v) ? strlen($v) : 0;
            foreach ($by[$ck] as $k) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    private function prefetch(array $ids): void
    {
        ($this->commit)();
        $byClean = [];
        foreach ($ids as $id) {
            $byClean[($this->cleanId)((string)$id)][] = (string)$id;
        }
        self::$st['trips']++;
        foreach ($this->pool->getItems(array_keys($byClean)) as $k => $item) {
            $v = false;
            if ($item->isHit()) {
                $w = $item->get();
                $v = (is_array($w) && array_key_exists('data', $w)) ? $w['data'] : $w;
            }
            foreach ($byClean[$k] as $id) {
                if ($v === false || $v === null) {
                    $this->missing[$id] = 1;
                } else {
                    $this->raw[$id] = $v;
                    self::$st['fetched']++;
                }
            }
        }
    }

    private function finishValue($v)
    {
        foreach ($this->post as $fn) {
            $v = $fn($v);
        }
        return $v;
    }

    // ------------------------------------------------------------------ cache frontend (P1)

    public function load($identifier)
    {
        try {
            self::$st['loads']++;
            $id = (string)$identifier;
            if (isset($this->map[$id])) {
                self::$st['p1_served']++;
                return $this->map[$id];
            }
            if (isset($this->raw[$id])) {
                $v = $this->finishValue($this->raw[$id]);
                unset($this->raw[$id]);
                $this->hit[$id] = 1;
                if ($this->verify) {
                    $real = $this->inner->load($identifier);
                    self::$st['checked']['P1']++;
                    if ($real !== $v) {
                        $this->note('mismatch', 'P1', 'cache id ' . self::maskId($id));
                    }
                    return $real;
                }
                self::$st['p1_served']++;
                return $this->map[$id] = $v;
            }
            if (isset($this->missing[$id])) {
                $this->askedMissing[$id] = 1;
            }
        } catch (\Throwable $t) {
            self::fail($t);
            return $this->inner->load($identifier);
        }
        $d = $this->inner->load($identifier);
        if ($d !== false && self::$state === 1) {
            $this->hit[(string)$identifier] = 1;
        }
        return $d;
    }

    /** cache ids are names, not values; runs of digits and long hex are masked anyway */
    private static function maskId(string $id): string
    {
        return substr((string)preg_replace(['/[0-9A-F]{16,}/i', '/\d+/'], ['<h>', '<n>'], $id), 0, 100);
    }

    public function forget($identifier): void
    {
        unset($this->map[(string)$identifier], $this->raw[(string)$identifier]);
    }

    public function forgetAll(): void
    {
        $this->map = [];
        $this->raw = [];
    }

    public function lowLevel(object $low): object
    {
        if (get_class($low) !== LowLevelFrontend::class) {
            $this->forgetAll();
            return $low;
        }
        return LowProxy::make($low);
    }

    // ------------------------------------------------------------------ P2 settings subset

    /** @param callable $core the rest of the plugin chain and core get() */
    public static function cfg(callable $core, string $path)
    {
        $i = self::$i;
        $found = false;
        $v = null;
        try {
            if ($i->cfg !== null && array_key_exists($path, $i->cfg)) {
                $found = true;
                $v = $i->cfg[$path];
            }
        } catch (\Throwable $t) {
            self::fail($t);
            return $core($path);
        }
        if ($found) {
            if ($i->verify) {
                $real = $core($path);
                self::$st['checked']['P2']++;
                if ($real !== $v) {
                    $i->note('mismatch', 'P2', 'config path ' . substr($path, 0, 120));
                }
                return $real;
            }
            self::$st['p2_served']++;
            $i->served = true;
            return $v;
        }
        $real = $core($path);
        if (self::$state === 1 && !is_object($real)) {
            self::$st['p2_miss']++;
            $i->cfgMiss[$path] = $real;
        }
        return $real;
    }

    // ------------------------------------------------------------------ P3 query cache

    private const VOLATILE = '/\b(NOW|CURDATE|CURTIME|CURRENT_DATE|CURRENT_TIME|CURRENT_TIMESTAMP|CURRENT_USER|UNIX_TIMESTAMP|UTC_DATE|UTC_TIME|UTC_TIMESTAMP|SYSDATE|RAND|UUID|UUID_SHORT|LAST_INSERT_ID|FOUND_ROWS|ROW_COUNT|CONNECTION_ID|GET_LOCK|RELEASE_LOCK|IS_FREE_LOCK|IS_USED_LOCK|SLEEP|DATABASE|USER|NEXTVAL)\s*\(|@|\bFOR\s+UPDATE\b|\bLOCK\s+IN\s+SHARE\s+MODE\b|information_schema|performance_schema|SQL_CALC_FOUND_ROWS/i';
    private const DENY = '/^(quote|customer|sales_|persistent_|session|search_query|admin|authorization|oauth|integration|newsletter|wishlist|catalog_compare|report_|login_as_customer|captcha|paypal|braintree|vault|inventory_reservation|cataloginventory_stock_item|inventory_source_item|cron_schedule|queue|magento_operation|mview_|indexer_|setup_module|cache|password|jwt|security_|sequence_)/';
    /** "FROM a, b" (comma join): the table list parser would miss b, so such a statement is never packed */
    private const COMMA_JOIN = '/\b(?:FROM|JOIN)\s+`?[A-Za-z_0-9]+`?(?:\s+(?:AS\s+)?`?[A-Za-z_0-9]+`?)?\s*,/i';

    public static function tables(string $sql): array
    {
        preg_match_all('/(?:FROM|JOIN|INTO|UPDATE)\s+`?([A-Za-z_0-9]+)`?/i', $sql, $m);
        $t = [];
        foreach ($m[1] as $x) {
            if (strtoupper($x) !== 'SELECT') {
                $t[$x] = 1;
            }
        }
        return array_keys($t);
    }

    private static function key(Mysql $a, string $sql, array $bind): ?string
    {
        foreach ($bind as $v) {
            if (!is_scalar($v) && $v !== null) {
                return null;
            }
        }
        return hash('xxh128', self::conn($a) . "\0" . $sql . "\0" . serialize($bind));
    }

    /** set by the engine only while the query cache is active in this request */
    public static bool $dbOn = false;
    /** per connection: the rest of the plugin chain and core query(); the database it talks to; whether a query hook is set */
    private static ?\WeakMap $real = null;
    private static ?\WeakMap $conn = null;
    private static ?\WeakMap $hooked = null;

    /** a query hook makes _prepareQuery() call out to other code: the pack then stays out of that connection */
    public static function queryHook(Mysql $a, $hook): void
    {
        self::$hooked ??= new \WeakMap();
        self::$hooked[$a] = !empty($hook);
    }

    /** which database this connection talks to: part of every remembered answer's key */
    private static function conn(Mysql $a): string
    {
        self::$conn ??= new \WeakMap();
        if (!isset(self::$conn[$a])) {
            $c = $a->getConfig();
            self::$conn[$a] = (string)($c['host'] ?? '') . '/' . (string)($c['dbname'] ?? '');
        }
        return self::$conn[$a];
    }

    /** the unchanged path: the other plugins and core query() (multi-statement check, DDL check, _prepareQuery, retry, logger) */
    public static function realQuery(Mysql $a, $sql, $bind)
    {
        return (self::$real[$a])($sql, $bind);
    }

    /** the adapter's query() while the pack is active */
    public static function query(Mysql $a, callable $proceed, $sql, $bind)
    {
        $i = self::$i;
        if ($i === null || self::$state !== 1 || (self::$hooked !== null && !empty(self::$hooked[$a] ?? false))) {
            return $proceed($sql, $bind);
        }
        self::$real ??= new \WeakMap();
        self::$real[$a] = $proceed;
        // the same final statement text and bind values as core _prepareQuery() (no query hook is set, checked above)
        $s = (string)$sql;
        $b = is_array($bind) ? $bind : [$bind];
        if ($b) {
            foreach ($b as $k => $v) {
                if (!is_int($k) && $k[0] != ':') {
                    $b[":{$k}"] = $v;
                    unset($b[$k]);
                }
            }
        }
        $hit = null;
        try {
            $hit = $i->dbBefore($a, $s, $b);
        } catch (\Throwable $t) {
            self::fail($t);
            $hit = null;
        }
        if ($hit !== null) {
            return $hit;
        }
        $result = self::realQuery($a, $s, $b);
        if (self::$state !== 1 || !$i->capture) {
            return $result;
        }
        $consumed = false;
        try {
            return $i->dbAfter($a, $s, $b, $result, $consumed);
        } catch (\Throwable $t) {
            self::fail($t);
            return $consumed ? self::realQuery($a, $s, $b) : $result;
        }
    }

    private function dbBefore(Mysql $a, string $sql, array $bind)
    {
        $s = ltrim($sql, " \t\n\r(");
        $verb = strtoupper(substr($s, 0, 6));
        if ($verb !== 'SELECT') {
            if (in_array($verb, ['INSERT', 'UPDATE', 'DELETE', 'REPLAC'], true)) {
                foreach (self::tables($sql) as $t) {
                    $this->written[$t] = 1;
                }
            } elseif (!in_array($verb, ['SHOW C', 'SHOW T', 'SHOW I', 'SHOW F', 'DESCRI', 'EXPLAI'], true)) {
                $this->dbStop = true;      // DDL, locks, SET, CALL, anything unknown: no pack answers for the rest of the request
            }
            return null;
        }
        if (($this->capture && !$this->urlOnly) || $this->dbStop || $a->getTransactionLevel() > 0) {
            return null;
        }
        $k = self::key($a, $sql, $bind);
        if ($k === null) {
            return null;
        }
        $part = 'P3';
        $e = $this->db[$k] ?? null;
        if ($e === null && isset($this->dbg[$k])) {
            $e = $this->dbg[$k];
            $part = 'P3g';
        }
        if ($e === null && !$this->urlOnly && isset($this->dbc[$k])) {
            $e = $this->dbc[$k];
            $part = 'P3c';
        }
        if ($e === null) {
            self::$st['db_real']++;
            return null;
        }
        // A page type the page cache does not hold (cart, checkout, account, cart data call) gets only cached results from settings tables:
        // shop data remembered on other pages has no signal that reaches such a page, so it is read from the database.
        if (!self::signalled($e[2]) || (!$this->typeHeld && !self::settingsOnly($e[2]))) {
            self::$st['db_real']++;
            return null;
        }
        foreach ($e[2] as $t) {
            if (isset($this->written[$t])) {
                self::$st['db_skip']++;
                return null;
            }
        }
        if ($this->verify) {
            $cols = [];
            $rows = self::realRows($a, $sql, $bind, $cols);
            self::$st['checked'][$part]++;
            if ($rows === null || self::hashRows($cols, $rows) !== self::hashRows($e[0], $e[1])) {
                $this->note('mismatch', $part, 'tables ' . implode(',', $e[2]) . ' ' . self::diff($e[0], $e[1], $cols, $rows ?? []));
            }
            return $rows !== null ? FakeStatement::make($a, $cols, $rows, $sql, $bind) : null;
        }
        self::$st[strtolower($part) . '_served']++;
        $this->served = true;
        return FakeStatement::make($a, $e[0], $e[1], $sql, $bind);
    }

    /** after a real execute on a capture request: the rows are read once, recorded, and served from memory */
    private function dbAfter(Mysql $a, string $sql, array $bind, $result, bool &$consumed)
    {
        if ($this->dbStop || !($result instanceof \Zend_Db_Statement_Pdo)) {
            return $result;
        }
        $s = ltrim($sql, " \t\n\r(");
        if (strtoupper(substr($s, 0, 6)) !== 'SELECT' || $a->getTransactionLevel() > 0) {
            return $result;
        }
        $tables = self::tables($sql);
        $ok = $tables && !preg_match(self::VOLATILE, $sql) && !preg_match(self::COMMA_JOIN, $sql);
        foreach ($tables as $t) {
            if (preg_match(self::DENY, $t) || isset($this->written[$t])) {
                $ok = false;
            }
        }
        // only what could ever be remembered is read into memory: tables with a forget signal, and on a page type known
        // not to be held by the page cache only settings tables
        if ($ok && (!self::signalled($tables) || (($this->l3['_h'] ?? 1) === 0 && !self::settingsOnly($tables)))) {
            $ok = false;
        }
        $k = $ok ? self::key($a, $sql, $bind) : null;
        if ($k === null) {
            self::$st['db_ineligible']++;
            return $result;
        }
        $pdo = $result->getDriverStatement();
        $cols = [];
        for ($c = 0, $n = $pdo->columnCount(); $c < $n; $c++) {
            $cols[] = $pdo->getColumnMeta($c)['name'] ?? (string)$c;
        }
        $consumed = true;
        $rows = $pdo->fetchAll(\PDO::FETCH_NUM);
        $h = self::hashRows($cols, $rows);
        if (!isset($this->obs[$k])) {
            $this->obs[$k] = [$h, $cols, $rows, $tables];
        } elseif ($this->obs[$k][0] !== $h) {
            $this->obs[$k][0] = 'X';      // differs inside one request: never packed
        }
        self::$st['captured']++;
        return FakeStatement::make($a, $cols, $rows, $sql, $bind);
    }

    private static function realRows(Mysql $a, string $sql, array $bind, array &$cols): ?array
    {
        try {
            $st = self::realQuery($a, $sql, $bind);
            $pdo = $st->getDriverStatement();
            $cols = [];
            for ($c = 0, $n = $pdo->columnCount(); $c < $n; $c++) {
                $cols[] = $pdo->getColumnMeta($c)['name'] ?? (string)$c;
            }
            return $pdo->fetchAll(\PDO::FETCH_NUM);
        } catch (\Throwable $t) {
            return null;
        }
    }

    /** rows compared as a set (no ORDER BY means any order is a valid answer) */
    public static function hashRows(array $cols, array $rows): string
    {
        $h = [];
        foreach ($rows as $r) {
            $h[] = md5(serialize($r));
        }
        sort($h);
        return md5(implode(',', $cols) . '|' . implode('', $h));
    }

    /** which columns differ (as sets of values per column); names only, never values */
    public static function diff(array $c1, array $r1, array $c2, array $r2): string
    {
        $o = 'rows ' . count($r1) . '/' . count($r2) . ($c1 !== $c2 ? ' columns differ' : '');
        if ($c1 === $c2) {
            $d = [];
            foreach ($c1 as $j => $n) {
                $x = array_map(fn($r) => serialize($r[$j] ?? null), $r1);
                $y = array_map(fn($r) => serialize($r[$j] ?? null), $r2);
                sort($x);
                sort($y);
                if ($x !== $y) {
                    $d[] = $n;
                }
            }
            $o .= ' columns:' . implode(',', array_slice($d, 0, 8));
        }
        return $o;
    }

    public static function fakeFallback(): void
    {
        if (self::$st) {
            self::$st['fake_fallback']++;
        }
    }

    /** generic cache tags Magento already cleans when the source data of a table changes */
    public static function tagsFor(array $tables): array
    {
        $t = [self::TAG];
        foreach ($tables as $x) {
            if (str_starts_with($x, 'eav_') || str_starts_with($x, 'catalog_eav_')) {
                $t[] = 'EAV';
                $t[] = 'EAV_ATTRIBUTE';
            } elseif ($x === 'store' || $x === 'store_group' || $x === 'store_website') {
                $t[] = 'store';
                $t[] = 'config_scopes';
                $t[] = 'CONFIG';
                $t[] = self::TAG_CFG;
            } elseif (str_starts_with($x, 'catalog_category')) {
                $t[] = 'cat_c';
            } elseif (str_starts_with($x, 'catalog_product') || str_starts_with($x, 'catalogrule') || str_starts_with($x, 'cataloginventory')
                || str_starts_with($x, 'review') || str_starts_with($x, 'rating')) {
                $t[] = 'cat_p';
            } elseif (str_starts_with($x, 'cms_block')) {
                $t[] = 'cms_b';
            } elseif (str_starts_with($x, 'cms_page')) {
                $t[] = 'cms_p';
            } elseif (str_starts_with($x, 'directory_country')) {
                // countries and regions change with a setup run only. Currency rates (directory_currency_rate) are saved
                // without any cache clean and core_config_data rows can hold secrets: both are never remembered
                $t[] = 'config_scopes';
                $t[] = 'CONFIG';
                $t[] = self::TAG_CFG;
            }
        }
        return array_values(array_unique($t));
    }

    /**
     * Entity tags (cat_p_N, cat_c_N) of the products or categories whose rows a remembered answer holds. Magento cleans these
     * on a save and after a reindex, so the answer goes even when the page that taught it does not show that entity.
     */
    public static function rowTags(array $cols, array $rows, array $tables, int $cap = 200): array
    {
        $pre = null;
        foreach ($tables as $x) {
            if (str_starts_with($x, 'catalog_product') || str_starts_with($x, 'catalogrule_product') || str_starts_with($x, 'cataloginventory')) {
                $pre = 'cat_p_';
                break;
            }
            if (str_starts_with($x, 'catalog_category')) {
                $pre = 'cat_c_';
            }
        }
        if ($pre === null) {
            return [];
        }
        $i = array_search($pre === 'cat_p_' ? 'product_id' : 'category_id', $cols, true);
        if ($i === false) {
            $i = array_search('entity_id', $cols, true);
        }
        if ($i === false) {
            return [];
        }
        $t = [];
        foreach ($rows as $r) {
            $v = $r[$i] ?? null;
            if ($v !== null && ctype_digit((string)$v)) {
                $t[$pre . $v] = 1;
                if (count($t) >= $cap) {
                    break;
                }
            }
        }
        return array_keys($t);
    }

    /**
     * Magento's config was cleaned (a config save calls System::clean(), which rewrites Magento's own config cache
     * instead of cleaning a tag): drop every pack that holds settings or store data. Runs in any area, also when passive.
     */
    public static function configCleaned(): void
    {
        try {
            ObjectManager::getInstance()->get(Pool::class)->get(Pool::DEFAULT_FRONTEND_ID)
                ->clean(\Magento\Framework\Cache\CacheConstants::CLEANING_MODE_MATCHING_ANY_TAG, [self::TAG_CFG]);
        } catch (\Throwable $t) {
            self::cleanFailed($t);
        }
        if (self::$i !== null) {
            // the rest of this request reads settings the normal way (its own pack writes are blocked by the clean stamp)
            self::$i->cfg = null;
            self::$i->cfgMiss = [];
            self::$i->dbStop = true;
        }
    }

    private static function cleanFailed(\Throwable $t): void
    {
        if (self::$i !== null) {
            self::fail($t);
        } else {
            self::logAny('error clean failed ' . get_class($t) . ' at ' . basename($t->getFile()) . ':' . $t->getLine());
        }
    }

    /**
     * Magento announced changed entities (event clean_cache_by_tags, the one that purges Varnish): packs carrying one of
     * these tags go, exactly when the pages go. Core's own handler cleans inside the block and collection cache types
     * only, which never reaches a pack; saves of models without cache tags of their own (reviews) rely on this.
     */
    public static function tagsCleaned(array $tags): void
    {
        try {
            $om = ObjectManager::getInstance();
            // never switched on: there are no packs (cachepack:off cleans them), so a save costs nothing extra
            if (!$tags || !is_file($om->get(DirectoryList::class)->getPath(DirectoryList::VAR_DIR) . '/' . self::DIR . '/' . self::ENABLED)) {
                return;
            }
            $f = self::findFront($om->get(Pool::class)->get(Pool::DEFAULT_FRONTEND_ID));
            if ($f === null) {
                return;
            }
            $in = $f->inner();
            if (count($tags) > self::MAX_CLEAN_TAGS) {
                $in->clean(\Magento\Framework\Cache\CacheConstants::CLEANING_MODE_MATCHING_TAG, [self::TAG]);
            } else {
                foreach ($tags as $t) {
                    $in->clean(\Magento\Framework\Cache\CacheConstants::CLEANING_MODE_MATCHING_TAG, [(string)$t, self::TAG]);
                }
            }
            self::bump($in);
            if (self::$i !== null) {
                self::$i->dbStop = true;
            }
        } catch (\Throwable $t) {
            self::cleanFailed($t);
        }
    }

    /** a new clean stamp; called after every clean of the default cache frontend, in any area */
    public static function bump(FrontendInterface $inner): void
    {
        try {
            $inner->save(bin2hex(random_bytes(8)), self::GEN, [], 86400);
        } catch (\Throwable $t) {
            self::cleanFailed($t);
        }
    }

    /**
     * The request turned out not to be what its path said: an admin under a custom path or domain, an API or cron entry
     * point in a subfolder, or a storefront page under the admin's path.
     */
    public static function areaSet(string $code): void
    {
        if ($code !== (self::$adm ? 'adminhtml' : 'frontend') && self::$state !== 2) {
            self::off('area');
        }
    }

    /** a cache type was cleaned by hand or by code (admin Cache Management, bin/magento cache:clean, an import): forget everything */
    public static function typeCleaned(): void
    {
        try {
            ObjectManager::getInstance()->get(Pool::class)->get(Pool::DEFAULT_FRONTEND_ID)
                ->clean(\Magento\Framework\Cache\CacheConstants::CLEANING_MODE_MATCHING_ANY_TAG, [self::TAG]);
        } catch (\Throwable $t) {
            self::cleanFailed($t);
        }
    }

    // ------------------------------------------------------------------ end of request: learn

    public static function shutdown(): void
    {
        $i = self::$i;
        self::$dbOn = false;
        if ($i === null || self::$state !== 1) {
            return;
        }
        $t0 = hrtime(true);
        try {
            $i->finish();
        } catch (\Throwable $t) {
            self::fail($t);
        }
        self::$st['finish_ms'] = (hrtime(true) - $t0) / 1e6;
    }

    private function typeNow(): ?string
    {
        $om = ObjectManager::getInstance();
        try {
            if ($om->get(\Magento\Framework\App\State::class)->getAreaCode() !== (self::$adm ? 'adminhtml' : 'frontend')) {
                return null;
            }
        } catch (\Throwable $t) {
            return null;      // area never set: nothing to learn
        }
        $req = $om->get(\Magento\Framework\App\RequestInterface::class);
        $fan = method_exists($req, 'getFullActionName') ? (string)$req->getFullActionName() : '';
        if ($fan === '' || str_starts_with($fan, '_')) {
            return null;
        }
        // Whoever is not signed in gets the sign-in screen under any admin address. Nothing is learned from it, so
        // made-up addresses cannot create packs.
        if (self::$adm && (str_starts_with($fan, 'adminhtml_auth_') || !isset($_COOKIE['admin']))) {
            return null;
        }
        return $fan . '|' . $om->get(\Magento\Store\Model\StoreManagerInterface::class)->getStore()->getCode();
    }

    /**
     * True when the default cache was cleaned since this request started (checked once, at the first write). Then
     * nothing is written: what this request read may be older than that clean, and writing it would put it back.
     */
    private function blocked(): bool
    {
        if (!$this->genChecked) {
            $this->genChecked = true;
            $this->noWrite = $this->fetchMany(['g' => self::GEN])['g'] !== $this->gen;
        }
        return $this->noWrite;
    }

    private function put(string $id, string $data, array $tags, string $what, int $life = self::TTL): void
    {
        if ($this->blocked()) {
            self::$st['writes']['blocked'] = 1;
            return;
        }
        $this->inner->save($data, $id, $tags, $life);
        self::$st['writes'][$what] = strlen($data);
    }

    /**
     * True when every table has a forget signal of its own: a cache tag Magento cleans whenever that table changes (see
     * tagsFor). An answer from any other table (tax rates, URL rewrites, an extension's own tables) is never remembered: a
     * change there cleans no tag, so nothing would tell the pack.
     */
    public static function signalled(array $tables): bool
    {
        foreach ($tables as $x) {
            if (count(self::tagsFor([$x])) < 2) {
                return false;
            }
        }
        return (bool)$tables;
    }

    /** tables whose every change cleans a generic cache tag (see tagsFor): attribute definitions, stores, countries */
    public static function settingsOnly(array $tables): bool
    {
        foreach ($tables as $x) {
            if (!preg_match('/^(eav_|catalog_eav_attribute$|store$|store_group$|store_website$|directory_country)/', $x)) {
                return false;
            }
        }
        return (bool)$tables;
    }

    /**
     * true when the page cache in front of the shop (Varnish) may hold this response: a GET answered as HTML with the
     * "public" Cache-Control header, which is what Magento sends for exactly those pages and what Varnish acts on.
     * With Magento's built-in page cache the shop itself answers "no-store", so nothing counts as held there and only
     * settings answers are remembered.
     */
    private function heldByPageCache(): bool
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            return false;
        }
        $cc = $ct = '';
        foreach (headers_list() as $h) {
            if (stripos($h, 'Cache-Control:') === 0) {
                $cc = strtolower($h);
            } elseif (stripos($h, 'Content-Type:') === 0) {
                $ct = strtolower($h);
            }
        }
        return str_contains($ct, 'text/html') && str_contains($cc, 'public');
    }

    /**
     * Entity tags (cat_p_N, cms_b_N, ...) of this response, from the X-Magento-Tags header Magento itself sends with a
     * held page. Blocks are never asked directly: a page fragment request builds blocks it never draws, and such a block
     * can fail hard when asked for its tags there (a product block of an extension looped until memory ran out).
     */
    private function identities(): array
    {
        foreach (headers_list() as $h) {
            if (stripos($h, 'X-Magento-Tags:') === 0) {
                return array_values(array_filter(array_map('trim', explode(',', substr($h, 15)))));
            }
        }
        return [];
    }

    private function finish(): void
    {
        $code = http_response_code();
        $type = $this->typeNow();
        self::$st['type_end'] = (string)$type;
        // learned from complete page answers only: a HEAD request has no body and is never held, a "not found" page
        // exists under any path
        if ($type === null || $code !== 200 || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
            return;
        }
        // a store named by cookie or parameter that Magento did not follow (unknown or inactive code): nothing is stored
        // under it, so made-up codes cannot create packs
        if ($this->want !== null && $this->want !== self::storeOf($type)) {
            return;
        }
        if ($this->type !== $type) {
            $this->put($this->id('PTR', $this->path), $type, [self::TAG], 'ptr', self::PTR_LIFE);
            if ($this->type !== null) {
                $this->list = null;
                $this->cfg = null;
                $this->db = [];
                $this->l3 = null;
            }
        }
        $this->learnP1($type);
        if ($this->cfgMiss || $this->type !== $type) {
            if ($this->type !== $type) {
                $this->cfg = $this->unpack('p2', $this->fetchMany(['x' => $this->id('P2', $type)])['x']);
            }
            $new = ($this->cfg ?? []) + $this->cfgMiss;
            if ($new !== $this->cfg) {
                $enc = ObjectManager::getInstance()->get(\Magento\Framework\Encryption\Encryptor::class);
                [$b, $life] = $this->life('p2');
                $this->put($this->id('P2', $type), $enc->encryptWithFastestAvailableAlgorithm(serialize($new + ['_b' => $b])),
                    [self::TAG, self::TAG_CFG, 'config_scopes', 'CONFIG'], 'p2', $life);
            }
        }
        if ($this->capture) {
            $this->learnP3($type);
        }
    }

    private function loadPart(string $kind, string $key): ?array
    {
        return $this->dec($this->fetchMany(['x' => $this->id($kind, $key)])['x']);
    }

    private function learnP1(string $type): void
    {
        if ($this->type !== $type) {
            $this->list = $this->loadPart('P1', $type);
        }
        $list = (is_array($this->list) && isset($this->list['a'], $this->list['c'])) ? $this->list : ['a' => [], 'c' => []];
        $a = $list['a'];
        $c = $list['c'];
        $na = [];
        $nc = [];
        foreach ($a as $id => $miss) {
            if (isset($this->hit[$id]) || isset($this->askedMissing[$id])) {
                $na[$id] = 0;
            } elseif (!isset($this->missing[$id]) && $miss + 1 < self::DROP_AFTER) {
                $na[$id] = $miss + 1;
            }
        }
        foreach ($this->hit as $id => $_) {
            if (isset($na[$id])) {
                continue;
            }
            if (isset($c[$id])) {
                if (count($na) < self::MAX_IDS) {
                    $na[$id] = 0;
                }
            } elseif (count($nc) < self::MAX_IDS) {
                $nc[$id] = 1;
            }
        }
        if ($na === $a && $nc === $c) {
            return;
        }
        $this->put($this->id('P1', $type), igbinary_serialize(['a' => $na, 'c' => $nc]), [self::TAG], 'p1');
    }

    /**
     * Learning record per key: [hash, visitors(<=3), urls(<=3), n, banned]. A key enters
     *  - the store-wide pack (class a) after n>=2 from >=2 visitors on >=2 page types,
     *  - the type pack (class b) after n>=2 from >=2 visitors on >=2 different paths of this page type,
     *  - the per-URL pack (class c) after n>=2 from >=2 visitors on this URL.
     * A visitor is a session; requests without a session cookie together count as one visitor.
     * A key whose answer ever differs is banned for good; a packed key whose answer differs on a capture request is evicted.
     */
    private static function seen(?array $r, string $h, string $vis, string $u): array
    {
        if ($r === null) {
            return [$h, [$vis], [$u], 1, (int)($h === 'X')];
        }
        if ($r[4]) {
            return $r;
        }
        if ($r[0] !== $h) {
            $r[4] = 1;
            return $r;
        }
        $r[3]++;
        if (!in_array($vis, $r[1], true) && count($r[1]) < 3) {
            $r[1][] = $vis;
        }
        if (!in_array($u, $r[2], true) && count($r[2]) < 3) {
            $r[2][] = $u;
        }
        return $r;
    }

    private function learnP3(string $type): void
    {
        $store = self::storeOf($type);
        if ($this->type !== $type) {
            $r = $this->fetchMany(['p3' => $this->id('P3', $type), 'l3' => $this->id('L3', $type),
                'p3g' => $this->id('P3G', $store), 'lg' => $this->id('LG', $store)]);
            $x = $this->unpack('p3', $r['p3']);
            $this->db = $x ?? [];
            $this->absent['p3'] = $x === null;
            $this->l3 = $this->dec($r['l3']);
            $x = $this->unpack('p3g', $r['p3g']);
            $this->dbg = $x ?? [];
            $this->absent['p3g'] = $x === null;
            $this->lg = $this->dec($r['lg']);
        }
        $held = $this->heldByPageCache();
        $L = $this->l3 ?? ['_n' => 0, 'k' => []];
        $G = $this->lg ?? ['_n' => 0, 'k' => []];
        $C = $this->l3c ?? ['_n' => 0, 'k' => []];
        $L['_n']++;
        $L['_h'] = $held ? ($L['_h'] ?? 1) : 0;      // stays 0 for this record's lifetime once a response was not held
        $G['_n']++;
        $C['_n']++;
        $uh = substr(md5($this->url), 0, 8);       // exact URL (path + query)
        $ph = substr(md5($this->path), 0, 8);      // path only: query variants of one page are one path here
        $th = substr(md5($type), 0, 6);
        $db = $this->db;
        $dbg = $this->dbg;
        $dbc = $this->dbc;
        $chg = $chgg = $chgc = false;
        // entity tags (cat_p_N, cat_c_N, cms_b_N, ...) of every page that taught the pack: Magento cleans these on a save
        // A page the full page cache may not hold (cart, checkout, account, cart data call) names no entity tags, so nothing
        // tells its pack that a product, price, stock or rule changed. On such a request only answers from settings tables
        // (cleaned by their own generic tags) are learned; shop data is read from the database every time.
        $ids = $this->identities();
        // No tag is ever left out silently. A page with more tags than a pack may carry, or a record whose tag list is
        // full, teaches no shop data on this request (settings answers do not depend on page tags).
        $teach = $held && count($ids) <= self::MAX_TAGS;
        if (!$teach) {
            $ids = [];
        }
        $addT = function (array &$rec, int $cap) use ($ids, &$teach): bool {
            $t = $rec['_t'] ?? [];
            $n = count($t);
            foreach ($ids as $x) {
                if (!isset($t[$x]) && count($t) >= $cap) {
                    $teach = false;
                    break;
                }
                $t[$x] = 1;
            }
            $rec['_t'] = $t;
            return count($t) !== $n;
        };
        if ($addT($L, 2000)) {
            $chg = $chg || (bool)$db;
        }
        if ($addT($G, 3000)) {
            $chgg = $chgg || (bool)$dbg;
        }
        foreach ($this->obs as $k => [$h, $cols, $rows, $tables]) {
            foreach (['g' => &$dbg, 't' => &$db, 'c' => &$dbc] as $w => &$pack) {
                if (isset($pack[$k]) && self::hashRows($pack[$k][0], $pack[$k][1]) !== $h) {
                    unset($pack[$k]);
                    $this->note('evict', ['g' => 'P3g', 't' => 'P3', 'c' => 'P3c'][$w], 'tables ' . implode(',', $tables));
                    if ($w === 'g') {
                        $chgg = true;
                        if (isset($G['k'][$k])) {
                            $G['k'][$k][4] = 1;
                        }
                    } elseif ($w === 't') {
                        $chg = true;
                        if (isset($L['k'][$k])) {
                            $L['k'][$k][4] = 1;
                        }
                    } else {
                        $chgc = true;
                        if (isset($C['k'][$k])) {
                            $C['k'][$k][4] = 1;
                        }
                    }
                }
            }
            unset($pack);
            if (!self::signalled($tables) || (!$teach && !self::settingsOnly($tables))) {
                continue;
            }
            // an answer naming more products or categories than it can carry tags for is not remembered
            if (count(self::rowTags($cols, $rows, $tables, self::MAX_ROW_TAGS + 1)) > self::MAX_ROW_TAGS) {
                continue;
            }
            if (isset($G['k'][$k]) || count($G['k']) < 3 * self::MAX_KEYS) {
                $G['k'][$k] = self::seen($G['k'][$k] ?? null, $h, $this->visitor, $th);
            }
            if (isset($L['k'][$k]) || count($L['k']) < self::MAX_KEYS) {
                $L['k'][$k] = self::seen($L['k'][$k] ?? null, $h, $this->visitor, $ph);
            }
            $g = $G['k'][$k] ?? null;
            $r = $L['k'][$k] ?? null;
            if ($g && !$g[4] && !isset($dbg[$k]) && $g[3] >= 2 && count($g[1]) >= 2 && count($g[2]) >= 2) {
                $dbg[$k] = [$cols, $rows, $tables];
                $chgg = true;
                if (isset($db[$k])) {
                    unset($db[$k]);
                    $chg = true;
                }
            } elseif ($r && !$r[4] && !isset($dbg[$k]) && !isset($db[$k]) && $r[3] >= 2 && count($r[1]) >= 2 && count($r[2]) >= 2) {
                $db[$k] = [$cols, $rows, $tables];
                $chg = true;
            }
            if (isset($dbg[$k]) || isset($db[$k])) {
                if (isset($dbc[$k])) {
                    unset($dbc[$k]);
                    $chgc = true;
                }
            } elseif ($this->perUrl) {
                if (isset($C['k'][$k]) || count($C['k']) < self::MAX_KEYS) {
                    $C['k'][$k] = self::seen($C['k'][$k] ?? null, $h, $this->visitor, $uh);
                }
                $q = $C['k'][$k] ?? null;
                if ($q && $q[4] && isset($dbc[$k])) {
                    unset($dbc[$k]);
                    $chgc = true;
                }
                if ($q && !$q[4] && !isset($dbc[$k]) && $q[3] >= 2 && count($q[1]) >= 2) {
                    $dbc[$k] = [$cols, $rows, $tables];
                    $chgc = true;
                }
            }
        }
        $tagsOf = function (array $pack): array {
            $t = [self::TAG];
            $own = [];
            foreach ($pack as $e) {
                $t = array_merge($t, self::tagsFor($e[2]));
                $own += array_flip(self::rowTags($e[0], $e[1], $e[2], self::MAX_ROW_TAGS));
            }
            return array_values(array_unique(array_merge($t, array_keys($own))));
        };
        $L['_p'] = $db ? 1 : 0;
        $G['_p'] = $dbg ? 1 : 0;
        $C['_p'] = $dbc ? 1 : 0;
        $chg = $chg || ($db && ($this->absent['p3'] ?? true));
        $chgg = $chgg || ($dbg && ($this->absent['p3g'] ?? true));
        $chgc = $chgc || ($dbc && ($this->absent['p3c'] ?? true));
        $this->put($this->id('L3', $type), igbinary_serialize($L), [self::TAG], 'l3');
        $this->put($this->id('LG', $store), igbinary_serialize($G), [self::TAG], 'lg');
        if ($chg) {
            [$b, $life] = $this->life('p3');
            $this->put($this->id('P3', $type), igbinary_serialize($db + ['_b' => $b]), array_values(array_unique(array_merge($tagsOf($db), array_keys($L['_t'] ?? [])))), 'p3', $life);
        }
        if ($chgg) {
            [$b, $life] = $this->life('p3g');
            $this->put($this->id('P3G', $store), igbinary_serialize($dbg + ['_b' => $b]), array_values(array_unique(array_merge($tagsOf($dbg), array_keys($G['_t'] ?? [])))), 'p3g', $life);
        }
        if (!$this->perUrl) {
            return;
        }
        $this->put($this->id('L3C', $this->url), igbinary_serialize($C), [self::TAG], 'l3c');
        if ($chgc) {
            [$b, $life] = $this->life('p3c');
            $this->put($this->id('P3C', $this->url), igbinary_serialize($dbc + ['_b' => $b]), array_values(array_unique(array_merge($tagsOf($dbc), $ids))), 'p3c', $life);
        }
    }
}
