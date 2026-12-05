<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Tests\Payment;

use Brick\Math\BigDecimal;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Core\Tests\IniPrecision;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SettlementPolicyTest extends TestCase
{
    use IniPrecision;

    private const USDC = [
        'currency' => '5553444300000000000000000000000000000000',
        'issuer' => 'rHuGNhqTG32mfmAvWA8hUyWRLV3tCSwKQt',
    ];

    public function testNothingPaidIsNeverSettled(): void
    {
        $policy = new SettlementPolicy();

        self::assertFalse($policy->isSettled($this->xrpQuote(100.0)));
        self::assertSame('100', $policy->shortfall($this->xrpQuote(100.0)));
    }

    public function testNativeAssetSettlesWithinTheDefaultTolerance(): void
    {
        $policy = new SettlementPolicy();

        foreach ([100.0, 100.5, 99.85] as $paid) {
            self::assertTrue($policy->isSettled($this->xrpQuote(100.0)->withFulfillment('H', $paid)), "paid {$paid}");
            self::assertNull($policy->shortfall($this->xrpQuote(100.0)->withFulfillment('H', $paid)));
        }

        foreach ([99.8499, 50.0, 0.0] as $paid) {
            self::assertFalse($policy->isSettled($this->xrpQuote(100.0)->withFulfillment('H', $paid)), "paid {$paid}");
        }
    }

    public function testNativeAssetShortfallIsTheFullDifferenceNotTheToleratedOne(): void
    {
        $policy = new SettlementPolicy();

        self::assertSame('26.75411', $policy->shortfall($this->xrpQuote(26.75411)));
        self::assertSame('25.91411', $policy->shortfall($this->xrpQuote(26.75411)->withFulfillment('H', 0.84)));
    }

    public function testAPlatformMayConfigureTheNativeAssetTolerance(): void
    {
        $strict = new SettlementPolicy('0');
        $loose = new SettlementPolicy('0.01');

        self::assertFalse($strict->isSettled($this->xrpQuote(100.0)->withFulfillment('H', 99.999)));
        self::assertTrue($strict->isSettled($this->xrpQuote(100.0)->withFulfillment('H', 100.0)));
        self::assertTrue($loose->isSettled($this->xrpQuote(100.0)->withFulfillment('H', 99.0)));
        self::assertFalse($loose->isSettled($this->xrpQuote(100.0)->withFulfillment('H', 98.99)));
    }

    public function testToleranceMustBeAFractionBelowOne(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SettlementPolicy('1');
    }

    public function testToleranceMustNotBeNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SettlementPolicy('-0.1');
    }

    public function testIssuedCurrencyMustDeliverAtLeastTheQuotedValueExactly(): void
    {
        $policy = new SettlementPolicy();

        self::assertTrue($policy->isSettled($this->usdcQuote('39.00')->withFulfillment('H', self::USDC + ['value' => '39'])));
        self::assertTrue($policy->isSettled($this->usdcQuote('39.00')->withFulfillment('H', self::USDC + ['value' => '40.5'])));
        self::assertFalse($policy->isSettled($this->usdcQuote('39.00')->withFulfillment('H', self::USDC + ['value' => '38.999'])));
        self::assertSame('0.001', $policy->shortfall($this->usdcQuote('39.00')->withFulfillment('H', self::USDC + ['value' => '38.999'])));
    }

    /**
     * A token with the right name from another issuer, or another token from the right issuer,
     * is not what was asked for: it neither settles nor reduces what is still due.
     */
    public function testIssuedCurrencyFromAnotherIssuerOrWithAnotherCodeDoesNotCount(): void
    {
        $policy = new SettlementPolicy();
        $otherIssuer = ['currency' => self::USDC['currency'], 'issuer' => 'rSomebodyElse', 'value' => '39.00'];
        $otherCurrency = ['currency' => '524C555344000000000000000000000000000000', 'issuer' => self::USDC['issuer'], 'value' => '39.00'];

        foreach ([$otherIssuer, $otherCurrency] as $paid) {
            $intent = $this->usdcQuote('39.00')->withFulfillment('H', $paid);

            self::assertFalse($policy->isSettled($intent));
            self::assertSame('39', $policy->shortfall($intent), 'the whole amount is still due, as a plain decimal');
        }
    }

    public function testValueHelpersFlattenBothAmountShapes(): void
    {
        $xrp = $this->xrpQuote(26.75411)->withFulfillment('H', 0.84);
        self::assertSame('26.75411', $xrp->amountRequestedValue());
        self::assertSame('0.84', $xrp->amountPaidValue());

        $usdc = $this->usdcQuote('39.00')->withFulfillment('H', self::USDC + ['value' => '1.16']);
        self::assertSame('39.00', $usdc->amountRequestedValue());
        self::assertSame('1.16', $usdc->amountPaidValue());

        self::assertNull($this->xrpQuote(1.0)->amountPaidValue());
        self::assertSame('100', $this->xrpQuote(100.0)->amountRequestedValue(), 'no trailing ".0"');
        self::assertSame('0.000001', $this->xrpQuote(0.000001)->amountRequestedValue(), 'no exponent notation');
    }

    /**
     * The case an adapter has to explain to a customer: they paid, their wallet says so, and the
     * order is no closer to being settled. Naming it here is what keeps four platforms from
     * inventing four wordings for the same situation.
     */
    public function testAWrongAssetIsNamedAsSuchAndCreditsNothing(): void
    {
        $policy = new SettlementPolicy();
        $otherIssuer = ['currency' => self::USDC['currency'], 'issuer' => 'rSomebodyElse', 'value' => '39.00'];
        $otherCurrency = ['currency' => '524C555344000000000000000000000000000000', 'issuer' => self::USDC['issuer'], 'value' => '39.00'];

        foreach ([$otherIssuer, $otherCurrency] as $paid) {
            $intent = $this->usdcQuote('39.00')->withFulfillment('H', $paid);

            self::assertTrue($policy->isWrongAsset($intent));
            self::assertSame('0', $policy->creditedValue($intent), 'a wrong token is not progress');
            self::assertSame('39', $policy->shortfall($intent));
        }
    }

    public function testTheQuotedTokenCountsTowardsTheOrder(): void
    {
        $policy = new SettlementPolicy();

        $partial = $this->usdcQuote('39.00')->withFulfillment('H', self::USDC + ['value' => '30']);
        self::assertFalse($policy->isWrongAsset($partial));
        self::assertSame('30', $policy->creditedValue($partial));
        self::assertSame('9', $policy->shortfall($partial));

        // Overpayment settles; what counts is what arrived, surplus included.
        $over = $this->usdcQuote('39.00')->withFulfillment('H', self::USDC + ['value' => '40.5']);
        self::assertSame('40.5', $policy->creditedValue($over));
        self::assertNull($policy->shortfall($over));
    }

    /**
     * The other asset class is the wrong asset too: a token on an XRP quote, XRP on a token
     * quote. Nothing is credited, the whole request is still due — the same verdict as for a
     * wrong issuer, so every page explains it the same way.
     */
    public function testAPaymentInTheOtherAssetClassIsTheWrongAsset(): void
    {
        $policy = new SettlementPolicy();

        $tokenForXrp = $this->xrpQuote(0.80674)->withFulfillment('H', self::USDC + ['value' => '0.80']);
        self::assertTrue($policy->isWrongAsset($tokenForXrp));
        self::assertFalse($policy->isSettled($tokenForXrp));
        self::assertSame('0', $policy->creditedValue($tokenForXrp));
        self::assertSame('0.80674', $policy->shortfall($tokenForXrp));

        $xrpForToken = $this->usdcQuote('39.00')->withFulfillment('H', 39.0);
        self::assertTrue($policy->isWrongAsset($xrpForToken));
        self::assertFalse($policy->isSettled($xrpForToken));
        self::assertSame('0', $policy->creditedValue($xrpForToken));
        self::assertSame('39', $policy->shortfall($xrpForToken));
    }

    /**
     * There is no issuer or currency code on a native amount, so there is nothing to mismatch —
     * an XRP payment on an XRP quote can be too small, but never the wrong asset.
     */
    public function testANativeAmountIsNeverTheWrongAsset(): void
    {
        $policy = new SettlementPolicy();
        $underpaid = $this->xrpQuote(26.75411)->withFulfillment('H', 0.84);

        self::assertFalse($policy->isWrongAsset($underpaid));
        self::assertSame('0.84', $policy->creditedValue($underpaid));
    }

    public function testNothingPaidCreditsZeroWithoutBlamingTheAsset(): void
    {
        $policy = new SettlementPolicy();

        self::assertFalse($policy->isWrongAsset($this->usdcQuote('39.00')));
        self::assertSame('0', $policy->creditedValue($this->usdcQuote('39.00')));
        self::assertSame('0', $policy->creditedValue($this->xrpQuote(1.0)));
    }

    /**
     * The two numbers a payment page prints side by side have to agree: until the order is
     * settled, whatever is credited plus whatever is outstanding is exactly what was asked for.
     * Nothing may fall between them.
     */
    public function testCreditedAndOutstandingAddUpToTheRequestUntilSettled(): void
    {
        $policy = new SettlementPolicy();
        $wrongIssuer = ['currency' => self::USDC['currency'], 'issuer' => 'rSomebodyElse', 'value' => '12'];

        $unsettled = [
            $this->usdcQuote('39.00')->withFulfillment('H', self::USDC + ['value' => '30']),
            $this->usdcQuote('39.00')->withFulfillment('H', $wrongIssuer),
            $this->usdcQuote('39.00'),
            $this->xrpQuote(26.75411)->withFulfillment('H', 0.84),
            $this->xrpQuote(26.75411),
        ];

        foreach ($unsettled as $intent) {
            self::assertFalse($policy->isSettled($intent));
            // Compared as decimals, not as strings: "39" and "39.00" are the same number,
            // and the scale a value happens to carry is not part of the promise.
            self::assertSame(
                PaymentIntent::plainDecimal(BigDecimal::of($intent->amountRequestedValue())),
                PaymentIntent::plainDecimal(
                    BigDecimal::of($policy->creditedValue($intent))
                        ->plus(BigDecimal::of((string) $policy->shortfall($intent)))
                ),
            );
        }
    }

    /**
     * Once settled there is no shortfall, and an overpayment is credited in full: the two numbers
     * add up to the request only until the order is settled.
     */
    public function testASettledOrderHasNoShortfallAndCreditsAnOverpaymentInFull(): void
    {
        $policy = new SettlementPolicy();
        $overpaid = $this->usdcQuote('1000')->withFulfillment('H', self::USDC + ['value' => '1100']);

        self::assertTrue($policy->isSettled($overpaid));
        self::assertNull($policy->shortfall($overpaid));
        self::assertSame('1100', $policy->creditedValue($overpaid));
    }

    /**
     * Settlement vector A-019: one drop short at tolerance 0. A cast at the default precision read
     * both amounts as 123456789.12346 and called the order settled.
     */
    #[DataProvider('precisions')]
    public function testOneDropShortOfALargeAmountIsNotSettledUnderAnyPrecision(string $precision): void
    {
        $intent = $this->xrpQuote(123456789.123456)->withFulfillment('H', 123456789.123455);
        $policy = new SettlementPolicy('0');

        self::assertFalse(self::atPrecision($precision, static fn (): bool => $policy->isSettled($intent)));
        self::assertSame('0.000001', self::atPrecision($precision, static fn (): ?string => $policy->shortfall($intent)));
    }

    /**
     * Settlement vector A-021: exactly on the tolerance threshold, 149.248 × (1 − 0.0015) =
     * 149.024128. A cast at precision 17 read the payment as 149.02412799999999 and refused it.
     */
    #[DataProvider('precisions')]
    public function testAPaymentExactlyOnTheThresholdSettlesUnderAnyPrecision(string $precision): void
    {
        $intent = $this->xrpQuote(149.248)->withFulfillment('H', 149.024128);

        self::assertTrue(self::atPrecision($precision, static fn (): bool => (new SettlementPolicy())->isSettled($intent)));
    }

    public function testSomethingHasArrivedOnlyAboveZero(): void
    {
        $policy = new SettlementPolicy();

        self::assertFalse($policy->hasArrived($this->xrpQuote(2.0)));
        self::assertTrue($policy->hasArrived($this->xrpQuote(2.0)->withFulfillment('H', 0.000001)));
        self::assertTrue($policy->hasArrived($this->usdcQuote('2')->withFulfillment('H', self::USDC + ['value' => '0.01'])));

        foreach ([0.0, -0.0] as $zero) {
            self::assertFalse($policy->hasArrived($this->xrpQuote(2.0)->withFulfillment('H', $zero)), var_export($zero, true));
        }

        foreach (['0', '0.00', '0e3'] as $zero) {
            self::assertFalse($policy->hasArrived($this->usdcQuote('2')->withFulfillment('H', self::USDC + ['value' => $zero])), $zero);
        }
    }

    /**
     * A stored token value that is no number is not known to be zero: it still counts as arrived,
     * as before the zero rule, so a wrong-asset record stays wrong_asset instead of failing.
     */
    public function testARecordedValueThatIsNoNumberStillCountsAsArrived(): void
    {
        $policy = new SettlementPolicy();
        $intent = $this->xrpQuote(2.0)->withFulfillment('H', self::USDC + ['value' => 'not-a-number']);

        self::assertTrue($policy->hasArrived($intent));
        self::assertTrue($policy->isWrongAsset($intent));
        self::assertSame('2', $policy->shortfall($intent));

        foreach ([INF, NAN] as $notAnAmount) {
            self::assertTrue($policy->hasArrived($this->xrpQuote(2.0)->withFulfillment('H', $notAnAmount)), var_export($notAnAmount, true));
        }
    }

    /**
     * Settlement vector A-020 and its cases: a recorded zero is no payment. It settles nothing,
     * credits nothing, and is not a payment in the wrong asset either, whatever asset it names.
     */
    public function testARecordedZeroIsNoPaymentInAnyAsset(): void
    {
        $policy = new SettlementPolicy();
        $wrongIssuer = ['currency' => self::USDC['currency'], 'issuer' => 'rSomebodyElse', 'value' => '0'];

        $zeros = [
            'native zero on a native quote' => $this->xrpQuote(2.0)->withFulfillment('H', 0.0),
            'quoted token zero' => $this->usdcQuote('2')->withFulfillment('H', self::USDC + ['value' => '0.00']),
            'token zero from another issuer' => $this->usdcQuote('2')->withFulfillment('H', $wrongIssuer),
            'native zero on a token quote' => $this->usdcQuote('2')->withFulfillment('H', 0.0),
            'token zero on a native quote' => $this->xrpQuote(2.0)->withFulfillment('H', self::USDC + ['value' => '0']),
        ];

        foreach ($zeros as $case => $intent) {
            self::assertFalse($policy->isSettled($intent), $case);
            self::assertFalse($policy->isWrongAsset($intent), $case);
            self::assertSame('0', $policy->creditedValue($intent), $case);
            self::assertSame('2', $policy->shortfall($intent), $case);
        }
    }

    private function xrpQuote(float $requested): PaymentIntent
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
        );
    }

    private function usdcQuote(string $requested): PaymentIntent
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
        );
    }
}
