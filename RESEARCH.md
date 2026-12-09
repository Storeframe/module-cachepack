# Cachepack: how it works, and what was investigated

The README says what the module is for and how to switch it on. This file holds the rest: which
ideas were looked at, what was measured, what worked, what did not, and how the module that came
out of it works.

| Part | What is in it |
|---|---|
| Summary: before and after | the whole story in one table |
| The road, in one table | every route that was taken, in order, and where it ended |
| Part 1: keeping PHP running | worker mode, a safe worker of our own, and starting each request from a warm copy |
| Part 2: making PHP itself faster | engine settings, the compile step, data as PHP files, and Rust |
| Part 3: what Magento already did, and where it stopped | finished and unfinished speed work in Magento and Mage-OS, read from the source and the public trackers |
| Part 4: small ideas, measured one by one | where the time goes, the cache and build ideas, and the waste fixes |
| Part 5: the page pack | what was built, how it works, and the faults found while proving it |
| Not proven | what nobody should assume |

## Summary: before and after

| | Before | After |
|---|---|---|
| A page that PHP has to build | Some hundreds of small cache reads, the whole configuration, and 60 to 200 database queries, one after the other | One read of a learned pack at the start; the rest only for what is new or personal |
| Server time of such a page | 165 to 510 ms | 10 to 55% less, depending on page, theme and extensions |
| Ideas tested one by one | Keeping cache data in shared memory, a file cache, a long-lived PHP, building less | None was large enough alone on a healthy system |
| What worked | | Taking the small repeated questions together, per page type: the page pack |
| What it does not do | | Nothing for pages the page cache already answers, or for the API. Admin pages only with their own switch |

## The road, in one table

The question never changed: how to make a page faster that PHP has to build. The answer changed five times.

| Step | Idea | What came out | Ended as |
|---|---|---|---|
| 1 | **Worker mode**: keep PHP and Magento running between requests, so the start-up is paid once | Fast for one visitor, but visitor data stayed in memory after the clean-up, and under load it used more processor time | Dropped as unsafe |
| 2 | **A safe worker**: keep PHP running, build every object fresh | Safe, and no faster than normal PHP | Dropped |
| 3 | **Fork after boot**: start Magento once, give every request a fresh copy of it | 9 to 97 ms faster on some pages, more processor time, failed against a real PHP pool | Dropped |
| 4 | **A faster PHP**: engine settings, a custom compile step, PHP engines and pieces in Rust | 5 to 8% from settings, inside the noise; no part of Magento large enough to rewrite | Dropped |
| 5 | **Read what Magento did itself**: finished and half-finished speed work upstream | Three features stop halfway: attribute caching, cache preloading, the configuration cache | Became the design of the pack |
| 6 | **Small fixes, one by one**: repeated work removed, cache data kept in shared memory or in files | Each one small; together 36 to 72 ms on a test shop, with open correctness questions | A few shipped as separate patches |
| 7 | **The page pack**: learn per page type what is always asked, read it in one trip | 10 to 55% less server time | This module |

The lesson that runs through all of it: Magento's cost on such a page is not one slow thing. A profile shows about 150 places, none above 6% of the page, and about a quarter of the time is waiting for the database and the cache. Nothing that attacks one place can win much. What can win is to take away the hundreds of small round trips together, and to do it without keeping any object alive between requests.

# Part 1: keeping PHP running

## Worker mode

In normal operation PHP starts from nothing for every request: it loads Magento's set-up, builds some thousands of objects, answers, and throws everything away. Worker mode (here with FrankenPHP and an existing community worker module for Magento) keeps the process and its objects alive and only resets what must not survive.

| Question | Answer |
|---|---|
| How much faster? | It saves the start-up, 30 to 50 ms per request. Small background calls 60% and more; pages of 300 ms 15 to 20% |
| Search and filter pages, where crawlers hit | 2 to 17% for one visitor, nothing with four visitors at once, and 15 to 35% more processor time per request |
| Under load, with the other improvements in place | Fewer pages per second on 6 of 8 page types, 6 to 126% more processor time per page |
| Is it safe? | No. See below |

