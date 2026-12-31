# CLAUDE.md

> **The Python stack is gone.** This was a Scrapy project until 2026-08-26;
> it was ported to PHP, verified against the original by differential testing,
> and the original was removed. The last commit containing it is tagged
> `python-final`. Documents dated before then describe the Python
> implementation and are kept as history — don't take their file paths as
> current.

## Project Overview

Multi-shop Lithuanian book price scraper built with **roach-php** (crawler) and
**Laravel** (dashboard). Stores data in PostgreSQL. Onboarded shops:

- **vaga.lt** — OpenCart, HTML scraping (`sitemap` / `categories` / `full_crawl` strategies).
- **pegasas.lt** — Magento 2 PWA, scoped to Lithuanian-language categories: fiction, children, e-books, audiobooks and the clean children of non-fiction (list and reasons in `config/shops/pegasas.toml`). Until 2026-12-24 non-fiction was missing, so 1,253 books still on sale sat delisted. `graphql` strategy returns full metadata; `lupasearch` strategy is a fast supplementary index for daily price/stock rescans + new-arrivals detection (via `is_new`). Scan phase is a no-op (PWA pages have no parseable HTML — all data comes from discover).
- **humanitas.lt** — WordPress + WooCommerce + WPML, ~81k-book catalogue (mostly imported German/English academic + Lithuanian originals). Cloudflare **Managed Challenge** on every URL — bypassed via the **FlareSolverr** sidecar (`app/Crawler/FlareSolverr.php`, opted in per-shop via the `[flaresolverr]` block in the TOML). Discovery uses the `categories` strategy paginated at `m575a2product_limit=1000` with `cntnt01page` (the 5000 server cap hangs FS Chromium on the 17 MB response); `parseProductPage` reads the `<div class="book-info">` block and gates non-LT books via `Leidinio kalba` (bilingual `Lietuvių-anglų` passes; a Lithuanian page with a page count is a book even without an ISBN or author). Cron: Sundays 02:00 discover → 04:00 scan. Coverage on calibration: 99.3% ISBN, 96.1% year, 92.7% format.
- **baltoslankos.lt** — Sylius + Nuxt, ~2,650 titles (paper, e-books, audiobooks). `categories` reads the storefront's JSON API (100 per page, 27 requests: price, stock, author, format), scan adds ISBN, year, pages from the product page. The shop's own variant `type` decides what is a book. The API's `code` is an ISBN missing its last digit: a SKU, never an ISBN.
- **tytoalba.lt** — the publisher's own shop on Verskis, ~790 titles, paper only. `sitemap` reads the single product sitemap (URLs only), scan takes everything from the product page. Damaged copies (`(KNYGA SU DEFEKTAIS)`, ~175) are separate listings with the book's ISBN and `condition = used`. The stored SKU is the page's `productID`: signed copies share the shop's own SKU with the regular edition.
- **mintis.eu** — PrestaShop, ~850 books. `sitemap` finds them, scan reads everything from the page's `data-product` JSON. Everything on sale counts as a book except DVDs, notebooks, calendars and card sets (`477…` codes): some books carry no ISBN or author. One page every 5 s; faster got the address blocked.
- **jotema.lt** — CMS Made Simple, ~1,000 books. `categories` (12 per page) gives title and price, scan adds the ISBN. No price means no longer sold. The shop misprints some ISBNs as `987-…`; the parser repairs the prefix.
- **kitosknygos.lt** — eZ Publish publisher catalogue without prices (it sells through knygynas.biz), so every book is out of stock with no price. Paginates by offset: `/(offset)/N`.
- **almalittera.lt** — Shopify, ~2,700 books and e-books among ~4,400 products. `categories` reads `products.json` (250 per page), scan reads the HTML page for ISBN, pages, year. The rest is vinyl, clothes, exercise books and cards; the parser drops them by the publisher's SKU range (`5xxxxxx`) and, for stationery numbered like books, by title. Shares Shopify's 429 limit with obuolys: 5 s apart, never both at once, so a full scan takes about four hours.
- **obuolys.lt** — Shopify, `categories` over `products.json` (250 per page), scan reads `/products/<handle>.js` for the barcode. The feed has no author. Shopify answers 429 quickly, hence one request at a time, 5 s apart. Written from one feed page: the scan path has never succeeded live.

## Key Commands

