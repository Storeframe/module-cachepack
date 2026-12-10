# Cachepack

Profile-guided prefetching for uncached page performance on Magento 2 and Mage-OS, storefront and admin: cart, checkout, account, signed-in customers, first visits and the admin panel. Learns what each page type needs and loads it in one trip, instead of hundreds of small cache and database calls. Works with Luma and Hyvä.

**Status: experimental.** Read "Limits" before use. `cachepack:on` switches on everything, admin pages and database answers included; each of those two has its own off switch.

## The problem

A shop is fast when a page comes ready-made from the page cache. It is slow when the server has to
build the page: the cart, the checkout, account pages, every page of a signed-in customer, and the
first visit after the cache was cleaned.

To build one page, Magento asks its cache and its database some hundreds of small questions, one
after the other. Most of them are the same on every request: which settings, which attributes,
which store, which menu.

## What the module does

Cachepack learns, per kind of page, which of those questions always come and always get the same
answer. On the next request it fetches them in one trip instead of hundreds.

The technical name is **profile-guided prefetching**, and its goal is uncached page performance:
the pages no page cache can serve. It is the idea behind profile-guided
optimization in compilers (watch real runs, then optimize for what really happens), applied to data
instead of code. The profile is not written by hand and not built in: the module learns it live
from real traffic, corrects it on every request and drops it when Magento cleans its cache. A wrong
or missing profile costs speed, never correctness: the page fetches what is missing the normal way.

1. **It learns.** After a page was built a few times, the module knows what that page always asks.
2. **It fetches in one go.** The cache entries and settings the page needs are read at the start.
3. **It forgets when something changes.** A save in the admin, a reindex or a cache refresh sends
   the same signal Magento uses to clean its page cache and to purge Varnish. The module follows
   that signal, and a page that was being built while the signal came writes nothing back.

These parts know nothing about products, prices or any other content. They only see which cache
entries and settings a page asks for, so a new extension or a changed theme cannot confuse them:
the profile simply relearns.

The third part is **database answers**. A database answer is also kept, for at most one hour, but only after different visitors
got the identical answer, and only from Magento's own tables whose changes Magento signals:
products, categories, attributes, content and stores. Carts, customers, orders, stock, tax rates,
currency rates and any extension's own tables are always read fresh. This part works from a fixed
list of tables and rules, so it is the one part that can be wrong when an extension changes such a
table without telling Magento. Two things stand against that: the self-check below, and its own
switch (`cachepack:answers-off`).

**The self-check.** One request in fifty is answered the slow way on purpose: every remembered
answer is read again from the real source and compared, and the visitor gets the real one. A
difference is written to `var/log/cachepack.log` and everything remembered is dropped and learned
again. Three differences within 24 hours switch the part off: database answers, or the whole module
when a setting differed. It stays off until a person runs `cachepack:answers-on` or `cachepack:on`.
`cachepack:status` shows it. The self-check does not make an old answer impossible. It limits how
long one can live, and it tells you.

The module adds no database table and changes no core file. It does nothing until it is switched
on, and if anything goes wrong inside it, the page is built the normal way.

## What it brings

Server time of a page that PHP builds, for a signed-in customer, measured on a Luma shop with many
extensions in production mode (median of 15 interleaved rounds):

| Page | Without | With, database answers off | With (default) |
|---|---|---|---|
| Home | 240 ms | 174 ms | 150 ms |
| Category | 330 ms | 300 ms | 266 ms |
| Product | 372 ms | 328 ms | 253 ms |
| Search | 390 ms | 294 ms | 323 ms |
| Cart | 276 ms | 230 ms | 204 ms |
| Checkout | 297 ms | 242 ms | 225 ms |
| Account | 208 ms | 170 ms | 161 ms |

With everything on, the default, pages lost 17 to 38 percent of their server time. With database
answers switched off it is 9 to 28 percent: answers add about 20 points on product pages, about
10 on home, category and cart pages, and 4 to 6 on checkout and account. On search the run with
everything on was slower, by less than the noise between two identical runs. On a Hyva shop with few extensions the two
generic parts gave 6 to 15 percent and database answers added 0 to 4 points.

The gain depends on the page, the theme and the extensions. Pages that come from the page cache
are not affected.

## Requirements

- Mage-OS 3.5 to 4.1, or Magento 2.4.9
- PHP 8.3 to 8.5 with the `igbinary` extension, running as PHP-FPM
- The default cache on Redis, with a memory limit and an eviction policy set
- Production mode
- Varnish as the page cache for the full effect

Where a requirement is not met, the module stays passive.

## Install

```
composer require storeframe/module-cachepack
bin/magento setup:upgrade
bin/magento cachepack:status
bin/magento cachepack:on
```

Nothing changes after installation: the module is off until `cachepack:on`. On a fresh install that
one command switches on everything: storefront, admin pages and database answers. An earlier
`cachepack:admin-off` or `cachepack:answers-off` stays in force. It works from the next
request.

## Commands

| Command | What it does |
|---|---|
| `bin/magento cachepack:status` | says whether the module is on and whether it can work on this shop |
| `bin/magento cachepack:on` | switches it on, with admin pages and database answers (creates the switch file `var/cachepack/enabled`) |
| `bin/magento cachepack:off` | switches it off and cleans everything the module remembered |
| `bin/magento cachepack:admin-off` | stops touching admin pages (creates `var/cachepack/admin-off`) |
| `bin/magento cachepack:admin-on` | speeds up admin pages again |
| `bin/magento cachepack:answers-off` | stops remembering database answers (creates `var/cachepack/answers-off`) |
| `bin/magento cachepack:answers-on` | remembers database answers again, also after the self-check switched them off |

Upgrading from 0.2.4 or older: a shop that had the module on now gets admin pages and database
answers too. The old switch files `var/cachepack/admin` and `var/cachepack/answers` are no longer
read. To keep a part off, run its `-off` command after the upgrade.

## Admin pages

No admin page comes from a page cache, so every one of them is built by PHP. Unless switched off
with `cachepack:admin-off`, the module does for an admin screen what it does for a storefront page: it learns which cache
entries and settings that screen always asks for and fetches them in one trip. Database answers are not
remembered for admin pages, apart from settings answers (attribute definitions, stores, countries).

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
- Database answers: an extension that writes straight into Magento's own product, category, attribute or content
  tables, without the cache clean Magento does for such a change, can leave an old answer in place
  for up to one hour, or until the self-check meets it. The page cache has the same blind spot.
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

## More

- [RESEARCH.md](https://github.com/Storeframe/module-cachepack/blob/main/RESEARCH.md): the road
  to this module. Worker mode and why it was dropped, a faster PHP and the compile step, what
  Magento itself started and left unfinished, the small ideas measured one by one, how the pack
  works in detail, and the faults found while proving it.

Licence: OSL-3.0, see `LICENSE.txt`.

Architected by **Laurentius Judhianto** at [StoreFrame](https://www.storeframe.io).