The safety test: two single workers served the same 52 requests in opposite orders, and everything that survived the module's clean-up was compared. 2,607 shared objects survived. 79 differed between the two workers and 86 existed in one only. Among the survivors:

| What stayed in memory | What it still held |
|---|---|
| A checkout block helper | A customer: id, e-mail, last name, group |
| The request object and the admin path resolver | The last request with its cookie header |
| An observer of the persistent cart | A cart with its payment object |
| A cart item renderer | A cart item with totals and discount |
| A payment extension's cart plugin, the stock check | Cart ids already processed |
| The cart rule validator | A customer group id |
| The store manager and theme view models | The store view of the last request |

Data that stays is not yet data that is shown: the next request may overwrite it first. In 550 answers nobody was shown a name that was not their own. But in other runs one visitor got the home page of the wrong store view (1 request in 20), one cart ended three items short, and two requests answered with an unexplained redirect. A worker module relies on a reset for every object that holds state. On a plain shop with two payment extensions at least ten objects had none, and every new extension can add more. Other defects met on the way: the page cache was switched off without notice by the worker set-up, and the admin's two-factor login failed.

## A safe worker of our own

The opposite design: keep PHP running, but build every Magento object fresh for each request, and keep only a list of types proven to hold no state.

| Kept list | Result |
|---|---|
| Empty list | Safe: after each request 0 of the shop's objects were alive, checked over 48 pages and 1,000-request lifetimes. Gain: the start-up only, 5 to 10% on a page |
| Types that pass a dependency check (what a type receives) | No gain above the noise: these are small helpers that cost little to build |
| A wider list that gives the gain | About as fast as the community module, and not safe: a visible page difference, and a state check that flagged different types on each run |

The dependency check judges what a type receives, not what it stores. It passed four session storage types, the registry and the stock and price memo stores. The expensive objects are exactly the ones that carry visitor state. A larger gain needs a change in how Magento's core objects hold state, not a different worker loop. Compared with normal PHP plus the page pack, the safe worker was inside the noise on every page and used 0.5 to 10% more processor time.

## Fork after boot

Start Magento once, and give each request a fresh copy of the started process (a fork). Nothing has to be reset, because the copy is thrown away. It was tried four times in different forms. The best result was 9 to 97 ms on some pages with 2 to 39% more processor time per request. Against a real long-lived PHP pool with its caches on it failed every bar: one page faster, the others slower. PHP-FPM with a warm code cache already keeps most of what a fork would keep.

# Part 2: making PHP itself faster

## Engine settings and a compiler

| Idea | Result |
|---|---|
| JIT (tracing), profiler extensions unloaded, no file-change checks, file functions answered from the code cache | Together 5 to 8% on pages, with a noise of 5 to 20% between runs |
| A custom Magento compiler: turn the hot paths into flatter code at deploy time | Not built. The profile has about 150 owners of time, none above 6%, and 28% is waiting for the database and the cache |
| Preloading classes into the code cache | Conflicts with checking files for changes, which a shop that is edited live needs |

## Ideas from the compile step

Magento's `setup:di:compile` already turns the dependency set-up into PHP arrays. The question was what else could be prepared once, at deploy time.

| Idea | Result |
|---|---|
| Pre-merged program set-up per area, read as one file | Inside the noise; no effect at all in worker mode |
| Lazy creation of injected objects | Nothing: current releases already hand out lazy placeholders |
| Cache entries that only change with a deploy, written as PHP files into the code cache | Pages 8 to 17% faster and small calls 28 to 32% on one test shop, but a ceiling of about 20 ms, and configuration entries would lie decrypted on disk |
| The same idea as a published module (GraphCommerce FastBoot) | Its authors report a category page from 161 to 129 ms; not measured here |
| The admin's settings structure (a 7.9 MB entry, about 80 ms to unpack on the settings page) as a fast file | Not prototyped |
| The dependency set-up is copied in full on every request (4 to 5 ms), the view configuration is merged on every request (2.5 to 3.5 ms) | 1 to 2% each. The view configuration cache shipped as a separate patch |