The PHP 8.6 binary is pinned in `Makefile`. Outside make, use
`/opt/homebrew/opt/php@8.6/bin/php`. The last `roach-php` release (3.2.1) allows
only PHP 8.4 and Symfony 7, so `composer.json` declares that same archive in
`repositories` with wider limits. Delete that entry once
[roach-php/core#296](https://github.com/roach-php/core/pull/296) is released.

```bash
make install                                  # install the single Composer project
npm ci && npm run build                       # build the production dashboard assets
docker compose up -d postgres                 # the live database
docker compose --profile test up -d postgres-test   # the test database
php bin/migrate status --database=$DATABASE_URL  # schema state
php bin/migrate apply  --database=$DATABASE_URL  # apply database/schema

# Crawling. Writes to DATABASE_URL; pass --database to be explicit, and
# --dry-run to fetch and parse without persisting.
php artisan crawler:run discover --shop=vaga --strategy=sitemap
php artisan crawler:run discover --shop=vaga --strategy=categories       # + prices
php artisan crawler:run discover --shop=vaga --strategy=full_crawl       # follow internal links
php artisan crawler:run discover --shop=vaga --strategy=categories --max-pages=3
php artisan crawler:run scan --shop=vaga                                 # resumable
php artisan crawler:run scan --shop=vaga --max-urls=20                   # dev / smoke
php artisan crawler:run scan --shop=vaga --urls=https://vaga.lt/some-book
php artisan crawler:run discover --shop=pegasas --strategy=graphql       # full LT metadata, slow
php artisan crawler:run discover --shop=pegasas --strategy=lupasearch    # fast price/stock rescan
php artisan crawler:run discover --shop=humanitas --strategy=categories  # via FlareSolverr (~10 min)
php artisan crawler:run discover --shop=patogupirkti --strategy=browser_categories --dry-run
php artisan books:validate --shop=vaga                         # data-quality validator
php artisan books:match --shop=vaga                            # steps 1 + 2
php artisan books:hide-goods                                   # list films, music, calendars, games; --apply delists them
php artisan books:match --shop=vaga --synthesis                # + step 3
docker compose up -d flaresolverr                              # required for humanitas

# Tests
make compose-build                            # build the image (clears the OrbStack proxy vars)
make compose-up                               # postgres + dashboard + reaper (no crawling)
make compose-up-scheduler                     # ...and the scheduler (STARTS CRAWLING)
make test                                     # library + crawler + dashboard
make test-offline                             # everything that needs no database
make lint                                     # syntax, PHPStan (app + tests, with phpat), ECS, Rector, ESLint, Prettier
make lint-fix                                 # Rector, then ECS
make test-mutate                              # Infection over app/ (floor: 100 % MSI over the lines Library and Unit tests cover); needs the pcov extension
npx lefthook install                          # once per clone: pre-commit and pre-push checks
make fixture-db                               # rebuild the fixture-only database
make schema-gate                              # does database/schema still match the live schema?

# Dashboard
php artisan serve --port=8002
php artisan runs:reap                         # fail runs whose heartbeat stopped
php artisan runs:prune-queue                  # what old finished runs' queue rows hold; --delete removes them
php artisan runs:schedule --dry-run           # what the schedules would fire now
php artisan runs:schedule --watch             # fire them (the thing that must stay up)

# Observability
open http://localhost:3000                                           # Grafana — credentials come from .env
docker compose up -d loki alloy grafana                             # bring the stack up
docker compose restart grafana                                       # reload provisioning
docker compose restart alloy                                         # reload monitoring/alloy/config.alloy
curl -s 'http://localhost:3100/loki/api/v1/labels' | jq             # active Loki labels
curl -s 'http://localhost:12345/-/ready'                             # Alloy readiness
```

> **`make compose-up` does not crawl; `make compose-up-scheduler` does.** One
> image (`Dockerfile`), three services: `dashboard`, `scheduler`, `reaper`.
> Starting the scheduler fires every schedule whose window has passed, one per
> tick, against live shops — after downtime that is a backlog. Check with
> `docker compose run --rm scheduler php artisan runs:schedule --dry-run` first.
>
> Patogupirkti's `browser_categories` strategy walks the five book sections in
> `config/shops/patogupirkti.toml` and their subcategories
> using local Google Chrome and the `playwright-core` dependency installed by
> `npm ci`. Run it on a machine with Chrome and a desktop session. `--dry-run`
> reports the catalog without a database connection. `--max-pages=N` limits the
> total number of category pages for a smaller check.
> The stored price is the registered buyer's; the price without registration goes to `price_original`.
> The separate Compose runner uses Chromium with Xvfb and defaults to dry-run.
> Run the full catalog with `docker compose run --build --rm --no-deps patogupirkti-runner --dry-run`.
> Its sandbox uses the [Docker 29.8.2 seccomp defaults](https://github.com/moby/moby/blob/docker-v29.8.2/vendor/github.com/moby/profiles/seccomp/default.json)
> with the [Playwright 1.66 user-namespace rule](https://github.com/microsoft/playwright/blob/v1.66.1/utils/docker/seccomp_profile.json).
>
> There is deliberately no crawler service: a crawl is a child process of
> whoever asked for it, so restarting a container kills the crawls it started —
> the watchdog fails the run, the reaper cleans up, and the run is resumable.
> For a crawl by hand:
> `docker compose exec dashboard php artisan crawler:run scan --shop=vaga --max-urls=20`.
>
> The image runs as `app` (uid 10001) and spawn logs go to the shared
> `scraper_logs` volume. A volume created by an older root-running image is
> root-owned, and the spawner then fails loudly (`not writable`) rather than
> reporting a pid for a crawl that died on the log redirection — that was
> the failure mode until 2026-09-05. Fix it once with
> `docker compose exec -u root scheduler chown app:app /var/log/scrapy_runs`.

## Architecture

- **One Laravel application, rooted at the repository.** The crawler, the domain
  library and the dashboard were three composer projects wired together with
  path repositories until 2026-08-26; they are now `app/Crawler/`,
  `app/{Models,DTO,Enums,Queries,Services,Repositories,Runs,Parsers,Support}/`
  and `app/Http/` in one project.
- **Crawler:** roach-php, synchronous (no event loop) — `app/Crawler/`
- **DB:** PostgreSQL via Eloquent; the schema baseline is
  `database/schema/`, applied by `bin/migrate`. Do not use `artisan migrate`.
- **Dashboard:** Laravel serving a JSON API through Form Requests, DTOs, thin controllers, query objects, and domain services, plus the React SPA in `public/static/hifi`
- **Persistence boundary:** application code reaches PostgreSQL through repositories; services and controllers do not build queries. Large read models are split by list/detail or source concern.
- **Config:** TOML files in `config/` (global defaults + per-shop overrides)
- **Package manager:** composer, one project
- **Deployment:** one Compose application image used by the dashboard, scheduler, and reaper

**Schema ownership.** Alembic owned the schema until the Python stack was
removed; `database/schema/0001_baseline.sql` is a dump of what it produced, and
`bin/schema-gate` is what proves the baseline still reproduces the
live catalogue's schema — enums, partial unique indexes, CHECK expressions and
FK actions included. `bin/migrate` refuses a database that has an
`alembic_version` table and no PHP ledger unless `--adopt` is passed.

### Pipeline Phases

1. **Discover** (`discover` spider) — find URLs. Strategies: `sitemap`, `categories`, `full_crawl`, `graphql` (Magento), `lupasearch` (third-party search index, POST endpoint). GraphQL + LupaSearch can also yield full `ShopBookItem` data inline, so for Magento PWA shops the scan phase becomes a no-op.
2. **Scan** (`scan` spider) — scrape full product pages for discovered URLs. Resumable after crashes. A `delta` scan takes the not-yet-product URLs **plus every active book not seen for 14 days** (`CrawlerQueueRepository::STALE_SWEEP_DAYS`), so a page that stopped persisting or vanished is revisited before the validator's 28-day `stale_active` horizon — pegasas has no full rescan at all, and 243 books sat stale for seven weeks before the sweep existed. A 404/410 on a product URL is recorded (`DiscoveredUrlService::markUnreachable`); three in a row flip the URL to `unreachable` and delist the book, and a later 200 undoes both. Other failures (5xx, 403, no answer) raise the same `fail_count`, so the URL is scanned less often, but never delist, and they break the streak. Roach's default `HttpErrorMiddleware` is off in `ScanSpider` for that reason; 5xx are still ignored as transient.
   `scrape_failures` is a ledger, not a to-do list: an open row is resolved as soon as the crawler decides about its URL (persisted again, or `unreachable`), and a run that completes resolves its own `run_aborted` / `stuck_in_processing` rows — those describe how the run stopped and the replacement process already re-queued them. 23,412 of them from May–August sat in the dashboard's New tab until 2026-09-05.
   With `[scan] follow_canonical = true` (vaga only) the book is keyed by the page's `<link rel="canonical">`, the fetched URL becomes one more `discovered_url` pointing at it, and a book row keyed by the alias is delisted — OpenCart serves one product under `/slug`, `/category/path/slug`, `index.php?route=…&product_id=N` and `?search=` URLs, which was the whole `isbn_duplicate` backlog on vaga. Opt-in per shop: a shop with wrong canonical tags would re-key its catalogue.
   iBiblioteka gives each volume of a multi-volume work a record of its own, which its search does not list when the volume has no title. Scanning the work stores its volumes' URLs, so they need one more `scan`. An untitled volume gets its title and first authors from the work (`parent_libis_code`). The ISBN may have merged the work into another edition's book, which keeps its own code; `book_merged_libis_codes` then says which book the work became. The API leaves the work's code out for some titled volumes; field 461 of the catalogue record still has it (`parent_record_code`), and it only finds the work, never decides which book the volume is.
3. **Match** — link shop books to canonical books by ISBN and backfill normalized authors.

Spiders are generic — the shop is an argument: `php artisan crawler:run discover --shop=vaga --strategy=sitemap`.
Shop-specific parsing lives in `app/Parsers/<Shop>/Parser.php`, resolved through
`ParserRegistry`.

### Run lifecycle & stall recovery

`Watchdog` (`app/Crawler/Watchdog.php`) writes the heartbeat and detects
stalls. It runs in a **forked child**, not in-process: roach is synchronous, so
an in-process timer stops ticking during any blocking call and the dashboard's
reaper would kill a run that is merely slow. Parent → child signalling is the
mtime of a marker file — crude on purpose, because it survives a parent stuck
inside a blocking syscall, which is the case being detected.

It fires when nothing has touched that marker for `STALL_TIMEOUT` seconds
(default 180, and never below twice the shop's own request timeout — humanitas
allows 240s per request, so its stall timeout is 480s).
`HEARTBEAT_INTERVAL_S` (default 5) is how often it ticks. Time the machine spent
asleep does not count (`SuspendDetector`): a laptop waking up used to fail its crawl.
The reaper skips one sweep for the same reason. After a database restart the watchdog
reconnects and the crawl takes its shop lock again (`ScanLockRepository`).

**What counts as activity** differs by path, deliberately:

- Roach paths record on `ResponseReceived` and `ItemScraped` — the signals
  Python's StallDetector watched. A request that fails at transport level
  records nothing, which is tolerable because concurrent requests cover for
  each other.
- The FlareSolverr path (`SerialScanner`) records on **every fetch, including a
  failed one**. It is concurrency 1 by construction, so there is nothing else
  to hear: with a 240s request timeout and a 480s stall timeout, two
  consecutive timeouts were total silence and the watchdog failed a run that
  was working as designed. The code always claimed this in a comment; a
  `continue` in the catch branch skipped the call until 2026-08-26.

The consequence to know: if FlareSolverr is *wholly* unreachable, that run no
longer stalls — it walks its queue recording failures and finishes with a large
error count. That is a clearer signal than `stall_timeout`, but it is not a
fast one.

On stall:

1. Run flipped to `failed` with `resumable_after_failure=True` + `close_reason=stall_timeout`.
2. `RunFailsafe::finalize()` writes that from the child, on its own connection — the parent may be wedged.
3. The watchdog child spawns the replacement through `CrawlSpawner` (role `stall-resume`, log under `SPAWN_LOG_DIR`): a scan is restarted with `--adopt-run-id`, a discover with its own `--strategy`, page caps and cron job. The child ends itself with SIGKILL rather than `exit()` so the PDO handle it inherited from the parent is never closed underneath it — that closure used to drop the parent's session lock.
4. A scan writes its whole work list to `scrape_url_items` before the first fetch (`pending` → `processing` per batch → `done` / `failed`, with a `scrape_failures` row per failure), so the replacement inherits everything not yet reached and continues the run's counters; `--max-urls` only sizes the queue when it is written. Adoption waits up to `ADOPT_LOCK_WAIT_S` (default 60) for the dying parent to release the shop lock, then resets retryable failures (`run_aborted` / `stuck_in_processing` / `subdivision_5xx`) to pending. `RunReconciler::RETRY_CAP` is 3.
5. Chain depth is tracked via `restarted` events in `scrape_run_events`; a restarted discover is a new run row, so its count also travels as `--resumed-attempt`. Capped at `STALL_AUTO_RESUME_MAX` (default 10). When the cap hits, the run stays `failed` and waits for an operator click on Continue.

Adaptive subdivision: when a `discover_graphql` page returns 5xx, the spider reschedules the failed range as N smaller pageSize requests (`subdivide_factor` in the shop config, default 5). The depth=1 sub-page carries `_sub=1` in its URL so it can't recurse. Each subdivision is logged as a `subdivided` row on `scrape_run_events` (renders as ⊟ in the dashboard's Timeline card).

### Post-phase auto-trigger (match step 1 + validate after every scan/discover)

`PostPhase` (`app/Crawler/PostPhase.php`) wires every successful `scan` or `discover` close into:

1. **Match step 1 (ISBN match) inline** — a single fast `UPDATE shop_books SET book_id = bi.book_id WHERE sb.isbn = bi.isbn AND sb.book_id IS NULL`, in the crawler process (no separate `scrape_runs` row). Links any newly-scraped shop_book to existing canonical books by ISBN within milliseconds. With `MATCH_SYNTHESIS_ENABLED=1` it also runs step 3 and matches again, so ISBNs no canonical knows get one here.
2. **Validate as a subprocess** — spawns `php artisan books:validate --shop=<shop>` as a fire-and-forget detached process (`CRAWLER_PHP_BINARY` overrides which PHP it uses; spawn logs go to `SPAWN_LOG_DIR`, default `/var/log/scrapy_runs`). Creates a regular `scrape_runs` row (phase=`validate`). Picks up data-quality changes immediately and auto-resolves stale issues via `resolve_gone_issues`.

Hooks both `scan` and `discover` because shops like pegasas/iBiblioteka yield `ShopBookItem`s in the discover phase (scan is a no-op for them).

Skipped when:
- The run closes with `reason != "finished"` (failures don't propagate noise).
- The spider's `cron_job_id` points to a job whose `chain_to_job_id` targets `match` or `validate` — yields to the cron chain to avoid double-firing.
- Env var `POST_PHASE_AUTO_TRIGGER=0` (legacy alias: `POST_SCAN_AUTO_TRIGGER=0`).

This means **you don't need to schedule `match` or `validate` cron jobs**. Match step 2 (author backfill) and step 3 (synthesis) only run during a full `match` phase — currently optional/manual. Step 3 is disabled by default via `MATCH_SYNTHESIS_ENABLED` (see below).

### Scheduling — `runs:schedule` is the only thing that fires cron_jobs

`cron_jobs` rows are written by the dashboard's Schedules page. Until the
Python stack was removed, `scripts/generate_crontab.py` rendered them into the
scraper container's crontab at boot. With no container, **`php artisan
runs:schedule --watch` is what turns a row into a crawl** — nothing else does,
and without it the schedule is inert while still looking configured.

Run it and `runs:reap --watch` under a supervisor. Neither is optional:
without the reaper, a crawl that dies without unwinding stays `running` and
blocks its shop.

| Decision | Where | Why |
|---|---|---|
| Which windows are due | `CronSchedule::due()` | Pure function of jobs + clock + what this process fired, so it is unit-tested without spawning |
| Expressions are **UTC** | `CronSchedule::previousDue()` | The container's cron was UTC — job 1 is `0 2 * * *` and its runs start at 02:00Z. Reading them locally would shift every schedule in the table. |
| At most `--max-per-tick` (2) fire per pass | `ScheduleRuns` | Nine windows were due the first time it ran. The rest stay due and drain over later ticks. |
| One scheduled crawl per **shop**, any crawl phase | `ScheduleRuns::activePhase()` | A backlog would otherwise start patogupirkti's sitemap discover, category discover and scan together — three crawls against one shop, tripling the request rate its delay exists to cap. `validate` and `match` runs do not count: they fetch nothing, and they take their own advisory lock rather than the crawl lock, so a long validate never holds back a due scan. |
| `paused` counts as busy | same | The watchdog suspends the crawler parent with SIGSTOP and resumes it with SIGCONT. Starting another crawl while it is paused would violate the per-shop request-rate limit. |
| `last_run_at` is not written here | `RunLifecycle` writes it, when the run **boots** | One writer, and it stamps at start rather than at finish so a run the failsafe ends still counts as fired. It stamps the job that fired the run and those whose work the run does too: a full scan covers the delta job, a delta scan leaves the full one due, and a run capped by `--urls`, `--max-urls` or `--max-pages` covers nothing. |
| Spawns go to the DASHBOARD's database | `CrawlSpawner::databaseUrl()` | Built from Laravel's config, i.e. `.env` (`DB_*`/`DB_URL`) — **not** `DATABASE_URL`, which the crawler uses and the dashboard ignores. So a dashboard pointed at the test database can only start test-database crawls. |
| A failed spawn is not marked fired | `ScheduleRuns::$firedAt` | `last_run_at` is only stamped once the crawl boots, so without an in-process record a job whose spawn dies is re-fired every tick. Demonstrated: the fixture shop has no parser, so its spawn exits and the guard is what stops the loop. |

Chaining needs nothing here: `PostPhase` spawns `chain_to_job_id` when a run
closes. Chained jobs also keep their own expressions and are fired on them,
exactly as the crontab did.

`cron_jobs.args` holds Python's `-a key=value` syntax, because it was appended
raw to a `scrapy crawl` line. Only `rescrape=true` is in use (the twice-monthly
full scans) and it maps to `--mode=full`. Anything else is **reported and not
applied** — silently dropping a scheduled job's argument would run a crawl that
does something other than what the row asks for.

### Feature flags

| Env var | Default | Effect |
|---|---|---|
| `POST_PHASE_AUTO_TRIGGER` | `1` | Auto-runs match step 1 + validate after every scan/discover. Set `0` to disable. |
| `MATCH_SYNTHESIS_ENABLED` | `0` in code, `1` in `docker-compose.yml` | Step 3 (canonical synthesis from shop data). With it on, `PostPhase` also synthesises after every scan/discover, so a new ISBN gets a canonical the same day instead of sitting in `unmatched_has_isbn`. It was off until 2026-09-05 because the Python-era loop blocked the reactor past the heartbeat reaper; the PHP version is one insert per ISBN and did 3,254 in under a minute. |

### Validator issue types (recent additions)

| Issue type | Severity | What it detects |
|---|---|---|
| `slug_diacritic_loss` | info | Slug has more `-`-separated alphabetic pieces than the title has words AND the title contains LT diacritics. Catches shops whose slug generator drops diacritics character-by-character (e.g. `Kalėdų pūga` → `kale-du-pu-ga`) instead of transliterating to `kaledu-puga`. Suppresses the broader `slug_title_mismatch` on the same book via supersession. |
| `non_product_active` | info | `shop_book.is_active=true` but all its `discovered_urls` are `non_product`. Auto-heals: validator flips `is_active=false` when the predicate matches, so the issue resolves on the next run. |
| `non_book_has_isbn` (refined) | info | `type='non_book'` with a 978/979-prefixed ISBN — but **excludes** legitimate non-book products whose categories include `žaislai` / `žaidimai` / `dėlionės` / `sąsiuviniai` / `kortelės` / `žemėlapiai` / `raštinės` / `hobio` / `mokyklinės` / `popieriaus` / `lavinamieji` / `stalo žaid…` (case- and diacritic-insensitive). |
| `format_is_dimensions` | info | `shop_books.format` looks like a dimension expression (`17x24`, `170 x 205 mm`). Driven by parser bugs — `format_from_cover_type` now drops dimension-only inputs to None instead of leaking them. |
| `url_aliases` (refined) | info | `discovered_urls` row with a different URL shape than the canonical `shop_books.url`. Filters URL-encoding mismatches (`mi%C5%A1ku-x` vs `mišku-x`), OpenCart legacy route URLs (`index.php?route=product/product&product_id=N`), Magento URL-key renames that keep the numeric product id (`…-kova-22040177` vs `…-mirtis-22040177`) and PrestaShop's numeric disambiguator (`x.html` vs `x-63594.html`) — platform-level aliases, not data-quality issues. `slug_title_mismatch` likewise skips query-string routes, which have no slug. |

### `match_isbn_drift` is stale state, not a matcher bug

`match.py` linkage is **strictly ISBN-exact**:

- Step 1: `UPDATE shop_books SET book_id = bi.book_id WHERE sb.isbn = bi.isbn AND sb.book_id IS NULL`.
- Step 2 (`_step2_author_backfill`) writes only to `shop_authors.canonical_author_id` — never touches `shop_books.book_id`.
- Step 3 (`_step3_shop_inferred_synthesis`, gated by `MATCH_SYNTHESIS_ENABLED=0`) synthesises a new canonical from the shop_book's own ISBN, then re-runs step 1.

No code path can link a shop_book to a canonical whose ISBNs disagree. So when `match_isbn_drift` fires, **the matcher didn't make a bad link** — the shop_book's `isbn` mutated *after* the link was made, and step 1's `WHERE sb.book_id IS NULL` guard means it's never re-evaluated. Until 2026-12-25 there was a second cause: a library record taking an ISBN from another canonical left the listing behind; `CanonicalBookRepository::assignIsbn()` now moves it along, older rows still need the operator fix. A library record never takes an ISBN from another library record (`CanonicalBookUpsertService::freeIsbns()`): iBiblioteka lists a sequel's ISBN on the first book too. Two library records under one ISBN are one book unless `BookIdentity` finds other titles and no person in common; a record naming nobody is still merged. Causes seen in production: FlareSolverr session race writing another product's metadata to the wrong row, EAN vs ISBN parser slips, a URL being re-listed to a different product by the shop.

**Operator fix** (also surfaced as actions on the issue detail page): Re-scrape URL to refresh the shop_book ISBN, or Unlink & re-match (`POST /api/shop-books/{id}/unlink-canonical` clears `book_id` so step 1 can re-link by the corrected ISBN). Don't go looking for a matcher bug.

### Validator filter gates (cheatsheet)

Every validator that queries `shop_books` applies mandatory pre-filters. Missing one is a silent noise regression.

The rules live in `ValidationChecks` (`app/Services/ValidationChecks.php`), the queries in `ValidationRepository`, and a finding is a `ValidationFinding`.

**Don't hand-write these predicates — start every query from `ValidationRepository::liveBooks()`** (or `booksInStock()`, which builds on it). It is the single source of the gates; a check that writes its own is what caused the drift below.

| Gate | Predicate | Applies to |
|---|---|---|
| Active books only | `is_active = true` | **Every** validator that reads `shop_books` — `liveBooks()` always emits it. Structural duplicates need it on both sides of the pair (`liveTwins()`). `liveTwins()` also skips damaged copies; a signed copy is compared only with signed ones. |
| In-stock books only | `in_stock = true` | `booksInStock()` — price checks only (`active_no_price`, `in_stock_no_price`, `no_price_history`, `price_zero`); out-of-stock books legitimately have no price. |

Two regression guards keep this honest: a source-level check that each gate is written exactly once and that only `liveBooks()` starts a query (`tests/Library/ValidateServiceStructuralTest.php`), and an all-inactive-shop integration test asserting **no** validator fires on delisted rows (`tests/Library/ValidateServiceGatesTest.php`) — that one catches a new check that forgets the gate, which a grep cannot. Seven checks had drifted ungated until 2026-07-25 (`book_no_metadata`, `book_no_signals`, `price_zero`, `format_is_dimensions`, `non_book_has_isbn`, `orphan_no_url`, `url_aliases`).

New issue types are cases of `ValidatorIssueType` (`app/Enums/ValidatorIssueType.php`), which also names the field each one is about, **and** need a severity and a description in `IssueMetadata` (`app/Support/IssueMetadata.php`); `IssueMetadataTest` fails without them. Never rename a value: `resolveGone()` would silently close the real backlog and open a bogus one.

**The non-product auto-heal runs first.** `ValidateService::run()` calls `deactivateNonProducts()` before any check; it used to sit inside the classification check, after the duplicate checks, so a book it was about to delist still fired `isbn_duplicate` against its live twin (27 open findings on humanitas pointed at inactive books).

**Structural duplicate validators** (`isbn_duplicate`, `title_author_duplicate`) require `is_active = true` on **both** sides of the duplicate pair, not just the flagged book. Otherwise deactivated shop_books generate spurious duplicate issues against their still-active counterparts. (`sku_duplicate` was deleted in 2026-08: `uq_shop_books_shop_sku` makes the state it looked for impossible, and it only looked alive because the model was missing that index so the test schema allowed it.)

### Per-shop runtime settings

Precedence chain at runtime, highest to lowest:

1. **`shop_settings` DB row** — operator override applied without a redeploy.
2. **`config/shops/<shop>.toml` `[scraping]` block** — per-shop config; restart required.
3. **Defaults in `config/default.toml`'s `[scrapy]` block** — final fallback.

`ShopSettings` walks the chain key-by-key: a DB row for `download_delay` wins for that key, but `concurrent_requests_per_domain` still falls through to TOML when no DB row exists.

Keys consumed: `concurrent_requests_per_domain` (int), `download_delay` (float).

```sql
-- Live override during an incident (no restart needed):
INSERT INTO shop_settings (shop_id, key, value, type)
VALUES ((SELECT id FROM shops WHERE name='pegasas'),
        'concurrent_requests_per_domain', '2', 'int')
ON CONFLICT (shop_id, key) DO UPDATE SET value=EXCLUDED.value, type=EXCLUDED.type;
```

### Key Design Decisions

- Generic spiders (`DiscoverSpider`, `ScanSpider`) — shop-specific logic lives in `app/Parsers/<Shop>/Parser.php`, resolved through `ParserRegistry`
- `discovered_urls` table tracks all found URLs per shop (accumulate-only, never deleted)
- `scrape_runs` table logs each run's phase/status for crash detection and resume
- `shop_books` table stores full product metadata (title, author, ISBN, publisher, year, pages, etc.) — one row per book-as-it-appears-in-a-shop
- `shop_books.condition` is `used` for damaged copies, read from the title (`ShopBookCondition`); a signed copy is `new`. A used copy is linked to its book but never counts towards the book's prices: read prices through `Book::newCopies()`
- Only books, e-books and audiobooks are kept. `BookClassifier::isGoods()` rejects films, music, calendars and games; `books:hide-goods` delists the ones stored before a rule existed
- `prices` table is append-only (one row per scrape per shop_book)
- `books` table is for canonical records (shop-independent) — populated by match phase
- Per-shop settings in `config/shops/<shop>.toml`, loaded at spider init time
- React source is canonical at `public/static/hifi`; `npm run build` writes production assets to ignored `public/build/hifi` with esbuild. Without a build the dashboard answers 503: React 19 has no browser build to load the sources with. The source was a symlink into the Python tree while both stacks existed, so the differential compared the API alone.

### Database

- Main DB: `postgresql://postgres:postgres@localhost:5432/book_scraper`
- Test DB: `postgresql://postgres:postgres@localhost:5433/book_scraper_php_test`
- Fixture DB: `…/book_scraper_php_test_fixture` — built from nothing by `make fixture-db`, and what the frozen API shapes are taken over
- Both clusters run in Docker via `docker-compose.yml`; the test one is behind `--profile test`
- A fresh test database needs only `php bin/migrate apply` — every fixture is planted by the tests themselves

### Adding a New Shop

1. Create `config/shops/<shop>.toml` with discovery strategies and scraping settings
2. Create `app/Parsers/<Shop>/Parser.php`; read untyped JSON through `Value` and markup text through `Html` (both in `app/Parsers/`) instead of private helpers
3. Expose `parseSitemapUrls()`, `parseCategoryPage()`, `parseProductPage()`, and register it in `ParserRegistry`. `parseProductPage` returns a `ParsedProduct`, `parseCategoryPage` a `ParsedListing` (`ParsedListing::of($products, $total)`) — `total` enables upfront pagination on the first page (the spider enqueues all remaining pages from `total`, so `concurrent_requests_per_domain` actually engages instead of chaining one page at a time). Return `total = null` for HTML-scrape shops where the count isn't reliably surfaced; the spider falls back to per-page chained pagination.
4. Add a fixture under `tests/fixtures/` and a parser test
5. No new spider classes needed — the generic spiders resolve the parser by shop name
6. `ParserRegistryTest` asserts the registry and `config/shops/*.toml` list the same shops, so a TOML without a parser fails the suite rather than a crawl

See the `📖 New Bookstore Onboarding Guide` Notion page for a full checklist + the pitfalls section captured during the pegasas onboarding (Magento `category_id` filter is membership-based and leaks across language siblings; EAN ≠ ISBN; e-book detection via category id since Magento has no `is_ebook`; etc.).

## Testing

Four suites in one project, all against real PostgreSQL on port 5433 — no mocks:

- **`Library`** (~2,119 tests) — parsers, validator, matcher, repositories, run lifecycle.
- **`Crawler`** (~53) — spider emit rules, scheduling, watchdog, reconciler.
- **`Feature`** + **`Unit`** (~27, but 354 assertions) — the two big goldens plus route smoke tests.

`make test` runs all four in one process. That sharing is load-bearing: a
Laravel `TestCase` tears its application down but leaves `Model::$resolver`,
the facade root and the facades' resolved instances pointing at it, so
`Database::boot()` re-asserts all three whenever the current facade root can no
longer serve `db`. Drop that and every query in the Library and Crawler suites
fails with "Target class [config] does not exist". Fixtures are planted by the tests and cleaned up
after: **a tool that leaves its fixtures behind breaks the next one**, which
happened repeatedly while the goldens were being frozen (13,339 findings left
in place, a sentinel run with a fixed id that survived reseeds, a re-matched
catalogue). If a golden moves for no apparent reason, look for litter first.

### The characterisation goldens

These are the port's evidence, frozen while the Python stack still existed to
disagree with. Each was written by a differential tool that compared both
implementations and would only freeze once they already agreed — so what these
replay is Python's behaviour captured, not PHP's output blessed.

| Golden | Replayed by | Covers |
|---|---|---|
| `tests/golden/api_shapes.json` | `ApiShapeCharacterisationTest` | 79 GET endpoints: status + response type-skeleton |
| `tests/golden/mutation_cases.json` | `MutationCharacterisationTest` | 100 write-route cases, in sequence |
| `tests/golden/validate_findings.json` | `ValidateServiceCharacterisationTest` | 34 findings across all 20 issue types |
| `tests/golden/match_linkage.json` | `MatchServiceCharacterisationTest` | ISBN linkage + author backfill |
| `tests/golden/validator_cases.json` | `ItemValidatorCharacterisationTest` | 46 item-validation cases |
| `tests/golden/validate_predicates.json` | `ValidateHelpersDifferentialTest` | 1,823 predicate cases |
| `tests/golden/reaper_*.json` | `ReaperCharacterisationTest` | per-fixture reap verdicts |
| `tests/golden/canonical_expected.json` | `CanonicalBookCharacterisationTest` | canonical upsert |

**They cannot be regenerated.** The tools that wrote them were Python and are
gone, so a golden that fails is a regression to explain, not a file to refresh.

**Which freezes the fixture too.** `SyntheticShop` is the input the API and
write-route goldens were recorded over, so changing what it plants invalidates
them — and nothing can re-verify the new shapes against Python. Add rows for a
new test's benefit and those two goldens start failing with no honest way to
update them. If a test needs different data, plant it in the test, inside a
transaction, the way `ScheduleRunsTest` plants its own running run.

Two rules they depend on, both learned the hard way:

- **A golden can only describe data that comes back the same way every time.**
  The API and write-route goldens are taken over a database built from nothing
  (`database/schema` + `SyntheticShop`), not over a copy of the live catalogue — a
  reseed once turned a field from `str` into `null` and failed the test with
  nothing having regressed.
- **`SyntheticShop`** (`tests/Support/SyntheticShop.php`) is the fixture: 27
  rows that fire all 20 issue types plus their suppression cases, a matchable
  book, a canonical that disagrees with its shop_book, run history, a failure
  streak and a second shop. It refuses to build against anything but the test
  cluster, and refuses if any of its ISBNs already belongs to a real canonical.

## Post-Task Checklist

After completing any task that changes code, suggest to the user:

1. `make test` — all three suites. There are no images to rebuild: the crawler
   and dashboard run from the CLI, so a code change is live immediately.
2. After a schema change, `make schema-gate` — it builds a scratch database
   from `database/schema` and diffs it against the live schema. This is the check
   that catches enums, partial unique indexes, CHECK expressions and FK
   actions; a missing partial unique index once made a dead validator check
   look alive for months.
3. After a schema change, also run a one-URL scan
   (`php artisan crawler:run scan --shop=vaga --urls=<one-url>`) to confirm the models
   still match what the database has.
4. After deploying single-row restarts (2026-05-09): on shops with large
   stale-failed backlogs (humanitas, patogupirkti), the first scan may
   trigger an end-of-run retry sweep over hundreds–thousands of URLs.
   Watch heartbeat during the first run; if the sweep extends past
   STALL_TIMEOUT, the run will restart cleanly (single-row, capped at
   STALL_AUTO_RESUME_MAX restarts). To grandfather stale failures as
   exhausted before the first run, run:
   `UPDATE scrape_url_items SET attempts=3 WHERE status='failed';`
5. **Observability stack changes** (`monitoring/`, Grafana provisioning, Alloy config, Loki config): no rebuild — just `docker compose up -d loki alloy grafana` (or `docker compose restart grafana` for provisioning-only edits, `docker compose restart alloy` for Alloy config changes). Upstream images are pulled, not built.

### Observability label cardinality (Loki)

The Loki index can only afford low-cardinality labels. The four allowed labels are:
- `service` — bounded set. Compose service names (dashboard, scheduler, reaper, postgres, flaresolverr, loki, alloy, grafana), plus `scraper` for the per-spawn files. Nothing is *called* scraper any more; the name stays because those are the crawls' own logs whichever container spawned them, and it is what the dashboard panel queries.
- `level` — INFO / WARNING / ERROR / DEBUG / CRITICAL. **Mostly absent on PHP lines**: the crawler writes for humans ("done — 2 url(s), books added 0"), not with level prefixes. No panel filters on it. Postgres, Loki and Grafana's own logs still carry one.
- `role` — operator / cron / post-phase-auto / stall-resume / cron-chain / reconcile-restart. The first three are what the PHP stack writes.
- `shop` — vaga / pegasas / humanitas / patogupirkti / future shops

**Never promote `run_id` to a label.** It's unbounded and would explode the index. Filter via LogQL `|= "run_id=N"` instead.

Two things learned bringing this up on the PHP stack:

- **`service_name` was a fifth label, and Alloy could not drop it.** Loki 3.x
  derives one on ingestion from the first of `service_name`, `service`, `app`… it
  finds — duplicating `service` on every stream, for twice the series. Alloy has
  a `stage.label_drop` for it in both pipelines and it cannot work, because the
  label is added downstream. The fix is `limits_config.discover_service_name: []`
  in `monitoring/loki/loki-config.yml`.
- **`filename` must be dropped after extracting `role` and `shop`.** It contains
  a timestamp and is therefore unbounded. Individual runs remain searchable by
  the run ID in their log content without creating a stream per crawl.

Alloy also keeps only this project's containers now (`com.docker.compose.project == book-scraper`). The Docker socket shows every container on the host, so without that filter Loki was indexing an unrelated project's app/web/mysql/redis/mailpit logs.
Its storage path is a named volume so file positions survive restarts and old
spawn logs are not ingested again.

### Counter drift probe (single-row restart era)

With single-row restarts, old + new processes can briefly write to the same
`scrape_runs` row during handover (~60s window). Aggregate counters can
drift by tens of items. To check whether drift has crossed cosmetic levels:

```sql
SELECT id, urls_processed, urls_total,
       urls_processed - urls_total AS drift
FROM scrape_runs
WHERE urls_total IS NOT NULL AND urls_processed > urls_total
ORDER BY drift DESC LIMIT 10;
```

Drift of 1–10 across the fleet: cosmetic, ignore.
Drift of 50+ on a single run: investigate (process fencing may be needed —
see spec's Architectural alternatives section).

### Don't `kill -9` a runaway crawl

If a loop spawned several crawls, **don't** mass-`kill -9` them. Detached
processes killed that way leave open TCP sockets, and on macOS the Docker
networking shim can wedge for 5–10 minutes when that happens inside a
container. SIGTERM first: `bin/crawl` installs a termination handler that stops
the watchdog and lets the run finalise, so `close_reason` is persisted instead
of the run being left `running` for the reaper to find.

1. `kill <pid>` (SIGTERM) and give it the `stop_grace_period` it needs — the
   close path finalises the run and aborts in-flight queue items.
2. `php artisan runs:reap` if a run was still left non-terminal.
3. Only then SIGKILL.

## Code Conventions

- PHP 8.6, `declare(strict_types=1)` in every file
- `make lint` runs syntax checks, PHPStan/Larastan, ECS (the only PHP formatter; Pint is gone) and Rector dry-run. The rule sets follow ordaze-backend.
- Every enum lives in `app/Enums`. A constant stays in the class that uses it.
- PHPStan runs `app/` and `tests/` at max with strict, deprecation, and disallowed-call rules (`dd`, `dump`, `env()` outside `config/`). No baseline and no ignores: untyped values (rows, decoded JSON) are narrowed once, by `App\Repositories\DatabaseRow` in the app and `Tests\Support\Typed` in the tests.
- `tests/Architecture/ArchitectureTest.php` holds the layer rules (phpat) and runs inside PHPStan, not PHPUnit. When one fails, move the code.
- Tests get their database from `Tests\Support\TestDatabase::dsn()`, which gives every parallel Infection process its own one.
- Rector's `unlink` → `File::delete` rule is off: the watchdog child has no facade root.
- Commit directly on main (personal project, no branches)
- Tests use real PostgreSQL (Docker on port 5433), not mocks
- Items are plain arrays, validated by `ItemValidator` (`app/Crawler/ItemValidator.php`). It also scrubs invalid UTF-8: PostgreSQL rejects the whole row for one bad byte, and a book that cannot be persisted just goes stale — 23 vaga books did, for two months, because `Markdown::fromHtml` trimmed NBSP byte-wise and ate the lead byte of every `·`. Never `trim()` with a multibyte character in the list.
- Every `docker compose` PHP service has `DATABASE_URL` set to the same database as `DB_*`, so `docker compose exec dashboard php artisan crawler:run …` and the post-phase spawns inside a crawl child both work; `CrawlSpawner` prefers the DSN the process was booted with over Laravel config for that reason.

- vaga.lt strategy: Notion page "vaga.lt scraping strategy"
- pegasas.lt strategy: Notion page "pegasas.lt scraping strategy"
- Architecture: Notion page "Scraping Strategy & Architecture"
- Onboarding checklist + pitfalls: Notion page "📖 New Bookstore Onboarding Guide"
