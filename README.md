# Cachepack

Profile-guided prefetching for uncached page performance on Magento 2 and Mage-OS, storefront and admin: cart, checkout, account, pages rebuilt after the page cache let them go, and the admin panel. Learns what each page type needs and loads it in three trips at the start of the request, instead of hundreds of small calls. Tested on Luma and Hyvä storefronts and the admin.

**Status: experimental.** Read "Limits" before use. `cachepack:on` switches on everything, admin pages and the query cache included; each of those two has its own off switch.

## The problem

A shop is fast when a page comes ready-made from the page cache. It is slow when the server has to
build the page: the cart, the checkout and account pages always; any other page after a save
purged it, after the page cache let it go (one day by default), and the first time it is asked
for. Magento keeps one cached copy per customer context (customer group, store, currency and the
like), so signed-in customers get cached catalogue pages too, and each context pays its own build.

What Cachepack can help is a build of a page address PHP built before. The kind of page (product,
category, cart, ...) is only known once Magento has routed the request, so the module notes it per
address, for two days, and loads that kind's parts at the start of the next build. The very first
build of an address gets nothing, and neither does any build right after a cache clean or a deploy,
which drop every note. An address asked for once (a crawler walking filter combinations, say) is
never helped.

To build one page, Magento asks its cache and its database some hundreds of small questions, one
after the other. Most of them are the same on every request: which settings, which attributes,
which store, which menu.

## How it works

**Without Cachepack.** To build one page that the page cache cannot serve, Magento:

- reads its cache 86 to 251 times, one trip at a time; 27 to 124 of those are entries that only change
  on a save, a cache clean or a deploy, and it unpacks each one again;
- loads its whole configuration (about 155 KB) to read less than 1% of it;
- runs 60 to 200 database queries, one after the other.

Most of these get the same answer on every request.

**With Cachepack.** For each kind of page (home, category, product, cart, checkout, an admin
screen) the module keeps a *pack* with three parts:

| Part | What it holds | What it saves |
|---|---|---|
| Cache entries | The list of cache entries this kind of page always asks for | All of them come from Redis in one trip at the start of the request |
| Settings | Only the configuration values this kind of page reads | Loading and unpacking the full configuration |
| Query cache | Query results that came back identical for different visitors | Those queries are answered from the pack instead of the database |

Anything not in the pack takes Magento's normal path. A missing pack costs speed only. A pack
that is out of date is what the forget rules and the self-check below are for.

**Where the pack lives.** In Magento's own cache, in Redis. No new service and no database table.
When Magento's cache is cleaned, the packs go with it.

**It adapts on the fly.**

- **It learns.** After a kind of page was built a few times, its pack exists. A page address uses
  the cache entries and settings of its kind from its second build on, and the query cache's
  answers of its kind too; the answers of that one address come from its fifth build. It keeps relearning
  on a share of requests (at least 1 in 16), so a new extension or a changed theme is picked up by
  itself.
- **It forgets.** A save in the admin, a reindex or a cache refresh sends the signal Magento uses
  to purge Varnish. The module follows that signal and drops the matching packs; a cache clean
  drops all of them, and no pack lives longer than one hour. A page that was being built while the
  signal came writes nothing back. A page that the page cache stored while an answer was in a pack
  keeps that answer for its own lifetime in the page cache (one day by default in Magento), until
  the page is purged.
- **It checks itself.** See the self-check below.

**Where the time goes.** Of the time Magento spends on those cache entries, the Redis trips are
about a third; unpacking and decoding them again on every request is the rest. Cachepack saves
the trips only: the values are still fetched fresh and unpacked on every request. The settings part
saves unpacking the full configuration, and the query cache saves the skipped database queries.
At the start of a request the module makes three trips to Redis: the page-type pointer, the clean
stamp and the per-address parts; then the parts of the page type; then the listed cache entries.
A request that learns something reads the clean stamp once more before it writes.

The technical name is **profile-guided prefetching**: the idea behind profile-guided optimization
in compilers (watch real runs, then optimize for what really happens), applied to data instead of
code. The cache-entry and settings parts know nothing about products, prices or any other content,
so a new extension or a changed theme cannot confuse them.