## Rust

| Idea | Result |
|---|---|
| PHP engines written in Rust | 1.8 to 7 times slower than standard PHP |
| Replace the hottest pieces of Magento with Rust | Failed its pass mark: the ten best candidates are 14% of a page, and only 1 to 5% of that is PHP code that Rust could replace |
| A faster or multithreaded Redis-compatible server | Server time is 1 to 16 µs per command; the round trip is network and PHP handling |

# Part 3: what Magento already did, and where it stopped

Before building anything new, the public trackers and the source of Magento and Mage-OS were read for speed work that was started and not finished. Three features turned out to be the same three ideas as the pack, each stopped halfway. They were checked in the source of a current Mage-OS release.

| Feature in Magento | Where it stops | What the pack does with it |
|---|---|---|
| **Attribute caching** (`dev/caching/cache_user_defined_attributes`) | Off by default. Off: two queries per attribute, about 40 statements and 17 ms on a category page. On: still one cache entry per attribute | Remembered database answers: the attribute queries of a page type are one read |
| **Cache preloading** (`preload_keys`) | The list is fixed and global, written by hand, and the adapter loads the keys one at a time, so no round trip is saved. A category page makes 108 cache round trips, 26 ms | The list is learned per page type and fetched with one multi-get |
| **Configuration cache per scope** | Each scope's entry is the full merged configuration (about 155 KB), decoded whole, loaded several times per request; a page reads under 1% of it | Only the paths a page type reads are stored and loaded |

Open or merged work by others that was read and left alone, so that nothing is built twice. The numbers are the authors' own, not reproduced here:

| Topic | State when read |
|---|---|
| Loading every parent product only to get a cache tag on listing pages (875 to 461 queries on a filtered category) | Open pull requests in Magento and Mage-OS |
| The customer header block marked private since 2.4.8, so most pages fire one more uncached call | A one-line fix, unreviewed |
| Bulk rule and tier prices, lowest child price in one query, attribute text memo (200 queries to 1), used-products memo, persistent cart | Open pull requests |
| Layout cache key without per-product and per-category handles (fewer cache entries) | Merged upstream, not yet in the release that was read; a backport was tested and not shipped, because it ignored per-entity layout files |
| Page cache key built from the unstripped query on the built-in page cache | Fixed upstream |
| Stale cache with a second cache level, parallel generation, the state-reset framework | Present, but partly off by default, partly limited to GraphQL or to the commercial edition |
| The admin category tree counting products per category (266 queries to 5 on one catalogue) | Shipped as a separate patch |

Outside Magento, the nearest prior work to a learned pack is an object-cache plugin for WordPress that learns cache keys only.

# Part 4: small ideas, measured one by one

Every idea below aimed to make Magento's server side faster on requests that the full-page cache does not answer: admin pages, cart, checkout, private-content calls, and storefront cache misses. Each idea had a written prediction and pass bar before it was tested. Results are kept whether they passed or not.

Unless noted:
- Numbers come from a shop with many extensions: Mage-OS 3.6, PHP 8.4 with PHP-FPM, Redis, OpenSearch and Varnish.
- Tests ran on a separate copy of the shop's code. That copy was checked against the live shop and matched it within ±8%.
- Every comparison alternated the version without the change and the version with it, 20–30 times per page, and reports the median difference.
- An identical-versus-identical run moves by up to ±43 ms, so gains below that are noise.

> **Correction.** During these tests a diagnostic tool (`redis-cli MONITOR`) was accidentally left running against every Redis on the test shop, 21 listeners in all. Redis copies every command to each listener, which made each round trip about three times slower (0.19 ms instead of 0.06 ms). With the listeners removed, the same shop's home page dropped from 433 to 262 ms and search from 789 to 511 ms. **Every "Redis versus file cache" and "Redis versus APCu" gain below was measured against that slowed Redis and is overstated.** A clean re-run on another installation with a healthy Redis found the file cache only 0–28 ms faster on admin pages and API calls, with no measurable difference on storefront pages. The race fix for the file cache (tag index locking) is unaffected and still needed by any shop that runs on files.

