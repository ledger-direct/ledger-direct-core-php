# ledger-direct-core

Platform-agnostic PHP core for LedgerDirect: the XRPL/commerce logic (price conversion, oracle set,
stablecoin registry, transaction sync) shared across every LedgerDirect plugin.

Composer package: `hardcastle/ledger-direct-core`. No framework dependency, no concrete Guzzle, no
`xrpl_php`. Depends only on the PSR interfaces (`psr/http-client`, `psr/http-factory`, `psr/log`,
`psr/simple-cache`, `psr/clock`) plus `brick/math` for exact decimal arithmetic — pure PHP, no
required extensions.

The contract this package guarantees — metadata field shapes, conversion/rounding rules, the
settlement decision, the payment-status payload, the stablecoin registry, the oracle set, table
naming — is defined in
[`INVARIANTS.md`](INVARIANTS.md) and is not to be changed without a semver-major bump (LD-0017;
before 1.0, the next minor version, which a caret constraint such as `^0.13` does not take).

## Naming across languages

| Language | Repo | Package |
|---|---|---|
| PHP | `ledger-direct-core-php` | `hardcastle/ledger-direct-core` (Composer) |
| JS (later) | `ledger-direct-core-js` | `@ledger-direct/core` (npm scope) |
| Ruby (later) | `ledger-direct-core-rb` | `ledger-direct-core` (gem) |

Namespace: `Hardcastle\LedgerDirect\Core\…`.

## Wiring

One composition root, every port in once, every service out:

```php
use Hardcastle\LedgerDirect\Core\LedgerDirect;

$core = LedgerDirect::create(
    $httpClient,            // PSR-18
    $requestFactory,        // PSR-17
    $streamFactory,         // PSR-17
    $logger,                // PSR-3
    $transactionRepository, // your XrplTransactionRepositoryInterface
    $configProvider,        // your ConfigProviderInterface
    $cache,                 // PSR-16, optional: rate cache + sync throttle
    $clock,                 // PSR-20, optional: defaults to the wall clock
);

$core->paymentIntentService()->quoteForOrder($total, 'EUR', 'XRP');
$core->syncThrottle()?->syncIfDue($core->syncService(), $account, $network);
$core->paymentStatus($intent)->toArray();
// With a refund repository: $core->paymentStatus($intent, $core->refundService()->holdOn($intent, $orderReference))
```

Services are built lazily and memoised. This is the object a Laravel service provider binds and
a facade points at, or a Symfony bundle registers as one service — the core itself holds no
static state and ships no facade. Table DDL for your migration comes from `Xrpl\Schema`.

Stellar is a second chain with its own root, `Stellar\LedgerDirectStellar::create(...)`, taking
the same cross-cutting objects plus a `StellarPaymentRepositoryInterface`; a shop accepting both
chains holds both roots. Its tables come from `Stellar\Schema`; XLM, USDC and EURC are supported, the issuers live in
`Stellar\StablecoinRegistry` (see `INVARIANTS.md`, "Stellar"). The opt-in integration suite has a
Stellar half too (`--testsuite integration`, live Horizon testnet).

Xahau, which speaks the XRP Ledger's protocol on its own network, needs no root of its own:
`LedgerDirect::create(..., chain: 'XAHAU')` gives the same services against Xahau's nodes, with the
tables from `Xrpl\Schema::tables('XAHAU')`. XAH is supported (see `INVARIANTS.md`, "Xahau").

`ChainCatalog` describes what the core can do as data — chains, networks, assets, account formats
with checksum verification,
the identifier a customer puts on a payment — so a platform's configuration screen renders one
panel per chain from it instead of hand-coding every chain.

## Local setup

The git repo root is the project root — `docker-compose.yml`, `src/`, `tests/` all live directly in
the repo, nothing wraps it. `src/` is the PSR-4 source directory.

```
docker compose build
docker compose run --rm php composer install
docker compose run --rm php vendor/bin/phpunit
XDEBUG_MODE=coverage docker compose run --rm php vendor/bin/phpunit --coverage-text
```

Requires PHP `^8.2`; CI runs the matrix `8.2` / `8.3` / `8.4`.

## Running tests

How the whole of LedgerDirect is tested — core, package, the four plugins, the nightly end-to-end runs and
the manual cases, with what each layer catches — is in [`docs/testing.md`](docs/testing.md). This section is
about this repository.

`vendor/bin/phpunit` (no flags — this is what CI runs) executes only the **unit** suite: no network
access, all HTTP is against a fake PSR-18 client. There's also a separate, opt-in **integration**
suite that hits the real Binance/Coingecko/Kraken APIs to check the oracle parsing still matches
what those services actually return — deliberately excluded from the default run and from CI, since
it depends on network access and third-party rate limits, not something to gate merges on.

```
docker compose run --rm php vendor/bin/phpunit                        # unit suite (default)
docker compose run --rm php vendor/bin/phpunit --testsuite integration # real oracle APIs, needs network
```

Run the integration suite deliberately (e.g. after touching an `Oracle` class) — it's not
CI-gating, and it can be flaky against live, rate-limited third-party APIs.

### Testing kit for adapters

`src/Testing/` ships with the package: `InMemoryXrplTransactionRepository`, `FakeHttpClient`,
`FakeConfigProvider`, `InMemoryCache`, `RecordingLogger` and `FrozenClock`, so an adapter can test
its services without a database or network. `XrplTransactionRepositoryContractTestCase` is the
contract every repository implementation has to keep — extend it, implement `repository()`, and
the newest-first ordering, the per-network cursor and the random counter start are covered. It
needs PHPUnit, which the core only suggests.

For refunds the kit has `InMemoryRefundRepository` and `RefundRepositoryContractTestCase`: the
four unique rules, the versioned update and the queries a repository for
`Port\RefundRepositoryInterface` has to keep (`INVARIANTS.md`, "Refund").

## Continuous integration

`ci.yml` ends in one job that sums up the others, *CI passed*, the check a merge into `master`
requires. A job skipped on purpose (a pull request that changes only documentation) counts as
passed, a failed or cancelled one does not. `ci.yml` also runs the whole suite every Monday.

The rules for `master` are a GitHub ruleset, kept in `.github/rulesets/master.json`: changes only
through a pull request, no approval needed, *CI passed* green on its last commit, merged as a squash
or a merge commit; no force push, no deletion. Repository admins may merge a pull request without
the checks, never push to `master` directly. A change to the rules is a pull request that changes
the file; after the merge it is applied on GitHub (`gh api -X PUT repos/<owner>/<repo>/rulesets/<id>
--input .github/rulesets/master.json`, the first time `-X POST repos/<owner>/<repo>/rulesets`).
Every Monday, and on demand, `ci.yml` checks that the ruleset on GitHub matches the file
(`.github/rulesets/check.sh`). Who may bypass the rules is not part of that check: GitHub shows the
bypass list only to admins of the repository.

Tags have a ruleset of their own, `.github/rulesets/tags.json`: a tag can be created, never moved
or deleted, so a version on Packagist always stands for the same commit. It is applied and checked
the same way.

## Distribution

At dev time this is a versioned Composer package. At release time it is bundled into each
platform plugin's `vendor/` — end customers get the bundled module, not a standalone
`composer require`. See `CLAUDE.md` (private handover, not part of this repo) for the full
per-platform packaging plan.