**The query cache in detail.** A query result is kept, for at most one hour, but only after different visitors
got the identical answer, and only from tables whose changes Magento signals. The rule goes by the
start of the table name: `catalog_product`, `catalog_category`, `catalogrule`, `cataloginventory`
(not the stock items), `eav_`, `catalog_eav_`, `review`, `rating`, `cms_block`, `cms_page`,
`directory_country` (countries and regions) and the `store`, `store_group` and `store_website`
tables. An extension's own table whose name starts the same way is covered too. Carts, customers,
orders, stock quantities and reservations, tax rates, currency rates, URL rewrites and any other
table are always read fresh. A page that the page cache stored from such an answer keeps it for its
own lifetime there (one day by default in Magento), until the page is purged. This part works from
a fixed list of tables and rules, so it is the one part that can be wrong when an extension changes such a
table without telling Magento. Two things stand against that: the self-check below, and its own
switch (`cachepack:query-cache-off`).

**The self-check.** One request in fifty is answered the slow way on purpose: every remembered
answer is read again from the real source and compared, and the visitor gets the real one. A
difference is written to `var/log/cachepack.log` and everything remembered is dropped and learned
again. Three differences within 24 hours switch the part off: the query cache, or the whole module
when a setting differed. It stays off until a person runs `cachepack:query-cache-on` or `cachepack:on`.
`cachepack:status` shows it. The self-check does not make an old answer impossible. It limits how
long one can live, and it tells you.

The module adds no database table and changes no core file. Until it is switched on it keeps no
pack and serves nothing, but its hooks still run: a GET page request checks for the switch file, and
every clean of Magento's default cache writes a small clean stamp (`CACHEPACK_GEN`) to Redis. If
anything goes wrong inside it, the page is built the normal way.

## What it brings