## Where the time goes

Before building anything, we measured uncached requests one at a time:

| Page | Time to first byte | SQL queries | Cache reads | Files loaded |
|---|---|---|---|---|
| Home | 260 ms | 77 | 240 | 3,589 |
| Category | 510 ms | 191 | 239 | 4,496 |
| Product | 385 ms | 182 | 248 | 4,505 |
| Search | 499 ms | 201 | 251 | 4,491 |
| Cart | 329 ms | 107 | 172 | 4,742 |
| Private-content call | 165 ms | 61 | 86 | 3,453 |
| Admin product edit | about 770 ms | — | 173 | — |

What these numbers show:
- **PHP is the slow part.** It uses 3 to 7 times the database's CPU, and the database reads 99.99% of its data from memory.
- **No database index is missing:** 171 query shapes were checked with EXPLAIN.
- **The libraries are current:** Symfony 7.4/8.1, Monolog 3.12, Guzzle 7.15 and Composer 2.10.
- **Magento's own machinery is cheap.** Getting an object costs 0.1 µs, an event with no observer 0.4 µs, and plugin overhead is 2–5% of a page.
- **The cost is in repeated work.** On every request Magento fetches 27–124 cache entries that only change on a save, a cache clean or a deploy. It fetches them from Redis one network round trip at a time, and then unzips, decrypts and decodes each one again. (Corrected: the round trip measured here, about 0.2 ms, was the slowed Redis. A healthy Redis on the same hardware answers in 0.03–0.07 ms, so the round trips cost about a third of what this section first said.)
- **The Redis server itself answers in 1–16 µs.** The time is in the round trip and in PHP's handling of it, so a faster Redis (Valkey, Dragonfly) cannot help.

## Keeping the unchanging cache data ready

| Idea | Result | Kept? |
|---|---|---|
| **Keep the decoded entries in APCu (shared memory of all PHP workers), checked by one Redis stamp per request** | Re-run on a healthier server: 102–121% of the first saving. −50 to −212 ms per page, 20–47%, on the storefront and the admin. Product edit −205 ms, order view −140, category −156, private-content call −54. Faster in 24–30 of 30 pairs. An independent re-run landed within ±30% of the first. Output identical per store view. | **No (corrected).** The saving was measured against the slowed Redis and is overstated; not re-measured on a healthy Redis. The two correctness gaps below are also open |
| Magento's own two-level cache plus `preload_keys` | At most 38 ms, inside the noise. Mage-OS 3.6 routes caches through Symfony adapters: the two-level cache still reads one `:hash` key from Redis per entry, and `preload_keys` loads its keys one at a time on every request under PHP-FPM | No: it reached 14–36% of the APCu version (both measured on the slowed Redis) |
| Adobe's documented two-level cache configuration (`RemoteSynchronizedCache`) | On Mage-OS 3.6 it silently becomes a plain local file cache: 0 Redis commands. On a multi-server shop that breaks cache consistency with no error | No: the docs don't apply to Mage-OS 3.6 |
| Stock local file cache instead of Redis for the default cache | Pre-registered re-run, 30 pairs: saved 1.03–2.74× what the APCu version saved on every page (product edit −399 ms, category −290, home −155, private-content call −54). It sends 0 Redis commands per request; the APCu version still sends 7–138. A cache clean and a plain save from another process were both seen 10 of 10 times | **No (corrected).** These numbers are overstated. On another installation with a healthy Redis the gain was 0–28 ms on admin pages and API calls and nothing measurable on the storefront, which does not justify changing the cache backend. Stock file cache is also unsafe without the tag-index lock fix (released as storeframe/patch 249.0.18) |
| Settings compiled into PHP files at deploy, so OPcache serves them | Within noise of the APCu version | No: not needed |
| No compression of cache values | Unpacking costs 15–28 ms per page; the APCu copy already skips it | Folded into the APCu version |
| A native (C or Rust) faster decompressor or JSON reader | Not built; the APCu copy removes the work instead of speeding it up | No |

