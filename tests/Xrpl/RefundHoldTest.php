<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Tests\Xrpl;

use GuzzleHttp\Psr7\HttpFactory;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Core\Testing\FrozenClock;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryRefundRepository;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryXrplTransactionRepository;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundReconciler;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundService;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplClient;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Which refund holds an order (RefundService::holding(), holdOn()), and the look for payments
 * after a refund as the service runs it (lookForPaymentsAfter()). INVARIANTS.md, "Refund".
 */
final class RefundHoldTest extends TestCase
{
    private const MERCHANT = 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL';
    private const CUSTOMER = 'rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk';
    private const TAG = 31337;
    private const REFERENCE = 'order-transaction-1';
    private const NOW = 1_800_100_000;

    private InMemoryXrplTransactionRepository $transactions;
    private InMemoryRefundRepository $refunds;
    private int $refundNumber = 0;

    protected function setUp(): void
    {
        $this->transactions = new InMemoryXrplTransactionRepository();
        $this->refunds = new InMemoryRefundRepository();
    }

    public function testNoRefundHoldsNothing(): void
    {
        self::assertNull($this->service()->holding(self::intent(), self::REFERENCE));
        self::assertNull($this->service()->holdOn(self::intent(), self::REFERENCE));
    }

    public function testAnOpenRefundOfTheOrdersMoneyHoldsItOpen(): void
    {
        $refund = $this->refund();

        self::assertSame($refund->id, $this->service()->holding(self::intent(), self::REFERENCE)?->id);
        self::assertSame(PaymentStatus::HOLD_OPEN, $this->service()->holdOn(self::intent(), self::REFERENCE));
    }

    public function testAnExecutedOneHoldsItExecuted(): void
    {
        $this->execute($this->refund());

        self::assertSame(PaymentStatus::HOLD_EXECUTED, $this->service()->holdOn(self::intent(), self::REFERENCE));
    }

    public function testAnOpenOneComesBeforeAnExecutedOneWhateverTheirAge(): void
    {
        $open = $this->refund();
        $this->execute($this->refund());

        self::assertSame($open->id, $this->service()->holding(self::intent(), self::REFERENCE)?->id);
        self::assertSame(PaymentStatus::HOLD_OPEN, $this->service()->holdOn(self::intent(), self::REFERENCE));
    }

    public function testOfSeveralExecutedOnesTheNewestHolds(): void
    {
        $this->execute($this->refund());
        $newest = $this->refund();
        $this->execute($newest);

        self::assertSame($newest->id, $this->service()->holding(self::intent(), self::REFERENCE)?->id);
    }

    public function testCancelledRefundsAndReturnsHoldNothing(): void
    {
        $cancelled = $this->refund();
        self::assertTrue($this->refunds->update($cancelled->cancelled(self::NOW), $cancelled->version));
        $this->refund(purpose: Refund::PURPOSE_SURPLUS_RETURN);
        $this->execute($this->refund(purpose: Refund::PURPOSE_WRONG_ASSET_RETURN));

        self::assertNull($this->service()->holding(self::intent(), self::REFERENCE));
        self::assertNull($this->service()->holdOn(self::intent(), self::REFERENCE));
    }

    public function testARefundOnAnotherNetworkOrUnderAnotherReferenceHoldsNothing(): void
    {
        $this->refund(network: 'mainnet');
        $this->refund(platformReference: 'another-order-transaction');

        self::assertNull($this->service()->holdOn(self::intent(), self::REFERENCE));
        self::assertSame(PaymentStatus::HOLD_OPEN, $this->service()->holdOn(self::intent('mainnet'), self::REFERENCE));
    }

    public function testAnIntentOnAnotherChainIsRefused(): void
    {
        $service = $this->service();

        foreach (['holding', 'holdOn', 'lookForPaymentsAfter'] as $method) {
            try {
                $service->{$method}(self::intent(chain: 'XAHAU'), self::REFERENCE);
                self::fail("{$method}() took an intent on another chain");
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('XAHAU', $exception->getMessage(), $method);
            }
        }
    }

    public function testTheLookForPaymentsAfterARefundFollowsItUpForSevenDaysOnTheServicesClock(): void
    {
        $this->received('AGAIN', 300);
        $this->execute($this->refund(), closedAt: self::NOW - RefundReconciler::GRACE_SECONDS);
        $this->execute($this->refund(platformReference: 'old-order-transaction'), closedAt: self::NOW - RefundReconciler::GRACE_SECONDS - 1);

        $changes = $this->service()->lookForPaymentsAfter(self::intent(), self::REFERENCE);

        self::assertCount(1, $changes);
        self::assertSame(RefundFinding::PAYMENT_AFTER_REFUND, $changes[0]->finding?->code);
        self::assertSame(self::NOW, $changes[0]->finding?->recordedAt);
        self::assertSame([], $this->service()->lookForPaymentsAfter(self::intent(), 'old-order-transaction'));
    }

    private function service(): RefundService
    {
        return new RefundService(
            new XrplClient(new FakeNode(), new HttpFactory(), new HttpFactory()),
            $this->transactions,
            $this->refunds,
            new RecordingLogger(),
            new FrozenClock(self::NOW),
        );
    }

    private function refund(
        string $purpose = Refund::PURPOSE_ORDER_REFUND,
        string $network = 'testnet',
        string $platformReference = self::REFERENCE,
    ): Refund {
        $number = ++$this->refundNumber;

        $refund = Refund::request(
            id: str_pad(dechex($number), 32, '0', STR_PAD_LEFT),
            chain: 'XRPL',
            network: $network,
            purpose: $purpose,
            platformReference: $platformReference,
            sourceHash: self::hash('SOURCE'),
            serial: $number,
            payingAccount: self::MERCHANT,
            destination: new RefundDestination(self::CUSTOMER, 4711, RefundDestination::ORIGIN_STATED),
            amount: LedgerAmount::native((string) (10 + $number)),
            reference: self::hash('reference-' . $number),
            createdAt: 1_800_000_000 + $number,
            createdLedger: 250,
            createdBy: 'admin',
        );
        self::assertTrue($this->refunds->insert($refund));

        return $refund;
    }

    private function execute(Refund $refund, int $closedAt = self::NOW - 60): void
    {
        $current = $this->refunds->find($refund->id);
        self::assertNotNull($current);
        self::assertTrue($this->refunds->update(
            $current->executed(self::hash('execution-' . $refund->id), 260, $closedAt, self::MERCHANT, $current->amount, Refund::MATCHED_BY_KEY, $closedAt),
            $current->version,
        ));
    }

    private function received(string $name, int $ledgerIndex): void
    {
        $this->transactions->saveTransactions([new XrplTransaction(
            network: 'testnet',
            ledgerIndex: (string) $ledgerIndex,
            hash: self::hash($name),
            ctid: 'C000006400000001',
            account: self::CUSTOMER,
            destination: self::MERCHANT,
            destinationTag: self::TAG,
            date: 848500490,
            meta: ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => '1000000'],
            tx: [],
        )]);
    }

    private static function intent(string $network = 'testnet', string $chain = 'XRPL'): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xrp-payment',
            chain: $chain,
            network: $network,
            baseAsset: $chain === 'XAHAU' ? 'XAH' : 'XRP',
            quoteCurrency: 'EUR',
            pairing: ($chain === 'XAHAU' ? 'XAH' : 'XRP') . '/EUR',
            exchangeRate: 2.2,
            amountRequested: 40.0,
            destinationAccount: self::MERCHANT,
            destinationTag: self::TAG,
        );
    }

    private static function hash(string $name): string
    {
        return strtoupper(hash('sha256', $name));
    }
}
