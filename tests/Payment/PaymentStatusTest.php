<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Tests\Payment;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use PHPUnit\Framework\TestCase;

final class PaymentStatusTest extends TestCase
{
    private const NOW = 1_700_000_000;

    private const USDC = [
        'currency' => '5553444300000000000000000000000000000000',
        'issuer' => 'rHuGNhqTG32mfmAvWA8hUyWRLV3tCSwKQt',
    ];

    private SettlementPolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new SettlementPolicy();
    }

    public function testNothingPaidAndAValidQuoteIsWaitingWithTheSecondsLeft(): void
    {
        $status = $this->derive($this->xrpQuote(100.0, expiry: self::NOW + 480));

        self::assertSame(PaymentStatus::WAITING, $status->state());
        self::assertFalse($status->isTerminal());
        self::assertSame([
            'schema_version' => 2,
            'state' => 'waiting',
            'base_asset' => 'XRP',
            'amount_requested' => 100.0,
            'amount_paid' => null,
            'shortfall' => null,
            'seconds_left' => 480,
            'refund' => null,
        ], $status->toArray());
    }

    public function testNothingPaidAndAnExpiredQuoteIsExpired(): void
    {
        $status = $this->derive($this->xrpQuote(100.0, expiry: self::NOW - 1));

        self::assertSame(PaymentStatus::EXPIRED, $status->state());
        self::assertFalse($status->isTerminal());
        self::assertSame([
            'schema_version' => 2,
            'state' => 'expired',
            'base_asset' => 'XRP',
            'amount_requested' => 100.0,
            'amount_paid' => null,
            'shortfall' => null,
            'seconds_left' => null,
            'refund' => null,
        ], $status->toArray());
    }

    /**
     * The boundary is part of the contract: a quote whose expiry equals the current second is
     * already expired, so `seconds_left` is never 0 in `waiting`.
     */
    public function testAQuoteExpiresAtItsExpiryTimestampNotAfterIt(): void
    {
        self::assertSame(PaymentStatus::WAITING, $this->derive($this->xrpQuote(100.0, expiry: self::NOW + 1))->state());
        self::assertSame(1, $this->derive($this->xrpQuote(100.0, expiry: self::NOW + 1))->toArray()['seconds_left']);
        self::assertSame(PaymentStatus::EXPIRED, $this->derive($this->xrpQuote(100.0, expiry: self::NOW))->state());
    }

    /**
     * PaymentIntent allows a quote without an expiry. It never expires, and there is no countdown
     * to show — `seconds_left` is null, not some invented large number.
     */
    public function testAQuoteWithoutAnExpiryWaitsForeverWithNoCountdown(): void
    {
        $status = $this->derive($this->xrpQuote(100.0, expiry: null));

        self::assertSame(PaymentStatus::WAITING, $status->state());
        self::assertNull($status->toArray()['seconds_left']);
    }

    public function testAnUnderpaymentInTheQuotedAssetIsPartial(): void
    {
        $intent = $this->xrpQuote(26.75411, expiry: self::NOW + 480)->withFulfillment('H', 0.84);
        $status = $this->derive($intent);

        self::assertSame(PaymentStatus::PARTIAL, $status->state());
        self::assertFalse($status->isTerminal());
        self::assertSame([
            'schema_version' => 2,
            'state' => 'partial',
            'base_asset' => 'XRP',
            'amount_requested' => 26.75411,
            'amount_paid' => 0.84,
            'shortfall' => 25.91411,
            'seconds_left' => null,
            'refund' => null,
        ], $status->toArray());
    }

    /**
     * The shortfall takes the shape of the request, so an adapter formats it with the same code
     * path: an IssuedCurrencyAmount carrying the *quoted* currency and issuer.
     */
    public function testAnIssuedCurrencyShortfallCarriesTheQuotedCurrencyAndIssuer(): void
    {
        $intent = $this->usdcQuote('39.00')->withFulfillment('H', self::USDC + ['value' => '30']);
        $status = $this->derive($intent);

        self::assertSame(PaymentStatus::PARTIAL, $status->state());
        self::assertSame(self::USDC + ['value' => '30'], $status->toArray()['amount_paid']);
        self::assertSame([
            'currency' => self::USDC['currency'],
            'value' => '9',
            'issuer' => self::USDC['issuer'],
        ], $status->toArray()['shortfall']);
    }

    /**
     * The customer paid, their wallet says so, and it was a different token. `amount_paid` shows
     * what actually arrived — the adapter can name the wrong token — while `shortfall` is the
     * whole request in the *quoted* asset: nothing was credited.
     */
    public function testAPaymentInAnotherAssetIsWrongAssetWithTheFullAmountStillDue(): void
    {
        $rlusdFromRightIssuer = [
            'currency' => '524C555344000000000000000000000000000000',
            'issuer' => self::USDC['issuer'],
            'value' => '39',
        ];
        $status = $this->derive($this->usdcQuote('39.00')->withFulfillment('H', $rlusdFromRightIssuer));

        self::assertSame(PaymentStatus::WRONG_ASSET, $status->state());
        self::assertFalse($status->isTerminal());
        self::assertSame($rlusdFromRightIssuer, $status->toArray()['amount_paid']);
        self::assertSame([
            'currency' => self::USDC['currency'],
            'value' => '39',
            'issuer' => self::USDC['issuer'],
        ], $status->toArray()['shortfall']);
    }

    /**
     * Across asset classes the shortfall keeps the requested shape: a float for the XRP order
     * paid with a token, the quoted envelope for the token order paid with XRP. amount_paid is
     * the delivered asset either way, so the page can name it.
     */
    public function testAPaymentInTheOtherAssetClassIsWrongAssetWithTheShortfallInTheRequestedShape(): void
    {
        $tokenForXrp = $this->derive($this->xrpQuote(0.80674)->withFulfillment('H', self::USDC + ['value' => '0.80']));
        self::assertSame(PaymentStatus::WRONG_ASSET, $tokenForXrp->state());
        self::assertSame(self::USDC + ['value' => '0.80'], $tokenForXrp->toArray()['amount_paid']);
        self::assertSame(0.80674, $tokenForXrp->toArray()['shortfall']);

        $xrpForToken = $this->derive($this->usdcQuote('39.00')->withFulfillment('H', 39.0));
        self::assertSame(PaymentStatus::WRONG_ASSET, $xrpForToken->state());
        self::assertSame(39.0, $xrpForToken->toArray()['amount_paid']);
        self::assertSame(['currency' => self::USDC['currency'], 'value' => '39', 'issuer' => self::USDC['issuer']], $xrpForToken->toArray()['shortfall']);
    }

    public function testAWrongIssuerIsWrongAssetToo(): void
    {
        $usdcFromSomebodyElse = ['currency' => self::USDC['currency'], 'issuer' => 'rSomebodyElse', 'value' => '39'];

        $status = $this->derive($this->usdcQuote('39.00')->withFulfillment('H', $usdcFromSomebodyElse));

        self::assertSame(PaymentStatus::WRONG_ASSET, $status->state());
    }

    public function testAFullPaymentIsSettledAndTerminal(): void
    {
        $status = $this->derive($this->xrpQuote(100.0, expiry: self::NOW + 480)->withFulfillment('H', 100.0));

        self::assertSame(PaymentStatus::SETTLED, $status->state());
        self::assertTrue($status->isTerminal());
        self::assertSame([
            'schema_version' => 2,
            'state' => 'settled',
            'base_asset' => 'XRP',
            'amount_requested' => 100.0,
            'amount_paid' => 100.0,
            'shortfall' => null,
            'seconds_left' => null,
            'refund' => null,
        ], $status->toArray());
    }

    public function testSettlementFollowsThePolicyNotAnExactComparison(): void
    {
        $withinTolerance = $this->xrpQuote(100.0)->withFulfillment('H', 99.85);
        $overpaid = $this->usdcQuote('39.00')->withFulfillment('H', self::USDC + ['value' => '40.5']);

        self::assertSame(PaymentStatus::SETTLED, $this->derive($withinTolerance)->state());
        self::assertSame(PaymentStatus::SETTLED, $this->derive($overpaid)->state());
        self::assertSame(PaymentStatus::PARTIAL, $this->derive($this->xrpQuote(100.0)->withFulfillment('H', 99.8499), new SettlementPolicy())->state());
        self::assertSame(PaymentStatus::PARTIAL, $this->derive($this->xrpQuote(100.0)->withFulfillment('H', 99.85), new SettlementPolicy('0'))->state());
    }

    /**
     * The derivation order is part of the contract. Real money on an expired quote is `partial`
     * or `wrong_asset`, never `expired`; a settling payment is `settled` whatever the clock says.
     */
    public function testAPaymentOnAnExpiredQuoteIsReportedBeforeTheExpiry(): void
    {
        $expired = self::NOW - 3600;

        self::assertSame(
            PaymentStatus::PARTIAL,
            $this->derive($this->xrpQuote(100.0, expiry: $expired)->withFulfillment('H', 10.0))->state(),
        );
        self::assertSame(
            PaymentStatus::WRONG_ASSET,
            $this->derive($this->usdcQuote('39.00', expiry: $expired)->withFulfillment('H', ['currency' => self::USDC['currency'], 'issuer' => 'rSomebodyElse', 'value' => '39']))->state(),
        );
        self::assertSame(
            PaymentStatus::SETTLED,
            $this->derive($this->xrpQuote(100.0, expiry: $expired)->withFulfillment('H', 100.0))->state(),
        );
    }

    public function testOnlySettledAndRefundAreTerminal(): void
    {
        $statuses = [
            'waiting' => $this->derive($this->xrpQuote(100.0, expiry: self::NOW + 480)),
            'expired' => $this->derive($this->xrpQuote(100.0, expiry: self::NOW - 1)),
            'partial' => $this->derive($this->xrpQuote(100.0)->withFulfillment('H', 10.0)),
            'wrong_asset' => $this->derive($this->usdcQuote('39.00')->withFulfillment('H', ['currency' => self::USDC['currency'], 'issuer' => 'rSomebodyElse', 'value' => '39'])),
            'settled' => $this->derive($this->xrpQuote(100.0)->withFulfillment('H', 100.0)),
            'refund' => $this->derive($this->xrpQuote(100.0)->withFulfillment('H', 10.0), hold: PaymentStatus::HOLD_OPEN),
        ];

        foreach ($statuses as $expected => $status) {
            self::assertSame($expected, $status->state());
            self::assertSame(in_array($expected, ['settled', 'refund'], true), $status->isTerminal(), $expected);
        }
    }

    /**
     * A refund of the order's money holds the order: whatever arrived, the status is `refund`,
     * never `settled`, and it asks for nothing. Each state the order would otherwise have.
     */
    public function testAHoldComesBeforeEveryOtherState(): void
    {
        $orders = [
            'settled' => $this->xrpQuote(100.0)->withFulfillment('H', 100.0),
            'partial' => $this->xrpQuote(100.0)->withFulfillment('H', 10.0),
            'partial, expired' => $this->xrpQuote(100.0, expiry: self::NOW - 1)->withFulfillment('H', 10.0),
            'wrong_asset' => $this->usdcQuote('39.00')->withFulfillment('H', ['currency' => self::USDC['currency'], 'issuer' => 'rSomebodyElse', 'value' => '39']),
            'waiting' => $this->xrpQuote(100.0, expiry: self::NOW + 480),
            'expired' => $this->xrpQuote(100.0, expiry: self::NOW - 1),
            'a recorded native zero' => $this->xrpQuote(100.0)->withFulfillment('H', 0.0),
            'a recorded token zero' => $this->usdcQuote('39.00')->withFulfillment('H', self::USDC + ['value' => '0.00']),
        ];

        foreach ([PaymentStatus::HOLD_OPEN, PaymentStatus::HOLD_EXECUTED] as $hold) {
            foreach ($orders as $name => $intent) {
                $status = $this->derive($intent, hold: $hold);
                $payload = $status->toArray();

                self::assertSame(PaymentStatus::REFUND, $status->state(), "{$name}, {$hold}");
                self::assertSame($hold, $payload['refund'], "{$name}, {$hold}");
                self::assertSame($this->derive($intent)->toArray()['amount_paid'], $payload['amount_paid'], "{$name}, {$hold}: what arrived, as without the hold");
                self::assertNull($payload['shortfall'], "{$name}, {$hold}: nothing is asked for");
                self::assertNull($payload['seconds_left'], "{$name}, {$hold}: no countdown");
            }
        }
    }

    public function testAHeldOrderCarriesWhatArrivedInEitherAmountShape(): void
    {
        $xrp = $this->derive($this->xrpQuote(40.0)->withFulfillment('H', 64.0), hold: PaymentStatus::HOLD_EXECUTED)->toArray();
        $usdc = $this->derive($this->usdcQuote('39.00')->withFulfillment('H', self::USDC + ['value' => '50']), hold: PaymentStatus::HOLD_OPEN)->toArray();

        self::assertSame([
            'schema_version' => 2,
            'state' => 'refund',
            'base_asset' => 'XRP',
            'amount_requested' => 40.0,
            'amount_paid' => 64.0,
            'shortfall' => null,
            'seconds_left' => null,
            'refund' => 'executed',
        ], $xrp);
        self::assertSame(self::USDC + ['value' => '50'], $usdc['amount_paid']);
        self::assertSame('open', $usdc['refund']);
        self::assertSame(array_keys($xrp), array_keys($usdc));
    }

    public function testAHeldOrderOnWhichNothingArrivedHasNoAmountPaid(): void
    {
        $payload = $this->derive($this->xrpQuote(100.0, expiry: self::NOW - 1), hold: PaymentStatus::HOLD_OPEN)->toArray();

        self::assertSame('refund', $payload['state']);
        self::assertNull($payload['amount_paid']);
    }

    public function testOnlyTheTwoHoldsAreAccepted(): void
    {
        foreach (['', 'cancelled', 'OPEN', 'refund'] as $hold) {
            try {
                $this->derive($this->xrpQuote(100.0), hold: $hold);
                self::fail("'{$hold}' was taken as a hold");
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString("'{$hold}'", $exception->getMessage());
            }
        }
    }

    public function testWithoutAHoldTheRefundKeyIsNullInEveryState(): void
    {
        $intents = [
            $this->xrpQuote(100.0, expiry: self::NOW + 480),
            $this->xrpQuote(100.0, expiry: self::NOW - 1),
            $this->xrpQuote(100.0)->withFulfillment('H', 10.0),
            $this->xrpQuote(100.0)->withFulfillment('H', 100.0),
            $this->usdcQuote('39.00')->withFulfillment('H', ['currency' => self::USDC['currency'], 'issuer' => 'rSomebodyElse', 'value' => '39']),
        ];

        foreach ($intents as $intent) {
            $payload = $this->derive($intent)->toArray();
            self::assertArrayHasKey('refund', $payload);
            self::assertNull($payload['refund'], $payload['state']);
            self::assertNotSame('refund', $payload['state']);
        }
    }

    public function testTheClockDefaultsToNow(): void
    {
        $status = PaymentStatus::fromIntent($this->xrpQuote(100.0, expiry: time() + 3600), $this->policy);

        self::assertSame(PaymentStatus::WAITING, $status->state());
        self::assertGreaterThan(3500, $status->toArray()['seconds_left']);
        self::assertLessThanOrEqual(3600, $status->toArray()['seconds_left']);
    }

    public function testThePayloadIsTheSameForBothAmountShapes(): void
    {
        $xrp = $this->derive($this->xrpQuote(100.0)->withFulfillment('H', 10.0))->toArray();
        $usdc = $this->derive($this->usdcQuote('39.00')->withFulfillment('H', self::USDC + ['value' => '30']))->toArray();

        self::assertSame(array_keys($xrp), array_keys($usdc));
        self::assertSame('schema_version', array_key_first($xrp));
        self::assertSame(2, PaymentStatus::SCHEMA_VERSION);
        self::assertSame(PaymentStatus::SCHEMA_VERSION, $xrp['schema_version']);
        self::assertSame(['schema_version', 'state', 'base_asset', 'amount_requested', 'amount_paid', 'shortfall', 'seconds_left', 'refund'], array_keys($xrp));
    }

    /**
     * Settlement vector A-020: a recorded zero is no payment. The order waits like one with
     * nothing on it, expires like one, and shows no amount paid — in whatever asset the zero is.
     */
    public function testARecordedZeroWaitsAndExpiresLikeNothingArrived(): void
    {
        $wrongIssuer = ['currency' => self::USDC['currency'], 'issuer' => 'rSomebodyElse', 'value' => '0'];

        $zeros = [
            'native zero' => fn (?int $expiry): PaymentIntent => $this->xrpQuote(2.0, $expiry)->withFulfillment('H', 0.0),
            'quoted token zero' => fn (?int $expiry): PaymentIntent => $this->usdcQuote('2', $expiry)->withFulfillment('H', self::USDC + ['value' => '0.00']),
            'token zero from another issuer' => fn (?int $expiry): PaymentIntent => $this->usdcQuote('2', $expiry)->withFulfillment('H', $wrongIssuer),
            'token zero on a native quote' => fn (?int $expiry): PaymentIntent => $this->xrpQuote(2.0, $expiry)->withFulfillment('H', self::USDC + ['value' => '0']),
        ];

        foreach ($zeros as $case => $intent) {
            $waiting = $this->derive($intent(self::NOW + 60))->toArray();
            self::assertSame(PaymentStatus::WAITING, $waiting['state'], $case);
            self::assertSame(60, $waiting['seconds_left'], $case);
            self::assertNull($waiting['amount_paid'], $case);
            self::assertNull($waiting['shortfall'], $case);

            $expired = $this->derive($intent(self::NOW - 1))->toArray();
            self::assertSame(PaymentStatus::EXPIRED, $expired['state'], $case);
            self::assertNull($expired['amount_paid'], $case);
        }
    }

    private function derive(PaymentIntent $intent, ?SettlementPolicy $policy = null, ?string $hold = null): PaymentStatus
    {
        return PaymentStatus::fromIntent($intent, $policy ?? $this->policy, self::NOW, $hold);
    }

    private function xrpQuote(float $requested, ?int $expiry = self::NOW + 900): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xrp-payment',
            chain: 'XRPL',
            network: 'testnet',
            baseAsset: 'XRP',
            quoteCurrency: 'EUR',
            pairing: 'XRP/EUR',
            exchangeRate: 1.25,
            amountRequested: $requested,
            destinationAccount: 'rMerchant',
            destinationTag: 1,
            expiry: $expiry,
        );
    }

    private function usdcQuote(string $requested, ?int $expiry = self::NOW + 900): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'usdc-payment',
            chain: 'XRPL',
            network: 'testnet',
            baseAsset: 'USDC',
            quoteCurrency: 'USD',
            pairing: 'USDC/USD',
            exchangeRate: 1.0,
            amountRequested: self::USDC + ['value' => $requested],
            destinationAccount: 'rMerchant',
            destinationTag: 1,
            expiry: $expiry,
        );
    }
}