Two correctness gaps came out of the independent re-run, and the first one came back in the re-run (0 of 10). Both must be closed before the APCu version can ship:
- **A plain save from another process was not seen** by the web workers until the stamp moved: 20 of 20 tests served the old value. Clean and remove were correct, 60 of 60.
- **Old generations stay in APCu:** 48 MB after 45 stamp changes. With the default 32 MB of APCu, memory would overflow.

**How much of the gain is core.** About half the decoding work it removes is triggered by extensions rather than core: 29% core on category, 52% core on product edit, 30% core on the private-content call. On a shop with fewer extensions the gain will be smaller, roughly 30–50% of these numbers (ESTIMATED).

## Building less

| Idea | Result | Kept? |
|---|---|---|
| Lazy objects (PHP 8.4, shipped in Mage-OS 3.6 and switched off by a setting) | Constructors run 16–66% less often. Admin −59 to −81 ms, storefront within noise | Not switched on. Gain measured on the slowed Redis, probably inflated. A real page broke: an extension that stores a helper in a static property in its constructor returned 500 on its settings page. Needs a check per shop before it is switched on |
| Lazy objects together with the APCu cache | Close to additive on admin product edit, order view and dashboard (0.89–0.95); not on grid data or storefront | Noted |
| The admin footer's version check reads the version from `Composer\InstalledVersions` | The stock check builds a whole Composer instance and parses composer.lock on every admin page, even with the version check off. Where PHP may read `auth.json` it costs 56–104 ms per admin page; the fix answers in 0.1 ms with identical output in 7 states | Yes, as a core patch, not Cachepack: released as storeframe/patch 249.0.20 (3 December 2026), live on one staging shop. The saving was measured on the slowed Redis with a stand-in `auth.json` and has not been re-measured in a logged-in admin browser |
| Build page parts that are the same on every URL once (menus, footer, static blocks) | 10–25 ms, inside the noise | No |

## Keeping Magento warm

| Idea | Result | Kept? |
|---|---|---|
| Worker mode (FrankenPHP, measured earlier) | About 1.3× CPU per request, slower under load; resetting between requests costs 40–48 ms | No |
| Boot Magento once, fork a fresh copy for every request (no reset needed) | 9–97 ms faster (measured on the slowed Redis), but 2–39% more CPU per request. A later test against a real long-lived PHP pool with caches on failed every bar: one page 21% faster at one visitor, slower on 4 of 5 pages at 8 visitors. Stock core ties the biggest state (EAV config, admin menu, UI component definitions) to the request, session and store, so it cannot be kept warm. A first version served the wrong store view on multi-store shops | No |
| PHP engines written in Rust (measured earlier) | 1.8–7× slower than standard PHP | No |
| Threads or parallel work inside one request | The PHP build has no thread support; database and Redis calls block; OpenSearch fan-out would save at most about 10 ms | No |

## Other ideas that were looked at

| Idea | Why not |
|---|---|
| Websocket push for private content | The private-content call fired 83 times against 10,985 page views in 72 hours; there is no polling to replace |
| Newer PHP versions' faster functions | No built-in function shows up as a cost in the profiles |
| Load only the modules, plugins and observers a route needs (the server-side Rustpack idea) | That machinery costs 1–5 ms per page |
| A faster or multithreaded Redis-compatible server | Server time is 1–16 µs; the round trip (0.03–0.07 ms on a healthy Redis) is network and PHP handling, which a different Redis-compatible program does not change |
| ProxySQL or a query cache | The database is not the bottleneck |
| A separate PHP pool for crawlers on filtered-navigation pages | A capacity question rather than a speed question; outside this module |

## Waste fixes

Six places where a storefront page repeats work, each fixed in a side copy of a test shop:

| Fix | Alone | Note |
|---|---|---|
| Area code remembered per request | Inside the noise | |
| Database "still connected?" check skipped when quoting values | Inside the noise | Linked to an unexplained difference on the home page |
| Settings remembered per request | Inside the noise | Linked to the same difference |
| The country and region list cached instead of built on every page | The only one with an effect of its own: 26 to 34 ms to build | Shipped as a small module of its own |
| Settings of other stores and websites not loaded | Inside the noise | |
| Four small repeats, one of them at session start | Inside the noise | Touches visitor data |
| All six together | 36 to 72 ms per guest page, 16 to 33% less processor time | More than the parts explain; the reason was not found |