Server time of a page that PHP builds, measured with version 0.2.2 on a Luma shop with many extensions
in production mode (median of 15 interleaved rounds). The test signed in as a customer and sent every
request straight to PHP, past Varnish, so each page was built every time. On a live shop Varnish
serves most home, category, product and search views; these numbers apply when it cannot (see "The
problem"). Cart, checkout and account pages are always built by PHP.

| Page | Without | With, query cache off | With (default) |
|---|---|---|---|
| Home | 240 ms | 174 ms | 150 ms |
| Category | 330 ms | 300 ms | 266 ms |
| Product | 372 ms | 328 ms | 253 ms |
| Search | 390 ms | 294 ms | 323 ms |
| Cart | 276 ms | 230 ms | 204 ms |
| Checkout | 297 ms | 242 ms | 225 ms |
| Account | 208 ms | 170 ms | 161 ms |

With everything on, the default, pages lost 17 to 38 percent of their server time. With the query
cache switched off it is 9 to 28 percent. Two identical runs on this shop can differ by up to 43 ms,
so only one gain of the query cache is clear: 75 ms on product pages. On home, category, cart,
checkout and account it added 9 to 34 ms, within that noise. On search the run with everything on
was slower, also within the noise. On a Hyva shop with few extensions the two
generic parts gave 6 to 15 percent and the query cache added 0 to 4 points.

The gain depends on the page, the theme and the extensions. Pages that come from the page cache
are not affected.

## Requirements

- Magento 2.4.9, or Mage-OS on the same framework line (`magento/framework` 103.0.9, such as Mage-OS 4.1).
  Magento 2.4.8 and the releases built on it are not supported.
- PHP 8.3 to 8.5 with the `igbinary` extension, running as PHP-FPM
- The default cache on Redis, with a memory limit and the eviction policy `noeviction` or a
  `volatile-*` one, or a Redis of its own for the cache. An `allkeys-*` policy can evict the tag
  lists, and a pack whose tag list was evicted is not dropped when Magento cleans that tag
- Production mode
- Varnish as the page cache for the full effect

The module checks the `igbinary` extension, production mode, the switch file, Redis under the
default cache (Symfony's Redis adapter) and that PHP is not running as a long-lived worker. Where
one of these is missing it stays passive. Varnish, PHP-FPM and the Redis memory limit and eviction
policy are not checked.

## Install

```
composer require storeframe/module-cachepack
bin/magento setup:upgrade
bin/magento cachepack:status
bin/magento cachepack:on
```

Nothing is served from a pack after installation: the module is off until `cachepack:on`. On a fresh install that
one command switches on everything: storefront, admin pages and the query cache. An earlier
`cachepack:admin-off` or `cachepack:query-cache-off` stays in force. It works from the next
request.

## Commands

| Command | What it does |
|---|---|
| `bin/magento cachepack:status` | says whether the module is on and whether it can work on this shop |
| `bin/magento cachepack:on` | switches it on, with admin pages and the query cache (creates the switch file `var/cachepack/enabled`) |
| `bin/magento cachepack:off` | switches it off and cleans everything the module remembered |
| `bin/magento cachepack:admin-off` | stops touching admin pages (creates `var/cachepack/admin-off`) |
| `bin/magento cachepack:admin-on` | speeds up admin pages again |
| `bin/magento cachepack:query-cache-off` | switches the query cache off (creates `var/cachepack/answers-off`) |
| `bin/magento cachepack:query-cache-on` | switches the query cache on again, also after the self-check switched it off |

Before 0.2.7 the last two were called `cachepack:answers-off` and `cachepack:answers-on`; the old names still work.

Upgrading from 0.2.4 or older: a shop that had the module on now gets admin pages and database
answers too. The old switch files `var/cachepack/admin` and `var/cachepack/answers` are no longer
read. To keep a part off, run its `-off` command after the upgrade.

## Admin pages

No admin page comes from a page cache, so every one of them is built by PHP. Unless switched off
with `cachepack:admin-off`, the module does for an admin screen what it does for a storefront page: it learns which cache
entries and settings that screen always asks for and fetches them at the start, like a storefront page. The query cache is not
used for admin pages, apart from settings tables (attribute definitions, stores, countries).

- A screen is recognised by its route, controller and action, not by its address: addresses carry
  a secret key and record ids.
- Nothing is learned from a request that is not signed in.
- Saves are form posts, which the module never touches. The save cleans Magento's cache as always,
  and the module forgets with it.
- Measured: admin screens 8 to 31 percent faster on a shop with many extensions (product grid data
  653 to 452 ms, settings page 257 to 184 ms, product edit 605 to 544 ms), and 2 to 20 percent on a
  shop with few. Two admins working at the same time, every request compared: no difference.

## Check mode

Before trusting it on a shop, create the file `var/cachepack/verify` next to the switch file. Every
answer is then also read the normal way and compared; a difference is written to
`var/log/cachepack.log` and the real answer is used. Browse as a guest and as a customer, change a
price, a stock value, a content block and a setting in the admin, and read the log.

## Limits

- It is as fresh as the page cache in front of the shop, not fresher.
- Query cache: an extension that writes straight into Magento's own product, category, attribute or content
  tables, without the cache clean Magento does for such a change, can leave an old answer in place
  for up to one hour, or until the self-check meets it, and longer in a page the page cache stored
  from it. The page cache has the same blind spot.
- The API, form posts and the command line are never touched. Admin pages are touched
  only when the admin is reached under the admin path set in env.php (`backend/frontName`).
- An address with a query string (filters, paging, search) gets the answers shared by its page type
  only, not answers of its own. "Not found" pages are not sped up.
- The module uses no class preference. It works through plugins, one observer and one constructor
  argument (the cache pool gets its own factory), so another extension that replaces the database
  adapter or the configuration reader does not push it out. It installs on a shop that is not
  compiled yet: a first install, `setup:upgrade` before `setup:di:compile`, developer mode.
  `cachepack:status` shows whether each hook is in place.
- It reaches into parts of Magento's cache adapter that are not public API, so it is tied to the
  framework releases named in `composer.json`.
- Developer mode is not supported: the module stays passive there.
- Several web servers: the switch files (`enabled`, `admin-off`, `answers-off`, `verify`) and the
  self-check's `strikes`, `tripped` and `answers-tripped` files live in each server's own
  `var/cachepack/`, while the packs are shared in Redis. Run the commands on every server. A deploy
  that replaces `var/` switches the module off on that server without a message. A server without
  the switch file does not drop packs when a save there cleans cache tags, so every server that
  saves, imports or runs cron needs it too. A self-check that switches a part off does so on its
  own server only.

## More

- [RESEARCH.md](https://github.com/Storeframe/module-cachepack/blob/main/RESEARCH.md): the road
  to this module. Worker mode and why it was dropped, a faster PHP and the compile step, what
  Magento itself started and left unfinished, the small ideas measured one by one, how the pack
  works in detail, and the faults found while proving it.

Licence: OSL-3.0, see `LICENSE.txt`.

Architected by **Laurentius Judhianto** at [StoreFrame](https://www.storeframe.io).
