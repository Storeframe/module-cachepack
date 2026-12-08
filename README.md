# Cachepack

Profile-guided prefetching for uncached page performance on Magento 2 and Mage-OS, storefront and admin: cart, checkout, account, signed-in customers, first visits and the admin panel. Learns what each page type needs and loads it in one trip, instead of hundreds of small cache and database calls. Works with Luma and Hyvä.

**Status: experimental.** Read "Limits" before use. Admin pages are served only with their own switch, which is off by default.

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

There is one optional part on top, off by default: **database answers** (`cachepack:answers-on`).
With it, a database answer is also kept, for at most one hour, but only after different visitors
got the identical answer, and only from Magento's own tables whose changes Magento signals:
products, categories, attributes, content and stores. Carts, customers, orders, stock, tax rates,
currency rates and any extension's own tables are always read fresh. This part works from a fixed
list of tables and rules, so it is the one to leave off when in doubt. See "Limits".

The module adds no database table and changes no core file. It does nothing until it is switched
on, and if anything goes wrong inside it, the page is built the normal way.

## What it brings

Server time of a page that PHP builds, for a signed-in customer, measured on a shop with many
extensions in production mode (median of 15 interleaved rounds):

| Page | Without | With (default) | With database answers on |
|---|---|---|---|
| Home | 240 ms | 174 ms | 150 ms |
| Category | 330 ms | 300 ms | 266 ms |
| Product | 372 ms | 328 ms | 253 ms |
| Search | 390 ms | 294 ms | 323 ms |
| Cart | 276 ms | 230 ms | 204 ms |
| Checkout | 297 ms | 242 ms | 225 ms |
| Account | 208 ms | 170 ms | 161 ms |

By default, pages lost 6 to 29 percent of their server time. Database answers add about ten points
on home, category and product pages and nothing on search, cart and account pages (differences of a
few points between the last two columns are noise). On a shop with few extensions the default gave
6 to 15 percent and database answers added 0 to 4 points.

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

Nothing changes after installation: the module is off until `cachepack:on`. It works from the next
request.

## Commands

| Command | What it does |
|---|---|
| `bin/magento cachepack:status` | says whether the module is on and whether it can work on this shop |
| `bin/magento cachepack:on` | switches it on (creates the switch file `var/cachepack/enabled`) |
| `bin/magento cachepack:off` | switches it off and cleans everything the module remembered |
| `bin/magento cachepack:admin-on` | also speeds up admin pages (creates `var/cachepack/admin`; needs `cachepack:on`) |
| `bin/magento cachepack:admin-off` | stops touching admin pages |
| `bin/magento cachepack:answers-on` | also remembers database answers (creates `var/cachepack/answers`; needs `cachepack:on`) |
| `bin/magento cachepack:answers-off` | stops remembering database answers |

## Admin pages

No admin page comes from a page cache, so every one of them is built by PHP. With the admin switch
on, the module does for an admin screen what it does for a storefront page: it learns which cache
entries and settings that screen always asks for and fetches them in one trip. Database answers are not
remembered for admin pages, apart from the country list when that switch is on.

- A screen is recognised by its route, controller and action, not by its address: addresses carry
  a secret key and record ids.
- Nothing is learned from a request that is not signed in.
- Saves are form posts, which the module never touches. The save cleans Magento's cache as always,
  and the module forgets with it.
- Measured: admin screens 8 to 31 percent faster on a shop with many extensions (product grid data
  653 to 452 ms, settings page 257 to 184 ms, product edit 605 to 544 ms), and 2 to 20 percent on a
  shop with few.

## Check mode

Before trusting it on a shop, create the file `var/cachepack/verify` next to the switch file. Every
answer is then also read the normal way and compared; a difference is written to
`var/log/cachepack.log` and the real answer is used. Browse as a guest and as a customer, change a
price, a stock value, a content block and a setting in the admin, and read the log.

## Limits

- It is as fresh as the page cache in front of the shop, not fresher.
- With database answers on: an extension that writes straight into Magento's own product, category, attribute or content
  tables, without the cache clean Magento does for such a change, can leave an old answer in place
  for up to one hour. The page cache has the same blind spot.
- The API, form posts and the command line are never touched. Admin pages are touched only after
  `cachepack:admin-on`, and only when the admin is reached under its configured path on the shop's
  own domain.
- An address with a query string (filters, paging, search) gets the answers shared by its page type
  only, not answers of its own. "Not found" pages are not sped up.
- The module replaces no core class. It works through plugins and one observer only, so another
  extension that replaces the database adapter or the configuration reader does not push it out.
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