An independent review rejected the set as a whole: the speed was real, the correctness was not proven. Only the country and region list went further.

In the admin the same kind of work (remembering repeated queries and repeated unpacking within one request) made the product edit page 13 to 19% faster, but the query memo changed a storefront page, so it was not shipped. The product edit page spends most of its database time asking one question per linked product; grouping those was not built.

## How far this goes

Corrected: the first estimate here (20–47% of uncached server time) rested on the slowed Redis. On a healthy Redis the cache-backend ideas are worth about 5–15% on admin and API requests and nothing measurable on storefront pages. Rendering 100–200 blocks per page is untouched; that is where most of the remaining time goes. A purpose-built service that serves read-only storefront pages from data prepared ahead could be 10–100 times faster, but it would mean rebuilding themes and extensions for it. That is a different architecture, not a module.

## State after this research

- **No module was planned at that point.** Nothing above passed on a healthy shop with a gain large enough to build for.
- **Shipped from this research:** the file-cache tag-index lock, the view-configuration cache and the admin footer version check, as separate patches.
- **Stopped:** a cache for static content blocks, and two extension fixes found by the block profile.
- **Method lesson:** before any comparison, confirm the test shop's Redis has no `MONITOR` client and that its round trip matches a reference installation.

# Part 5: the page pack

## What was built

The ideas above each attacked one kind of small question (one cache read, one setting, one query). None was large alone. The module in this repository takes them together, per page type:

| Part | What it does | Why it can work where the single ideas did not |
|---|---|---|
| Cache entries | Learns the list of cache ids a page type reads and fetches them with one multi-get | Some hundreds of round trips become one |
| Settings | Learns the configuration paths a page type reads and loads only those | The full configuration is not unserialized for a page that reads a small part of it |
| Database answers | Remembers a SELECT answer that was identical for different visitors on separate requests | The repeated catalogue and attribute queries of a page are answered from one read |

## How the pack works

Per page type (route and store view) the module keeps a few entries in the shop's default cache. They are read at the start of a request, and anything missing takes Magento's normal path and is learned for the next time.

| Part | Learned | Used |
|---|---|---|
| P1 cache entries | The list of cache ids a page type reads | One multi-get at request start; the values are live, only the list is remembered |
| P2 settings | The configuration paths a page type reads | That subset is loaded instead of the whole configuration; stored encrypted like Magento's own configuration cache |
| P3 database answers | A SELECT answer that was identical for at least two visitors, on at least two requests and two pages | Answered from the pack, for at most one hour |

Rules that keep it correct:

