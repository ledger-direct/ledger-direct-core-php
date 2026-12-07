<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Price;

use Brick\Math\RoundingMode;
use Hardcastle\LedgerDirect\Core\Clock\SystemClock;
use Hardcastle\LedgerDirect\Core\Payment\FloatDecimal;
use Hardcastle\LedgerDirect\Core\Xrpl\StablecoinRegistry;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Throwable;

final class PriceService
{
    /**
     * The `v1` marker lets a change to the oracle set invalidate every
     * entry at once. Dots are PSR-16-legal key characters; `{}()/\@:` are
     * reserved and must not appear.
     */
    private const CACHE_KEY_PREFIX = 'ledger-direct.rate.v1';

    public const DEFAULT_FRESH_TTL_SECONDS = 60;

    /** How far past the fresh TTL a rate may still be served when every oracle is down. */
    private const STALE_MULTIPLIER = 5;

    private readonly StablecoinRegistry $stablecoinRegistry;

    private readonly ClockInterface $clock;

    /**
     * $rateCache is optional: without it the service behaves exactly as it
     * did before caching existed — every quote hits the oracles. The core
     * stores nothing itself; where the bytes land is the platform's
     * business, exactly as with XrplTransactionRepositoryInterface. The
     * cache must be shared across requests: a checkout render *is* a
     * request, so a per-process array would buy nothing.
     *
     * $clock decides how old a cached rate is; the wall clock by default,
     * a frozen one in tests so freshness and the stale horizon can be
     * crossed without sleeping.
     */
    public function __construct(
        private readonly ClientInterface $httpClient,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly LoggerInterface $logger,
        private readonly ?CacheInterface $rateCache = null,
        private readonly int $freshTtlSeconds = self::DEFAULT_FRESH_TTL_SECONDS,
        ?ClockInterface $clock = null,
    ) {
        $this->stablecoinRegistry = new StablecoinRegistry();
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * brick/math renamed its RoundingMode cases from SCREAMING_SNAKE to
     * PascalCase in 0.15.0 — `HALF_UP` became `HalfUp`, with no alias
     * (an enum case cannot have one). Resolving the case by name is what
     * lets the constraint span 0.12–0.20 instead of pinning one 0.x minor.
     *
     * That span is not cosmetic: this package gets bundled into a shop's
     * vendor/, so a narrow pin drags the whole installation onto our
     * version — and a shop forced down to 0.12 fatals anywhere *its own*
     * code uses the PascalCase cases. A library must not pick the app's
     * brick/math.
     */
    private static function halfUp(): RoundingMode
    {
        static $mode = null;

        if ($mode === null) {
            $name = defined(RoundingMode::class . '::HalfUp') ? 'HalfUp' : 'HALF_UP';
            /** @var RoundingMode $mode */
            $mode = constant(RoundingMode::class . '::' . $name);
        }

        return $mode;
    }

    /**
     * Fills the quote fragment of a payment — asset, currency, pairing,
     * rate, requested amount. Has no destination-account/tag inputs, so it
     * cannot build a full PaymentIntent by itself; see INVARIANTS.md.
     */
    public function getCryptoPriceForOrder(
        float $total,
        string $quoteCurrency,
        string $baseAsset,
        string $network,
    ): PriceQuote {
        if (!in_array($baseAsset, [XrpPriceProvider::CRYPTO_CODE, RlusdPriceProvider::CRYPTO_CODE, UsdcPriceProvider::CRYPTO_CODE, XahPriceProvider::CRYPTO_CODE], true)) {
            // Before any oracle work: an XLM or EURC caller must learn it is on the
            // wrong method, not that an oracle happened to have no rate.
            throw new InvalidArgumentException(
                "'{$baseAsset}' is not an XRPL asset; use quoteAmount() and the chain's own envelope."
            );
        }

        $quote = $this->quoteAmount($total, $quoteCurrency, $baseAsset, $network);

        $amountRequested = match ($baseAsset) {
            // A native amount is the number itself, on the XRP Ledger and on Xahau.
            XrpPriceProvider::CRYPTO_CODE, XahPriceProvider::CRYPTO_CODE => (float) $quote->amount,
            RlusdPriceProvider::CRYPTO_CODE => $this->stablecoinRegistry->getRLUSDAmount($network, $quote->amount),
            UsdcPriceProvider::CRYPTO_CODE => $this->stablecoinRegistry->getUSDCAmount($network, $quote->amount),
            default => throw new InvalidArgumentException(
                "'{$baseAsset}' is not an XRPL asset; use quoteAmount() and the chain's own envelope."
            ),
        };

        return new PriceQuote(
            baseAsset: $quote->baseAsset,
            quoteCurrency: $quote->quoteCurrency,
            pairing: $quote->pairing,
            exchangeRate: $quote->exchangeRate,
            amountRequested: $amountRequested,
        );
    }

    /**
     * Rate and amount only, for any asset the core can price — no chain
     * envelope. This is what a chain's intent service builds on; XRPL's
     * getCryptoPriceForOrder() is this plus the XRPL registry's wrapping.
     * The amount is a decimal string at the asset's scale, rounded half-up.
     */
    public function quoteAmount(
        float $total,
        string $quoteCurrency,
        string $baseAsset,
        string $network,
    ): AmountQuote {
        [$provider, $roundPlaces] = $this->providerFor($baseAsset);

        $exchangeRate = $this->exchangeRate($provider, $baseAsset, $quoteCurrency, $network);

        $amount = FloatDecimal::of($total)
            ->dividedBy(FloatDecimal::of($exchangeRate), $roundPlaces, self::halfUp());

        return new AmountQuote(
            baseAsset: $baseAsset,
            quoteCurrency: $quoteCurrency,
            pairing: $baseAsset . '/' . $quoteCurrency,
            exchangeRate: $exchangeRate,
            amount: (string) $amount,
        );
    }

    /**
     * The rate for a pairing, cached when a cache was injected.
     *
     * Two tiers: a fresh entry (younger than $freshTtlSeconds) is served
     * outright, no oracle call. Beyond that the oracles are asked again —
     * and only if *they* fail does a stale entry get served, up to the
     * stale horizon. Oracles that answer and disagree have not failed in
     * that sense: the prices are in doubt, so there is no rate. That middle tier is the real point of caching here:
     * without it a single oracle hiccup makes the payment method vanish
     * mid-checkout; with it, the rate is merely a minute old.
     *
     * Only the rate is cached, never a PriceQuote — the amount depends on
     * the order total, the rate doesn't. Failures are never cached: a
     * cached failure would block checkout.
     */
    private function exchangeRate(
        AbstractPriceProvider $provider,
        string $baseAsset,
        string $quoteCurrency,
        string $network,
    ): float {
        if ($this->rateCache === null) {
            return $this->fetchRate($provider, $baseAsset, $quoteCurrency);
        }

        $key = self::cacheKey($network, $baseAsset, $quoteCurrency);
        $entry = $this->readEntry($key);
        $now = $this->clock->now()->getTimestamp();

        if ($entry !== null && $now - $entry['fetched_at'] <= $this->freshTtlSeconds) {
            return $entry['rate'];
        }

        try {
            $rate = $this->fetchRate($provider, $baseAsset, $quoteCurrency);
        } catch (OraclesDisagreeException $exception) {
            throw $exception;
        } catch (PriceUnavailableException $exception) {
            if ($entry !== null && $now - $entry['fetched_at'] <= $this->staleHorizonSeconds()) {
                $this->logger->warning('LedgerDirect: serving a stale exchange rate; no oracle was reachable', [
                    'pairing' => $baseAsset . '/' . $quoteCurrency,
                    'network' => $network,
                    'age_seconds' => $now - $entry['fetched_at'],
                    'reason' => $exception->getMessage(),
                ]);

                return $entry['rate'];
            }

            throw $exception;
        }

        $this->writeEntry($key, ['rate' => $rate, 'fetched_at' => $now]);

        return $rate;
    }

    private function fetchRate(AbstractPriceProvider $provider, string $baseAsset, string $quoteCurrency): float
    {
        $exchangeRate = $provider->getCurrentExchangeRate($quoteCurrency);

        if ($exchangeRate === false) {
            $pairing = "{$baseAsset}/{$quoteCurrency}";

            throw $provider->oraclesDisagreed()
                ? new OraclesDisagreeException("No usable price for {$pairing}: the oracles disagree.")
                : new PriceUnavailableException("No usable price for {$pairing}: all oracles failed.");
        }

        return $exchangeRate;
    }

    /**
     * A broken cache must never take the checkout down with it: an
     * unreachable Redis degrades to "no cache", not to "no payment". The
     * shape of what came back is validated too — a foreign or outdated
     * entry under the same key must read as a miss, not raise a TypeError.
     *
     * @return array{rate: float, fetched_at: int}|null null on a miss, an
     *         unusable entry, or a cache that threw
     */
    private function readEntry(string $key): ?array
    {
        try {
            $entry = $this->rateCache?->get($key);
        } catch (Throwable $exception) {
            $this->logger->warning('LedgerDirect: rate cache read failed', [
                'key' => $key,
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }

        if (!is_array($entry) || !is_int($entry['fetched_at'] ?? null)) {
            return null;
        }

        /*
         * int is accepted alongside float on purpose: a backend that stores
         * the entry as JSON (PrestaShop's planned table does) hands a rate
         * of exactly 3.0 back as int 3, which would otherwise read as a
         * permanent miss for every whole-number rate.
         */
        $rate = $entry['rate'] ?? null;
        if (!is_float($rate) && !is_int($rate)) {
            return null;
        }

        // An amount is the total divided by the rate. This service only ever writes a
        // positive, finite one; anything else under the key is not a rate.
        if (!is_finite((float) $rate) || $rate <= 0) {
            return null;
        }

        return ['rate' => (float) $rate, 'fetched_at' => $entry['fetched_at']];
    }

    /**
     * Written with the *stale horizon* as the PSR-16 TTL, not the fresh
     * TTL: PSR-16 cannot hand back an expired value, so freshness is
     * carried inside the entry instead. There is no other way to do
     * stale-while-error on PSR-16.
     *
     * @param array{rate: float, fetched_at: int} $entry
     */
    private function writeEntry(string $key, array $entry): void
    {
        try {
            $this->rateCache?->set($key, $entry, $this->staleHorizonSeconds());
        } catch (Throwable $exception) {
            $this->logger->warning('LedgerDirect: rate cache write failed', [
                'key' => $key,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    private function staleHorizonSeconds(): int
    {
        return $this->freshTtlSeconds * self::STALE_MULTIPLIER;
    }

    /**
     * The network must be part of the key, or mainnet and testnet rates
     * collide.
     */
    private static function cacheKey(string $network, string $baseAsset, string $quoteCurrency): string
    {
        return implode('.', [
            self::CACHE_KEY_PREFIX,
            $network,
            strtoupper($baseAsset),
            strtoupper($quoteCurrency),
        ]);
    }

    /**
     * @return array{0: AbstractPriceProvider, 1: int}
     */
    private function providerFor(string $baseAsset): array
    {
        return match ($baseAsset) {
            XrpPriceProvider::CRYPTO_CODE => [
                new XrpPriceProvider($this->httpClient, $this->requestFactory, $this->logger),
                XrpPriceProvider::ROUND_PLACES,
            ],
            RlusdPriceProvider::CRYPTO_CODE => [
                new RlusdPriceProvider($this->httpClient, $this->requestFactory, $this->logger),
                RlusdPriceProvider::ROUND_PLACES,
            ],
            UsdcPriceProvider::CRYPTO_CODE => [
                new UsdcPriceProvider($this->httpClient, $this->requestFactory, $this->logger),
                UsdcPriceProvider::ROUND_PLACES,
            ],
            XlmPriceProvider::CRYPTO_CODE => [
                new XlmPriceProvider($this->httpClient, $this->requestFactory, $this->logger),
                XlmPriceProvider::ROUND_PLACES,
            ],
            EurcPriceProvider::CRYPTO_CODE => [
                new EurcPriceProvider($this->httpClient, $this->requestFactory, $this->logger),
                EurcPriceProvider::ROUND_PLACES,
            ],
            XahPriceProvider::CRYPTO_CODE => [
                new XahPriceProvider($this->httpClient, $this->requestFactory, $this->logger),
                XahPriceProvider::ROUND_PLACES,
            ],
            default => throw new InvalidArgumentException("Unsupported base_asset '{$baseAsset}'."),
        };
    }
}
