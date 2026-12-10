# Cachepack: the research behind it

The README says what Cachepack does and how to switch it on. This file tells how it came to be:
which ideas were tried, what was measured, what failed, and why the module works the way it does.
It is written for developers who want to know what to trust before they run it on a shop.

**The question was always the same:** how do you make a Magento page faster when PHP has to build
it? That is every page the page cache (Varnish) cannot answer: the cart, the checkout, the account
pages, the admin, and any other page after a save purged it, after the page cache let it go, or the
first time it is asked for. Magento keeps one cached copy per customer context (customer group,
store, currency and the like), so signed-in customers get cached catalogue pages too; each context
pays its own build. Cachepack can only help a build of an address PHP built before (see "Repeat
builds of an address"): the first build of an address, and any build right after a cache clean or
a deploy, get nothing.

| Part | What it answers |
|---|---|
| [In short](#in-short) | the whole story in one table |
| [The road, in one table](#the-road-in-one-table) | every idea that was tried, in order, and where it ended |
| [Part 1: keeping PHP running](#part-1-keeping-php-running) | why worker mode and its variants were dropped |
| [Part 2: making PHP itself faster](#part-2-making-php-itself-faster) | why engine settings, compile tricks and Rust did not help |
| [Part 3: what Magento started and never finished](#part-3-what-magento-started-and-never-finished) | the three half-built features Cachepack finishes |
| [Part 4: small ideas, measured one by one](#part-4-small-ideas-measured-one-by-one) | where the time goes, and the ideas that were too small alone |
| [Part 5: how Cachepack works](#part-5-how-cachepack-works) | what the module does, the rules that keep it correct, and the bugs found while proving it |
| [What is solid, and what is not proven](#what-is-solid-and-what-is-not-proven) | what you can count on, and where to keep watch |

**How to read the numbers.** Every number here is a test run on a copy of a real shop, not a week
of real traffic. Each comparison switched between "without" and "with" 15 to 30 times per page and
reports the median. On the main test shop two identical runs can differ by up to 43 ms, so smaller
differences are noise.

**One measuring mistake, and how it is handled here.** For part of the research a diagnostic
command was left running against Redis on the test shop and made every cache trip about three
times slower (details in Part 4). Ideas that save cache trips looked far better than they were.
Every number measured that way has been removed from this file. Where the idea was measured again
on a healthy shop, that number is shown; where it was not, the table says so. The ideas themselves
stay, with the reason they were dropped.

## In short

| | Before | After |
|---|---|---|
| A page that PHP builds | Hundreds of small reads from the cache, the full configuration, and 60 to 200 database queries, one after the other | Three reads of a learned "pack" at the start; the rest only for what is new or personal |
| Server time of such a page | 208 to 390 ms on the shop measured in Part 5 (260 to 510 ms for the storefront pages in Part 4, about 770 ms for the admin product edit) | 17 to 38% less with everything on, on a Luma shop with many extensions. On a Hyva shop with few: 6 to 15% from cache entries and settings, plus 0 to 4 points from the query cache |
| Ideas tested one by one | Shared-memory cache, file cache, a long-running PHP, building less | None was big enough alone on a healthy shop |
| What worked | | Asking the small repeated questions together, per kind of page: the page pack |
| What it does not touch | | Pages the page cache already serves, the API, and form posts |

## The road, in one table

The road had seven stops. Every idea got a written prediction and a pass mark before it was
tested, and the failures are kept in this file.

| Step | Idea | What came out | Ended as |
|---|---|---|---|
| 1 | **Worker mode**: keep PHP and Magento running between requests, so start-up is paid once | Fast for one visitor. Under load it used more processor time, and visitor data stayed in memory | Dropped as unsafe |
| 2 | **A safe worker**: keep PHP running, but build every Magento object fresh | Safe, and no faster than normal PHP | Dropped |
| 3 | **Fork after boot**: start Magento once, give every request a fresh copy of it | Against a normal PHP-FPM pool with warm caches: one page faster, the others slower | Dropped |
| 4 | **A faster PHP**: engine settings, a custom compile step, Rust | 5 to 8% from settings, inside the noise; no part of Magento big enough to rewrite | Dropped |
| 5 | **Read what Magento did itself**: speed work that was started upstream | Three features each stopped halfway: attribute caching, cache preloading, the configuration cache | Became the design |
| 6 | **Small fixes, one by one**: repeated work removed, cache data kept closer | Each one small; together 36 to 72 ms, with open questions about correctness | A few shipped as separate patches |
| 7 | **The page pack**: learn what each kind of page always asks, fetch it in one trip | 17 to 38% less server time on a shop with many extensions | This module |

**The lesson behind all of it:** Magento's cost on such a page is not one slow thing. A profile
shows about 150 places that use time, none above 6% of the page, and about a quarter of the time
is spent waiting for the database and the cache. Fixing one place cannot win much. What can win
is removing the hundreds of small round trips together, without keeping any object alive between
requests.

# Part 1: keeping PHP running

**In one line:** faster for one visitor, but not safe for a shop with customers, and slower under
load.

## Worker mode

Normally PHP starts from nothing for every request: it loads Magento's set-up, builds some
thousands of objects, answers, and throws everything away. Worker mode (tested with FrankenPHP and
an existing community worker module for Magento) keeps the process and its objects alive and
resets only what must not survive to the next request.

| Question | Answer |
|---|---|
| How much faster? | It saves the start-up: 30 to 50 ms per request. Small background calls 60% and more, pages of 300 ms 15 to 20% |
| Search and filter pages, where crawlers hit | 2 to 17% faster for one visitor, nothing with four visitors at once, and 15 to 35% more processor time per request |
| Under load, with the other improvements in place | Fewer pages per second on 6 of 8 kinds of page, and 6 to 126% more processor time per page |
| Is it safe? | No. See below |

**The safety test.** Two single workers served the same 52 requests in opposite orders. Afterwards
everything that had survived the module's clean-up was compared: 2,607 shared objects survived, 79
of them differed between the two workers, and 86 existed in one worker only. Among the survivors:

| What stayed in memory | What it still held |
|---|---|
| A checkout block helper | A customer: id, e-mail, last name, group |
| The request object and the admin path resolver | The last request, with its cookie header |
| An observer of the persistent cart | A cart with its payment object |
| A cart item renderer | A cart item with totals and discount |
| A payment extension's cart plugin, the stock check | Cart ids already processed |
| The cart rule validator | A customer group id |
| The store manager and theme view models | The store view of the last request |

Data that stays in memory is not yet data that is shown: the next request may overwrite it first.
In 550 answers nobody saw a name that was not their own. But in other runs one visitor got the home
page of the wrong store view (1 request in 20), one cart ended three items short, and two requests
answered with a redirect nobody could explain.

A worker module needs a reset for every object that holds state. On a plain shop with two payment
extensions at least ten objects had none, and every new extension can add more. Two more problems
met on the way: the worker set-up switched the page cache off without telling anyone, and the
admin's two-factor login failed.

## A safe worker of our own

The opposite design: keep PHP running, but build every Magento object fresh for each request, and
keep only types that are proven to hold no visitor data.

| What was kept between requests | Result |
|---|---|
| Nothing | Safe: after each request none of the shop's objects were still alive, checked over 48 pages and runs of 1,000 requests. Gain: the start-up only, 5 to 10% on a page |
| Objects that pass a check of what they receive | No gain above the noise: these are small helpers that cost little to build |
| A wider list, big enough to give the gain | About as fast as the community module, and not safe: one page looked different, and a state check flagged different objects on every run |

**Why this cannot work:** a check of what an object *receives* says nothing about what it *stores*
later. The check passed four session storage classes, the registry and the stock and price memo
stores as "safe". The expensive objects are exactly the ones that carry visitor data. A real gain
would need a change in how Magento's core objects hold state, not a better worker loop. Compared
with normal PHP plus the page pack, the safe worker was inside the noise on every page and used 0.5
to 10% more processor time.

## Fork after boot

Start Magento once, then give each request a fresh copy of the started process (a fork). Nothing has
to be reset, because the copy is thrown away afterwards. Four versions were tried, and every one
cost more processor time per request (measured on the faulty set-up; not measured again). Against a real PHP-FPM pool with its caches warm it failed
every pass mark: one page 21% faster with one visitor, and 4 of 5 pages slower with eight visitors
at once. A first version also served the wrong store view on a shop with several stores. The reason:
PHP-FPM with a warm code cache (OPcache) already keeps most of what a fork would keep.

# Part 2: making PHP itself faster

**In one line:** no single part of Magento is slow enough for a faster engine or a rewrite to
matter.

| Idea | Result |
|---|---|
| Engine settings: the JIT (PHP compiling hot code at runtime), profiler extensions unloaded, no checks for changed files | Together 5 to 8% on pages, while two runs of the same thing differ by 5 to 20% |
| A custom Magento compiler that turns hot paths into flatter code at deploy | Not built: the time is spread over about 150 places, none above 6%, and 28% is waiting for the database and the cache |
| Preloading classes into PHP's code cache | Conflicts with checking files for changes, which a shop that is edited live needs |
| One pre-merged set-up file per area, prepared at deploy (Magento's `setup:di:compile` already does part of this) | Inside the noise |
| Creating injected objects only when first used | Mage-OS 3.6 has this behind a setting (PHP 8.4 lazy objects); see "Building less" in Part 4 |
| Cache entries that only change with a deploy, written as PHP files so the code cache serves them | 8 to 17% on pages and 28 to 32% on small calls on one test shop, but capped at about 20 ms, and configuration values would lie decrypted on disk |
| The same idea as a published module (GraphCommerce FastBoot) | Its authors report a category page from 161 to 129 ms; not measured here |
| The admin's settings structure (a 7.9 MB cache entry, about 80 ms to unpack on the settings page) as a fast file | Not prototyped |
| Two pieces of work repeated on every request: copying the full dependency set-up (4 to 5 ms) and merging the view configuration (2.5 to 3.5 ms) | 1 to 2% each. The view configuration cache shipped as a separate patch |
| PHP engines written in Rust | 1.8 to 7 times slower than standard PHP |
| Rewriting the hottest pieces of Magento in Rust | Failed its pass mark: the ten best candidates are 14% of a page, and only 1 to 5% of that is PHP code Rust could replace |
| A faster or multithreaded Redis-compatible server (Valkey, Dragonfly) | Redis itself answers in 1 to 16 µs per command; the time is the trip there and back and PHP's handling of it |

# Part 3: what Magento started and never finished

**In one line:** Magento and Mage-OS already contain the three ideas Cachepack is built on, each one
stopped halfway.

Before building anything, the source code and the public trackers of Magento and Mage-OS were read
for speed work that was started and not finished. These three were checked in the source of a
current Mage-OS release:

| Feature in Magento | Where it stops | What Cachepack does with it |
|---|---|---|
| **Attribute caching** (setting `dev/caching/cache_user_defined_attributes`) | Off by default. Off, it costs two queries per attribute: about 40 queries and 17 ms on a category page. On, it still reads one cache entry per attribute | The attribute questions of a page type become one read |
| **Cache preloading** (`preload_keys` in `env.php`) | The list of entries is written by hand and the same for every page, and Magento still loads them one at a time, so no round trip is saved. A category page makes 108 trips to the cache, 26 ms | The list is learned per kind of page and fetched in one trip |
| **The configuration cache** | Each store's entry holds the full configuration (about 155 KB), unpacked whole, several times per request, while a page reads under 1% of it | Only the settings a kind of page reads are stored and loaded |

Work by others that was read and left alone, so nothing is built twice. The numbers are the
authors' own and were not reproduced here:

| Topic | State when read |
|---|---|
| Listing pages loading every parent product only to get a cache tag (875 to 461 queries on a filtered category) | Open pull requests in Magento and Mage-OS |
| The customer header block marked private since 2.4.8, so most pages make one more uncached call | A one-line fix, not yet reviewed |
| Rule and tier prices in bulk, the lowest child price in one query, an attribute text memo (200 queries to 1), a memo for configurable children, persistent cart | Open pull requests |
| A layout cache key without per-product and per-category handles (fewer cache entries) | Merged upstream, not yet in the release that was read. A backport was tested and not shipped: it ignored layout files made for one product or category |
| The built-in page cache building its key from the raw query string | Fixed upstream |
| A stale-while-revalidate cache with a second level, parallel generation, the state-reset framework | Present, but partly off by default, partly only for GraphQL or for the commercial edition |
| The admin category tree counting products per category (266 queries to 5 on one catalogue) | Shipped as a separate patch |

The closest work outside Magento is an object-cache plugin for WordPress that learns which cache
keys a page uses. It learns keys only, no settings or query results.

# Part 4: small ideas, measured one by one

**In one line:** the time goes into hundreds of small repeated trips to the cache and the database,
and every idea that removed only one kind of trip was too small on a healthy shop.

These ideas all aimed at requests the page cache does not answer: admin pages, cart, checkout,
private-content calls (the small calls that fill in a signed-in customer's name and cart) and
storefront pages that are not cached yet. Each had a written prediction and pass mark before it was
tested.

Unless noted, the numbers come from a Luma shop with many extensions on Mage-OS 3.6, PHP 8.4 with
PHP-FPM, Redis, OpenSearch and Varnish. Tests ran on a separate copy of the shop's code, checked to
match the live shop within ±8%.

> **The measuring mistake.** During these tests a diagnostic command (`redis-cli MONITOR`) was
> left running against every Redis of the test shop: 21 listeners in all. Redis copies every
> command to each listener, so every trip to Redis became about three times slower (0.19 ms
> instead of 0.06 ms). With the listeners gone, the same shop's home page dropped from 433 to
> 262 ms and search from 789 to 511 ms. The numbers from that period are not in this file. The
> tables below show the result on a healthy shop where it was measured again, and say "not
> measured again" where it was not. Since then, every comparison starts by checking that the test
> shop's Redis is healthy and as fast as a reference shop.

## Where the time goes

Requests without any page cache, one at a time:

| Page | Time to first byte | Database queries | Cache reads | PHP files loaded |
|---|---|---|---|---|
| Home | 260 ms | 77 | 240 | 3,589 |
| Category | 510 ms | 191 | 239 | 4,496 |
| Product | 385 ms | 182 | 248 | 4,505 |
| Search | 499 ms | 201 | 251 | 4,491 |
| Cart | 329 ms | 107 | 172 | 4,742 |
| Private-content call | 165 ms | 61 | 86 | 3,453 |
| Admin product edit | about 770 ms | — | 173 | — |

What these numbers show:
- **PHP is the slow part, not the database.** PHP uses 3 to 7 times the database's processor time,
  and the database reads 99.99% of its data from memory.
- **No database index is missing.** 171 query shapes were checked with EXPLAIN.
- **The libraries are current.** Symfony 7.4/8.1, Monolog 3.12, Guzzle 7.15, Composer 2.10.
- **Magento's own machinery is cheap.** Getting an object costs 0.1 µs, an event with no observer
  0.4 µs, and plugins add 2 to 5% to a page.
- **The cost is repeated work.** On every request Magento fetches 27 to 124 cache entries that only
  change on a save, a cache clean or a deploy. It fetches them one trip at a time, then unpacks,
  decrypts and decodes each one again. A healthy Redis answers a trip in 0.03 to 0.07 ms, so the
  trips themselves cost about a third of what was first measured (see "The measuring mistake" above); the
  unpacking is the rest.
- **A faster Redis cannot help.** Redis itself answers in 1 to 16 µs; the time is in the trip and in
  PHP's handling of it.

## Keeping the unchanging cache data closer

| Idea | Result | Kept? |
|---|---|---|
| **Keep the unpacked cache entries in APCu** (shared memory that all PHP workers on one server can read), checked by one stamp in Redis per request | Looked large on the faulty set-up; not measured again. Its closest relative, the file cache below, gave little on a healthy shop | **No.** Two correctness gaps are open (below) |
| Magento's own two-level cache plus `preload_keys` | Inside the noise (measured on the faulty set-up; not measured again). Mage-OS 3.6 still reads one Redis key per entry and loads the preload keys one at a time, so no trip is saved | No |
| Adobe's documented two-level cache set-up (`RemoteSynchronizedCache`) | On Mage-OS 3.6 it silently becomes a plain local file cache with no Redis at all. On a shop with several servers that breaks cache consistency without an error | No: the documentation does not apply to Mage-OS 3.6 |
| Magento's local file cache instead of Redis | On a healthy shop: 0 to 28 ms faster on admin pages and API calls, no difference on storefront pages | **No**: too small to change the cache backend for. The test did find a race in the file cache that loses tag updates; that fix shipped as a separate patch (a lock on the tag index) |
| Settings compiled into PHP files at deploy | No better than the APCu idea (measured on the faulty set-up; not measured again) | No |
| No compression of cache values | Unpacking costs 15 to 28 ms per page; the APCu idea already skipped it | Folded into the APCu idea |
| A faster unpacker or JSON reader written in C or Rust | Not built: removing the work beats speeding it up | No |

The two open gaps of the APCu idea: a plain save from another process was not seen by the web
workers until the stamp moved (20 of 20 tests served the old value), and old copies stayed in APCu
(48 MB after 45 stamp changes, more than the default 32 MB). About half of the work it removed was
caused by extensions rather than core, so on a shop with few extensions the gain would be smaller
(an estimate, not measured).

## Building less

| Idea | Result | Kept? |
|---|---|---|
| Lazy objects (PHP 8.4, in Mage-OS 3.6 behind a setting): build an object only when it is first used | Constructors ran 16 to 66% less often. Speed not measured again on a healthy shop | Not switched on. One extension broke: it stores a helper in a static property in its constructor, and its settings page returned an error 500. Needs a check per shop |
| The admin footer's version check | It builds a whole Composer instance and reads composer.lock on every admin page, even with the check off. Reading the version another way takes 0.1 ms with the same output | Shipped as a separate core patch, not in Cachepack. Its saving per admin page was not measured again on a healthy shop |
| Building page parts that are the same on every page once (menus, footer, static blocks) | 10 to 25 ms, inside the noise | No |
| Threads or parallel work inside one request | PHP-FPM has no thread support, and database and Redis calls block; spreading OpenSearch calls would save at most about 10 ms | No |

## Other ideas that were looked at

| Idea | Why not |
|---|---|
| Pushing private content over a websocket | The private-content call fired 83 times against 10,985 page views in 72 hours: there was no polling to replace |
| Faster built-in functions in newer PHP versions | No built-in function shows up as a cost |
| Loading only the modules, plugins and observers a route needs | That machinery costs 1 to 5 ms per page |
| ProxySQL or a query cache | The database is not the bottleneck |
| A separate PHP pool for crawlers on filter pages | A capacity question, not a speed question |

## Waste fixes

Six places where a storefront page repeats work, each fixed in a side copy of a test shop:

| Fix | Alone | Note |
|---|---|---|
| The area code remembered per request | Inside the noise | |
| The database "still connected?" check skipped when quoting values | Inside the noise | Linked to an unexplained difference on the home page |
| Settings remembered per request | Inside the noise | Linked to the same difference |
| The country and region list cached instead of built on every page (26 to 34 ms) | The only one with an effect of its own | Shipped as a small module of its own |
| Settings of other stores and websites not loaded | Inside the noise | |
| Four small repeats, one of them at session start | Inside the noise | Touches visitor data |
| All six together | 36 to 72 ms per guest page, 16 to 33% less processor time | More than the parts explain; the reason was not found |

An independent review rejected the set: the speed was real, the correctness was not proven. Only
the country and region list went further. In the admin, the same kind of fix (remembering repeated
queries and repeated unpacking within one request) made the product edit page 13 to 19% faster, but
it changed a storefront page, so it was not shipped.

## Where this left the research

- **Nothing passed on a healthy shop with a gain worth a module.** The cache-backend ideas are worth
  about 5 to 15% on admin and API requests and nothing measurable on storefront pages.
- **Shipped as separate patches:** the file-cache tag-index lock, the view configuration cache and
  the admin footer version check.
- **Most of the remaining time is rendering** 100 to 200 blocks per page. A service that serves
  read-only storefront pages from data prepared ahead could be 10 to 100 times faster, but that
  means rebuilding themes and extensions for it: a different architecture, not a module.
- **What changed the direction:** each idea attacked one kind of small question. None was big
  enough alone. Taken together, per kind of page, they are. That became Part 5.

# Part 5: how Cachepack works

**In one line:** Cachepack learns, per kind of page, which questions always come with the same
answer, and fetches them in three trips at the start of the request. PHP still starts clean every
time; nothing is kept alive between requests.

## The three parts

A "kind of page" is the route and the store view, for example "product page, English store". For
each kind of page the module keeps a small pack in the shop's own default cache:

| Part | What it learns | How it is used | Why it helps |
|---|---|---|---|
| **Cache entries** | The list of cache ids this kind of page reads | All of them fetched in one trip at the start. Only the list is remembered; the values are always live | Hundreds of trips become one |
| **Settings** | The configuration paths this kind of page reads | Only those are loaded, not the full configuration. Stored encrypted, like Magento's own configuration cache | No unpacking of 155 KB to read under 1% of it |
| **Query cache** | Query results that came back identical for different visitors | Answered from the pack, for at most one hour | The repeated catalogue and attribute queries come from one read |

Anything not in the pack takes Magento's normal path and is learned for next time. A missing
pack costs speed only. A pack that is out of date is what the rules below and the self-check are
for. An old answer is most likely in the query cache, and lives at most one hour in the pack. A
page that the page cache stored from it keeps it for the page's own lifetime there (one day by
default in Magento), until the page is purged.

**The trips.** At the start of a request the module makes three trips to Redis: the page-type
pointer, the clean stamp and the per-address parts; then the parts of the page type; then the
listed cache entries. A request that learns something reads the clean stamp once more before it
writes. Only the trips are saved for the cache entries: their values are still read fresh and
unpacked on every request.

**What is on by default.** Nothing is served from a pack until `bin/magento cachepack:on`; the hooks still run, and every clean of the default cache writes the clean stamp. On a fresh install that one
command switches on all three parts, for the storefront and the admin. The query cache and admin
pages each have their own off switch (`cachepack:query-cache-off`, `cachepack:admin-off`); once used, it
stays in force when `cachepack:on` is run again.

**What each part is worth.** On a shop with many extensions, version 0.2.2, signed in as a customer
with every request sent straight to PHP past Varnish, median of 15 rounds, in milliseconds. Two
identical runs can differ by up to 43 ms, so of the query cache's gains only the 75 ms on product
pages is clear; its 9 to 34 ms on home, category, cart, checkout and account are within the noise:

| Page | Without | Cache entries and settings only | All three parts |
|---|---|---|---|
| Home | 240 | 174 | 150 |
| Category | 330 | 300 | 266 |
| Product | 372 | 328 | 253 |
| Search | 390 | 294 | 323 (within the 43 ms noise) |
| Cart | 276 | 230 | 204 |
| Checkout | 297 | 242 | 225 |
| Account | 208 | 170 | 161 |

On a Hyva shop with few extensions, cache entries and settings gave 6 to 15%, and the query cache added
0 to 4 percentage points.

## The rules that keep it correct

**What it never remembers**
- Cart, customer, order and session data, stock quantities and reservations. The in-stock or
  out-of-stock index is kept like other product data and forgotten when Magento cleans that
  product's tag.
- Any query inside a transaction, any query with a time or random function, and any table the same
  request wrote to.
- Tables that are not on the module's list of tables with a forget signal (by name prefix:
  `catalog_product`, `catalog_category`, `catalogrule`, `cataloginventory` without the stock items,
  `eav_`, `catalog_eav_`, `review`, `rating`, `cms_block`, `cms_page`, `directory_country`, and the
  store tables): tax rates and currency rates, which clean no cache tag when they change; URL
  rewrites, where a rewrite saved on its own cleans the tags of its product, category or page but
  bulk writes (on a product or category save, an import) clean none of their own and no tag covers
  the whole table; customer groups; rows of the configuration table; and every other table. An
  extension's table whose name starts with one of those prefixes is treated like Magento's own.
- On pages the page cache does not hold (cart, checkout, account, private-content calls): no shop
  data at all, only cached results from settings tables (attribute definitions, stores, countries). A page counts as "held" only when it was sent as HTML with a public
  Cache-Control header.

**When it forgets**
- When Magento tells Varnish to drop pages. A cached query result carries the cache tags of the pages
  that taught it and of the products and categories it holds. The module listens to the same event
  that purges Varnish (`clean_cache_by_tags`) and drops every pack with one of those tags.
- When a cache type is cleaned or refreshed: every pack goes. A configuration clean drops every pack
  with settings.
- After one hour, counted from the first write, however often the pack was rewritten. A page the
  page cache stored from it is not part of that hour.
- When the same page got two different answers for the same question: that answer is not
  remembered again until the module forgets everything (a cache type clean, a self-check strike,
  `cachepack:on` or `cachepack:off`), or the page goes an hour without learning.

**When it does nothing**
- Outside production mode, without Redis under the default cache or without the igbinary extension,
  in a long-running PHP worker, and without the switch file. These are the only conditions checked:
  Varnish, PHP-FPM and the Redis eviction policy are not. An `allkeys-*` policy can evict the tag
  lists, and a pack whose tag list was evicted misses its clean; use `noeviction`, a `volatile-*`
  policy or a Redis of its own for the cache.
- On a server without the switch file. The switch files and the self-check's files live in each
  server's own `var/cachepack/`, while the packs are shared in Redis: a deploy that replaces `var/`
  switches that server off silently, a save on a server without the switch file does not drop
  packs by tag, and a self-check switches a part off on its own server only.
- For the API, form posts, cron and the command line. The admin is served when it is reached
  under the admin path set in env.php (`backend/frontName`); an admin under any other path stays
  passive.
- When a request started before a cache clean: every clean moves a stamp, and a request that sees
  the stamp moved writes nothing.
- When a page has more tags than a pack can carry, for "not found" pages, HEAD requests and
  unknown store codes.
- An address with a query string (filters, paging, search) only uses what is shared by its kind of
  page; it never gets answers of its own.
- After any error inside the module: it switches itself off for the rest of that request, and the
  page is built the normal way.

## The self-check

One request in 50 is answered the slow way on purpose, and what the pack held is compared with the
real data. A difference drops every pack and counts as a strike. Three strikes in 24 hours write a
file that switches the query cache off (or the whole module, for a settings difference) until a
person switches it on again. `cachepack:status` shows why.

This was proven with a planted fault: a test plugin made country queries return no rows while the
pack still held them. Each of the three rounds was logged and dropped the packs; the third switched
the query cache off. With two admins signed in at the same time, 60 requests, every one checked:
no difference.

The limit: a fault on a page with little traffic takes long to meet a checked request. Then the
one-hour limit is the bound. There is also a check mode that reads every answer the normal way as
well and logs any difference by table and column.

## How it hooks into Magento

Plugins, one observer and one constructor argument: no class preference, no core file changed,
no database table added. Two changes came after the first releases:

- **No class preferences (0.2.4).** The database adapter and the configuration type were first
  replaced with class preferences. Both are now around-plugins (on `query()` and `get()`), so
  another extension can still replace those classes. On a shop that compiles its plugins into the
  generated classes, the speed stayed within 0 to 12 ms per page and check mode stayed clean. Not
  measured: a shop with Magento's standard, uncompiled plugin code.
- **A first install stopped with "Cache frontend 'default' is not recognized" (fixed in 0.2.6).**
  Up to 0.2.5 the default cache was wrapped by a plugin on Magento's cache factory. Without compiled
  code, that plugin made the factory ask the cache for its plugin list while the cache was still
  being built. It showed on first installs at `setup:upgrade`; compiled shops never take that path,
  which is why the earlier tests missed it. Since 0.2.6 the module hands the cache pool a small
  factory of its own instead. Tested on a copy of a shop without compiled code: 0.2.5 fails, 0.2.6
  passes, both for a module that was already on and one switched on halfway through the installer.
  Not yet run: a complete first install on a new server.

## Repeat builds of an address (0.2.9)

The kind of a page is known only after Magento routed the request, so the module keeps a note per
page address (path, without the query string) that names the kind, and loads that kind's parts at
the start of the next build. Up to 0.2.8 the note lived one hour, and an address used the query
cache's answers only from its fifth build: it first had to learn its own answers four times, and
while it learned it was served nothing.

On a large production shop behind Varnish, 42,203 page requests reached PHP in one day, 42,183 of
them for different paths (mostly crawled filter pages with the filters in the path). Such a page is
built again when Varnish lets it go, after a day by default, long after a one-hour note is gone.

Since 0.2.9 the note lives two days, and an address that is still learning its own answers is
served the answers its kind has already proven; everything else it asks is read from the database
and learned as before. The answers of the address itself still wait for its fifth build.

| Check (staging copy of that shop, builds past Varnish, the category kind learned first) | 0.2.8 | 0.2.9 |
|---|---|---|
| Database queries of a new category address, builds 1 to 6 | 188, 184, 184, 184, 66, 66 | 128, 78, 78, 78, 53, 53 |
| The same for a second address | 108, 104, 104, 104, 45, 45 | 172, 107, 107, 107, 60, 60 |
| Check mode over 32 builds (8 addresses, 4 builds each) | | no difference |
| Store switch by parameter and cookie, three stores, 6 builds each | right store every time | right store every time |
| Life and size of one note in Redis | 1 hour | 2 days; about 350 bytes with its tag entry |

The addresses differ between the two columns (an address learned once cannot be new again), so the
rows compare the shape, not the totals: the drop now comes with the second build instead of the
fifth. On the shop above, two days of notes are at most about 85,000 keys, some 30 MB of Redis.
The first build of an address gets nothing, and so does every build after a cache clean or a deploy,
which drop the notes. Guessing the kind of a page before routing would need rules about paths, which
this module does not have.

## Bugs found while proving it

**The end-to-end test.** About twenty kinds of change were made through Magento's own screens:
prices, group price, customer group, name, stock, status, category, content block, page, attribute
label, a setting (also under parallel load), tax rate, cart rule, coupon, catalogue rule and
customer data. After each one, every page was built for four kinds of visitor with the module on
and off and compared, and one round ran in check mode. Page fragments that Varnish fetches
separately are part of the page list; the first version of the test left them out and missed the
menu bug below.

| Bug | Cause | Fix |
|---|---|---|
| A cart kept an old price after a price change | Cart pages had learned product data, and nothing tells a cart request that a product changed | Pages the page cache does not hold learn settings only |
| A private-content call still remembered product data with one set of extensions | It built a cacheable layout, which counted as "held by the page cache" | "Held" is now read from what was actually sent: HTML with a public Cache-Control header |
| The menu fragment answered with an error with one set of extensions | The module asked every layout block for its cache tags, and a block the fragment never draws failed | Tags are read from the page's `X-Magento-Tags` header only; blocks are never asked |
| A search page still listed a product after it was disabled | The page that taught the answer no longer showed that product, so its tag was missing | A cached query result also carries the tags of the products and categories it holds |
| A product page kept a price with the old tax rate | Tax rates clean no cache tag when they change | Only tables that report their changes are remembered. Cost: about a third of the gain on home, product and search pages, none on category pages |
| Refreshing one cache type by hand left the packs in place | Only tag and configuration cleans were followed | Any cleaned cache type drops every pack |

**Reading the source.** After the tests were green, the module was read against the Mage-OS source
without running it. That found bugs no test had triggered:

| Bug | Cause | Fix |
|---|---|---|
| An approved review could leave an old review count in a pack, and Varnish then stored the page built from it | A review has no cache tag of its own, so nothing reached the pack | The module follows the same event that purges Varnish |
| Currency rates were treated like settings | Rates are saved without any cache clean | Currency rates are never remembered |
| A request could write a pack back right after a clean | Packs were written at the end of the request from what it read at the start | A clean stamp, read at the start and again before the first write |
| "At most one hour" was not enforced | Every rewrite renewed the lifetime | The lifetime counts from the first write |
| Tag lists were silently cut at a limit | Fixed caps on tags per page and per pack | Over the limit, nothing is learned |
| An admin on a custom path, and API or cron in a subfolder, were not recognised | The request was judged by its address alone | The module goes passive as soon as Magento sets an area other than the storefront |
| Anyone could create packs without end | Pack ids used the host name, any store cookie and any query string, and "not found" pages were learned | See "When it does nothing" |
| A HEAD request switched the query cache off for its kind of page | A HEAD answer is never held by the page cache | HEAD requests teach nothing |
| Rows of the configuration table could be remembered unencrypted | The table was treated as a settings table | Never remembered |
| A failed clean left no trace while the module was passive | The error was caught and dropped | It is logged |
| The package could be installed on Magento 2.4.8 | Version ranges one release too wide | Requires the 2.4.9 framework line |

**Security review (0.2.8).** A review on 2026-12-10 found one more way to create packs without end:

| Bug | Cause | Fix |
|---|---|---|
| A valid `___store` with a made-up `store` cookie opened a new set of packs per request (on a test shop, 10 such requests wrote 48 pack keys against 5 for 10 plain ones); Redis grows until it evicts, sessions too where they share it | The pack scope held the raw cookie, but the check before storing reads the cookie only when `___store` is absent | The scope is built from the one store code the check reads (`___store`, else the cookie), so every value a visitor sends in it is checked before anything is stored. A value that is not text (Magento also resolves an array form) counts as a store that does not exist, so nothing is stored for it either. Packs are learned once again after the update |

## Admin pages

No admin page comes from a page cache, so PHP builds every one. A screen is recognised by its
route, controller and action (addresses carry a secret key and record ids); nothing is learned
without a signed-in admin. Only the cache entry list, the settings
and cached results from settings tables (attribute definitions, stores, countries) apply; no other
query results.

| Shop | Check mode | Speed |
|---|---|---|
| Mage-OS 4.1, Hyva, few extensions | Ten screens, no difference | 2 to 20% faster: dashboard 221 to 177 ms, order grid data 184 to 150 ms, product edit 663 to 650 ms |
| Luma, many extensions | Nine screens, no difference | Dashboard 319 to 283 ms, product grid data 653 to 452 ms, settings page 257 to 184 ms, product edit 605 to 544 ms, the others 8 to 21% |

A changed attribute label, attribute group name, store view name and a setting saved in the admin
all showed at once with the module on, the same as off. An admin with a sales-only role got the
same refusals with the module on and off. Made-up admin addresses without a session created
nothing.

# What is solid, and what is not proven

| Area | Solid | Not proven, or may break |
|---|---|---|
| Carts, checkout, customers | Never remembered; read fresh on every request. No object survives between requests | No real order was placed with the module on |
| Prices and catalogue | Forgotten on the same signal that purges Varnish; tax and currency rates never remembered | An extension that keeps its own fast-changing data and shows it on cached pages without a cache tag. Varnish has the same blind spot |
| A wrong answer | One request in 50 checked; three differences in a day switch that part off | The check bounds how long a wrong answer lives in a pack (at most one hour); a page the page cache stored from it keeps it longer. It does not make one impossible. A page with little traffic is rarely checked |
| Other extensions | Plugins, one observer, one constructor argument: no class preference, no core file, no table. Any error and the page is built normally | Speed with Magento's standard, uncompiled plugin code; a complete first install on a new server |
| The admin | Check mode clean on two shops; role refusals unchanged | Several admins working for hours. An admin under a path other than the one in env.php is not served |
| Where it runs | Production mode, PHP-FPM, Redis with igbinary; in developer or default mode or a long-running worker it stays passive | Developer and default mode and a long-running PHP worker: passive by design, not proven unworkable. With Magento's built-in page cache it runs, but caches only results from settings tables; not measured |
| The numbers | Interleaved rounds, module on and off | A week of real traffic. The numbers quoted from other authors in Part 3 |