- **What each part is worth.** On a shop with many extensions, signed-in customer, median of 15 interleaved rounds, without / default / with database answers: home 240 / 174 / 150 ms, category 330 / 300 / 266, product 372 / 328 / 253, search 390 / 294 / 323, cart 276 / 230 / 204, checkout 297 / 242 / 225, account 208 / 170 / 161. On a shop with few extensions database answers added 0 to 4 points.
- **The cache hook is not a plugin.** Up to 0.2.5 the "default" cache frontend was wrapped by an after-plugin on Magento's cache frontend factory. With Magento's standard interceptors and no compiled code, that stops every command with "Cache frontend 'default' is not recognized": the cache pool calls the factory while it has no frontend yet, the intercepted factory asks for the plugin list, the plugin list reads the cache, and the cache asks the same pool. It showed on first installs at `setup:upgrade`; compiled shops never take that path, and a shop that compiles its interceptors (plugins written into the generated classes) hides it too, which is where the plugin was first tested. The switch file did not help, because the plugin was registered either way. Since 0.2.6 the pool gets a small factory of the module's own as a constructor argument (`Cache\FrontendFactory`, extends the core factory, adds the wrapper to "default" only). Tested on a private copy of a shop with standard interceptors: 0.2.5 fails, 0.2.6 passes, both for a module that is already enabled and for one that is enabled halfway through the installer's steps; not compiled and compiled, the frontend chain is the same as before with Magento's own decorators in place; five page types served with the module off and on, check mode clean. Not run: a complete first install on a new server.
- **No class preference.** The database adapter and the system configuration type were first replaced by preference. Both are now around-plugins (on `query()` and `get()`), so another extension can replace either class without pushing the module out. Measured side by side on a shop that compiles its interceptors: within 0 to 12 ms per page of the preference version, switched off and on; check mode clean in both modes; a settings change is followed. Not measured: a shop with Magento's standard interceptors, where a plugin on a class also wraps its other public methods.
- **Self-check, and everything on by default.** One request in 50 runs in check mode and serves the real data; a difference drops every pack and counts as a strike, three strikes in 24 hours write a file that switches database answers off (or the whole module for a settings difference) until a person switches it on again. Proven with a planted fault: a test plugin below the module made country selects return no rows while the pack still held them. Three rounds: each difference was logged, packs were dropped, the third wrote the switch-off file and the status command showed the reason. Cache values (P1) are read fresh at every request start, so a difference there is a write during the request and is logged only. Admin with two signed-in admins at the same time, 60 requests, every one checked: no difference. Not covered: a fault on a page that gets little traffic takes long to meet a checked request; the one-hour limit is then the bound.
- **Database answers are optional.** They are remembered only with their own switch (`cachepack:answers-on`), off by default. The default is the two parts that know nothing about content: the learned cache id list and the settings subset. The rules below describe the optional part.
- **Only tables with a forget signal.** An answer is remembered only when every table in the query belongs to a family whose changes clean a cache tag in Magento: attributes, stores and settings, countries, categories, products with their rules, stock status and reviews, content blocks and pages. Tax rates, currency rates, URL rewrites, customer groups, rows of the configuration table and every extension's own tables have no such signal and are read fresh.
- **Never remembered:** cart, customer, order, session and stock tables, any query inside a transaction, any query with a time or random function, and a table that the same request wrote to.
- **Evicted for good:** an answer that differed between two requests of the same page.
- **Held and not held.** Only a response the page cache in front of the shop may hold (HTML, sent with a public Cache-Control header) teaches shop data. A page type that is not held (cart, checkout, account, private-content call) learns and is served settings answers only.
- **Forgetting follows Magento's own signals.** A remembered answer carries the `X-Magento-Tags` of the pages that taught it, the tags of the products and categories whose rows it holds, and a generic tag per table family. The module listens to the event that purges Varnish (`clean_cache_by_tags`) and drops every pack carrying one of the announced tags. A configuration clean drops every pack with settings. Any cleaned cache type drops every pack.
- **Nothing is written back after a clean.** Every clean of the default cache moves a stamp. A request reads the stamp at its start and again before its first write; if it moved, the request writes nothing.
- **One hour, counted from the first write.** A pack carries the time it was first written and ends one hour later, however often it was rewritten in between.
- **No tag is left out.** A page with more tags than a pack can carry, and an answer naming more products than it can carry tags for, teach nothing.
- **A bounded number of packs.** Parts per address exist only for addresses without a query string. A "not found" page, a HEAD request and a store code that Magento did not accept store nothing.
- **Fail safe.** Any error inside the module switches it off for the rest of the request. Without the switch file, outside production mode, in a long-running PHP worker, without Redis below the default cache or without igbinary, the module is passive.
- **Check mode** reads every answer the normal way as well and logs a difference by table and column name.

## What went wrong while proving it

| Fault found by the end-to-end test | Cause | Change |
|---|---|---|
| A cart kept an old price after a price change | Cart-type requests learned product rows, and nothing tells such a request that a product changed | Requests the page cache does not hold learn and are served settings answers only |
| A private-content call still remembered product rows with one extension set | It built a cacheable layout, which was taken as "held by the page cache" | Held is now read from what was sent: HTML with a public Cache-Control header |
| A page fragment (menu) answered with an error with one extension set | The module asked every layout block for its cache tags; a block the fragment never draws failed hard there | Tags are read from the X-Magento-Tags header only; blocks are never asked |
| A search page kept a product list after a product was disabled | The page that taught the answer no longer showed that product, so its tag was missing | A remembered answer also carries the tags of the products and categories whose rows it holds |
| A product page kept a price worked out with the old tax rate after the rate was changed | Tax rates clean no cache tag when they change, so nothing told the pack | Only tables with a forget signal of their own are remembered. Cost: about a third of the gain on home, product and search pages, none on category pages |
| Refreshing one cache type by hand left the packs in place | Only tags and configuration cleans were followed | Any cleaned cache type drops every pack |

**Admin pages.** With its own switch (off by default) the module also serves admin pages. The page type is the route, controller and action; the visitor is the admin session; nothing is learned without a signed-in session. No admin answer is held by a page cache, so only the cache id list, the settings subset and the country list apply. Tested on a Mage-OS 4.1 shop with few extensions, with a temporary admin: check mode over ten screens found no difference; ten screens were 2 to 20 percent faster (dashboard 221 to 177 ms, order grid data 184 to 150 ms, product edit 663 to 650 ms); a changed attribute label, attribute group name, store view name and a setting saved through the admin form showed at once with the module on, the same as off; an admin with a sales-only role got the same refusals with the module on and off; made-up admin addresses without a session created no entries. On a shop with many extensions (check mode over nine screens: no difference): dashboard 319 to 283 ms, product grid data 653 to 452 ms, settings page 257 to 184 ms, product edit 605 to 544 ms, the others 8 to 21 percent. Not tested: several admins working at once over hours, and an admin under its own domain or a custom path (there the module stays passive).

A later review read the module against the Mage-OS source and the published engineering guidelines, without running it. It found faults the end-to-end test had not triggered:

| Fault found by reading the source | Cause | Change |
|---|---|---|
| An approved review could leave an old review count in a pack, and Varnish then stored the page built from it | Magento cleans entity tags inside the block and collection cache types only; a review has no cache tag of its own, so nothing reached the pack | The module follows the event that purges Varnish and drops packs by the same tags |
| Currency rates were treated like settings | Rates are saved without any cache clean | Currency rates are never remembered |
| A request in flight could write a pack back after it was cleaned | Packs were written at the end of the request from the copy read at its start | A clean stamp, read at the start and before the first write |
| "At most one hour" was not enforced | Every rewrite of a pack renewed its lifetime | The lifetime counts from the first write |
| Tag lists were cut at a limit without notice | Fixed caps on tags per page and per pack | Over the limit nothing is taught |
| Admin under a custom path, and API or cron in a subfolder, were not recognised | The request was judged by its path alone | The engine goes passive as soon as Magento sets an area that is not the storefront |
| Anyone could create packs without end | Pack ids used the host name, any store cookie and any query string, and "not found" pages were learned | See "A bounded number of packs" |
| A HEAD request switched database answers off for its page type | A HEAD answer is never held by the page cache | HEAD requests teach nothing |
| Rows of the configuration table could be remembered unencrypted | The table was treated as a settings table | Never remembered |
| A failed clean left no trace when the engine was passive | The error was caught and dropped | It is logged |
| The package could be installed on Magento 2.4.8 | Version ranges one release too wide | Requires the 2.4.9 framework line |

Method of the end-to-end test: about twenty kinds of change made through Magento's own interfaces (prices, group price, customer group, name, stock, status, category, content block, page, attribute label, setting, the same setting under parallel load, tax rate, cart rule, coupon, catalogue rule, customer data); after each one every page of four kinds of visitor is built with the module on and off and compared, and one sweep runs in check mode. Page fragments that Varnish fetches separately are part of the page list; the first version of the test left them out and missed the menu fault.

# Not proven

- A real order placed by a person with the module on. The test never places orders.
- A week of real traffic. Every measurement here is a test run.
- Developer and default mode, the built-in page cache with shop data, a long-running PHP worker: the module is passive or limited there by design, not by proof that it could not work.
- Extensions that keep their own fast-changing tables and show them on cached pages without a cache tag.
- The numbers quoted from other authors in Part 3.
