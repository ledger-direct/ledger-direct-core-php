<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Tests\Xrpl;

use Closure;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryRefundRepository;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryXrplTransactionRepository;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Core\Xrpl\PaymentsAfterRefund;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use PHPUnit\Framework\TestCase;

/**
 * A payment on an order after a refund of its money was created is a finding on that refund.
 * The cases of INVARIANTS.md, "Refund": which payments, which refund carries them, how long.
 */
final class PaymentsAfterRefundTest extends TestCase
{
    private const MERCHANT = 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL';
    private const CUSTOMER = 'rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk';
    private const RLUSD = '524C555344000000000000000000000000000000';
    private const ISSUER = 'rQhWct2fv4Vc4KRjRgMrxa8xPN9Zx9iLKV';
    private const TAG = 31337;
    private const REFERENCE = 'order-transaction-1';
    private const NOW = 1_800_100_000;
    private const CLOSED_SINCE = self::NOW - 604800;

    private InMemoryXrplTransactionRepository $transactions;
    private InMemoryRefundRepository $refunds;
    private RecordingLogger $logger;
    private int $refundNumber = 0;

    protected function setUp(): void
    {
        $this->transactions = new InMemoryXrplTransactionRepository();
        $this->refunds = new InMemoryRefundRepository();
        $this->logger = new RecordingLogger();
    }

    public function testAPaymentAfterTheRefundWasCreatedIsAFindingOnIt(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $refund = $this->refund(createdLedger: 250);
        $this->received('AGAIN', '24000000', ledgerIndex: 300);

        $changes = $this->look();

        self::assertCount(1, $changes);
        $finding = $changes[0]->finding;
        self::assertNotNull($finding);
        self::assertSame(RefundFinding::PAYMENT_AFTER_REFUND, $finding->code);
        self::assertSame(self::hash('AGAIN'), $finding->hash);
        self::assertSame(300, $finding->ledgerIndex);
        self::assertSame(self::CUSTOMER, $finding->account, 'the customer sent it');
        self::assertSame(self::MERCHANT, $finding->destination, 'to the receiving account');
        self::assertSame(self::TAG, $finding->destinationTag);
        self::assertEquals(LedgerAmount::native('24'), $finding->delivered);
        self::assertSame('tesSUCCESS', $finding->result);
        self::assertSame('Payment', $finding->transactionType);
        self::assertSame(self::NOW, $finding->recordedAt);
        self::assertSame($refund->id, $changes[0]->after->id);
        self::assertSame([self::hash('AGAIN')], array_column($this->stored($refund)->findings, 'hash'), 'stored on the refund');
        self::assertSame(['LedgerDirect: refund finding'], array_column($this->logger->records(), 'message'));
    }

    public function testAPaymentFromBeforeTheRefundOrFromTheLedgerItWasCreatedInIsNone(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $this->received('SAME_LEDGER', '1000000', ledgerIndex: 250);
        $refund = $this->refund(createdLedger: 250);

        self::assertSame([], $this->look());
        self::assertSame([], $this->stored($refund)->findings);
    }

    public function testAPaymentInAnotherAssetIsOneToo(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $refund = $this->refund(createdLedger: 250);
        $this->received('TOKEN', ['currency' => self::RLUSD, 'issuer' => self::ISSUER, 'value' => '5'], ledgerIndex: 300);

        $changes = $this->look();

        self::assertCount(1, $changes);
        self::assertEquals(LedgerAmount::issued(self::RLUSD, self::ISSUER, '5'), $changes[0]->finding?->delivered);
        self::assertSame($refund->id, $changes[0]->after->id);
    }

    public function testAPaymentOnAnotherNetworkIsNone(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $this->refund(createdLedger: 250);
        $this->received('MAINNET', '24000000', ledgerIndex: 300, network: 'mainnet');

        self::assertSame([], $this->look());
    }

    public function testARefundOnAnotherNetworkOrUnderAnotherReferenceCarriesNothing(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $this->refund(createdLedger: 250, network: 'mainnet');
        $this->refund(createdLedger: 250, platformReference: 'another-order-transaction');
        $this->received('AGAIN', '24000000', ledgerIndex: 300);

        self::assertSame([], $this->look());
    }

    public function testAFailedTransactionIsNone(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $this->refund(createdLedger: 250);
        $this->store('FAILED', ['TransactionResult' => 'tecPATH_DRY'], ledgerIndex: 300);

        self::assertSame([], $this->look());
    }

    public function testADeliveredZeroIsNoPayment(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $refund = $this->refund(createdLedger: 250);
        $this->received('NATIVE_ZERO', '0', ledgerIndex: 300);
        $this->received('TOKEN_ZERO', ['currency' => self::RLUSD, 'issuer' => self::ISSUER, 'value' => '0.00'], ledgerIndex: 310);

        self::assertSame([], $this->look());
        self::assertSame([], $this->stored($refund)->findings);
    }

    /*
     * Which transactions count. A readable amount above zero counts whatever the type, as the
     * payment sync counts it. Without a readable amount, only a type that delivers to its
     * Destination counts: Payment, Remit, and a row without a type, read as a Payment. Anything
     * else that names the account as its Destination delivered nothing.
     */

    public function testADeliveredAmountIsAFindingWhateverTheTransactionType(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $this->refund(createdLedger: 250);
        $this->store('DELETED', ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => '5000000'], ledgerIndex: 300, tx: ['TransactionType' => 'AccountDelete']);

        $changes = $this->look();

        self::assertCount(1, $changes);
        self::assertEquals(LedgerAmount::native('5'), $changes[0]->finding?->delivered);
        self::assertSame('AccountDelete', $changes[0]->finding?->transactionType);
    }

    public function testAPaymentWhoseAmountCannotBeReadIsStillReported(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $this->refund(createdLedger: 250);
        $this->store('UNAVAILABLE', ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => 'unavailable'], ledgerIndex: 300, tx: ['TransactionType' => 'Payment']);

        $changes = $this->look();

        self::assertCount(1, $changes);
        self::assertNull($changes[0]->finding?->delivered);
        self::assertSame('Payment', $changes[0]->finding?->transactionType);
    }

    public function testARemitWithoutADeliveredAmountIsStillReported(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $this->refund(createdLedger: 250);
        $this->store('REMIT', ['TransactionResult' => 'tesSUCCESS'], ledgerIndex: 300, tx: ['TransactionType' => 'Remit']);

        $changes = $this->look();

        self::assertCount(1, $changes);
        self::assertNull($changes[0]->finding?->delivered);
        self::assertSame('Remit', $changes[0]->finding?->transactionType);
    }

    public function testARowWithoutATypeOrAmountIsReadAsAPayment(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $this->refund(createdLedger: 250);
        $this->store('UNTYPED', ['TransactionResult' => 'tesSUCCESS'], ledgerIndex: 300);

        $changes = $this->look();

        self::assertCount(1, $changes);
        self::assertNull($changes[0]->finding?->delivered);
        self::assertSame('Payment', $changes[0]->finding?->transactionType);
    }

    public function testATransactionThatDeliveredNothingIsNone(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $refund = $this->refund(createdLedger: 250);
        $this->store('ESCROW', ['TransactionResult' => 'tesSUCCESS'], ledgerIndex: 300, tx: ['TransactionType' => 'EscrowCreate']);
        $this->store('CHECK', ['TransactionResult' => 'tesSUCCESS'], ledgerIndex: 301, tx: ['TransactionType' => 'CheckCreate']);
        $this->store('CHANNEL', ['TransactionResult' => 'tesSUCCESS'], ledgerIndex: 302, tx: ['TransactionType' => 'PaymentChannelCreate']);
        $this->store('OFFER', ['TransactionResult' => 'tesSUCCESS'], ledgerIndex: 303, tx: ['TransactionType' => 'NFTokenCreateOffer']);
        $this->store('ESCROW_UNREADABLE', ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => 'unavailable'], ledgerIndex: 304, tx: ['TransactionType' => 'EscrowCreate']);

        self::assertSame([], $this->look());
        self::assertSame([], $this->stored($refund)->findings);
    }

    public function testTheNewestRefundCreatedBeforeThePaymentCarriesIt(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $older = $this->refund(createdLedger: 250);
        $this->executeRefund($older, closedAt: self::NOW - 60);
        $newer = $this->refund(createdLedger: 400);
        $this->received('BETWEEN', '1000000', ledgerIndex: 300);
        $this->received('LATER', '2000000', ledgerIndex: 500);

        $this->look();

        self::assertSame([self::hash('BETWEEN')], array_column($this->stored($older)->findings, 'hash'));
        self::assertSame([self::hash('LATER')], array_column($this->stored($newer)->findings, 'hash'));
    }

    public function testOfTwoRefundsCreatedInTheSameLedgerTheLaterOneCarriesIt(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $first = $this->refund(createdLedger: 250);
        $second = $this->refund(createdLedger: 250);
        $this->received('LATER', '2000000', ledgerIndex: 500);

        $this->look();

        self::assertSame([], $this->stored($first)->findings);
        self::assertSame([self::hash('LATER')], array_column($this->stored($second)->findings, 'hash'));
    }

    public function testACancelledRefundCarriesNothingAndTheOlderOneThatIsNotCarriesIt(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $older = $this->refund(createdLedger: 250);
        $cancelled = $this->refund(createdLedger: 400);
        self::assertTrue($this->refunds->update($cancelled->cancelled(self::NOW - 60), $cancelled->version));
        $this->received('LATER', '2000000', ledgerIndex: 500);

        $this->look();

        self::assertSame([], $this->stored($cancelled)->findings);
        self::assertSame([self::hash('LATER')], array_column($this->stored($older)->findings, 'hash'));
    }

    public function testOnlyACancelledRefundIsNoHoldAtAll(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $cancelled = $this->refund(createdLedger: 250);
        self::assertTrue($this->refunds->update($cancelled->cancelled(self::NOW - 60), $cancelled->version));
        $this->received('LATER', '2000000', ledgerIndex: 500);

        self::assertSame([], $this->look());
    }

    public function testReturnsCarryNothing(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $this->refund(createdLedger: 250, purpose: Refund::PURPOSE_SURPLUS_RETURN);
        $this->refund(createdLedger: 260, purpose: Refund::PURPOSE_WRONG_ASSET_RETURN);
        $this->received('LATER', '2000000', ledgerIndex: 500);

        self::assertSame([], $this->look());
    }

    public function testAnExecutedRefundCarriesFindingsForSevenDaysAndNotLonger(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $refund = $this->refund(createdLedger: 250);
        $this->executeRefund($refund, closedAt: self::CLOSED_SINCE);
        $this->received('LATER', '2000000', ledgerIndex: 500);

        self::assertCount(1, $this->look(), 'closed exactly at the start of the follow-up: still followed up');

        $old = $this->refund(createdLedger: 250, platformReference: 'old-order-transaction');
        $this->executeRefund($old, closedAt: self::CLOSED_SINCE - 1);

        self::assertSame([], $this->look('old-order-transaction'), 'closed a second before: no longer');
        self::assertSame([], $this->stored($old)->findings);
    }

    public function testTheNewestCarrierOutsideItsFollowUpDoesNotHandThePaymentToAnOlderOne(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $older = $this->refund(createdLedger: 250);
        $this->executeRefund($older, closedAt: self::NOW - 60);
        $newer = $this->refund(createdLedger: 400);
        $this->executeRefund($newer, closedAt: self::CLOSED_SINCE - 1);
        $this->received('LATER', '2000000', ledgerIndex: 500);

        self::assertSame([], $this->look());
        self::assertSame([], $this->stored($older)->findings);
    }

    public function testASecondLookAddsNothing(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $refund = $this->refund(createdLedger: 250);
        $this->received('AGAIN', '24000000', ledgerIndex: 300);

        self::assertCount(1, $this->look());
        $version = $this->stored($refund)->version;

        self::assertSame([], $this->look());
        self::assertSame($version, $this->stored($refund)->version, 'nothing written');
    }

    public function testSeveralPaymentsOnOneRefundAreEachAFinding(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $refund = $this->refund(createdLedger: 250);
        $this->received('ONE', '1000000', ledgerIndex: 300);
        $this->received('TWO', '2000000', ledgerIndex: 310);

        $updates = 0;
        $counting = $this->racing(function () use (&$updates): void {
            $updates++;
        }, times: PHP_INT_MAX);

        $changes = $this->look(repository: $counting);

        self::assertCount(2, $changes);
        self::assertEqualsCanonicalizing([self::hash('ONE'), self::hash('TWO')], array_column($this->stored($refund)->findings, 'hash'));
        self::assertSame(3, $updates, 'one write each, the second starting from the refund the first stored, and one that hands both over');
    }

    public function testARefundChangedInBetweenIsReadAgainAndGetsItsFinding(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $refund = $this->refund(createdLedger: 250);
        $this->received('AGAIN', '24000000', ledgerIndex: 300);
        $inner = $this->refunds;
        $repository = $this->racing(function () use ($inner, $refund): void {
            $current = $inner->find($refund->id);
            self::assertNotNull($current);
            self::assertTrue($inner->update($current->withFinding(self::otherFinding()), $current->version));
        }, times: 1);

        $changes = $this->look(repository: $repository);

        self::assertCount(1, $changes);
        self::assertSame([self::hash('OTHER'), self::hash('AGAIN')], array_column($this->stored($refund)->findings, 'hash'), 'the rival change is kept');
    }

    public function testARefundThatKeepsChangingGetsNothingNowAndTheFindingNextTime(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $refund = $this->refund(createdLedger: 250);
        $this->received('AGAIN', '24000000', ledgerIndex: 300);
        $inner = $this->refunds;
        $round = 0;
        $repository = $this->racing(function () use ($inner, $refund, &$round): void {
            $current = $inner->find($refund->id);
            self::assertNotNull($current);
            self::assertTrue($inner->update($current->withFinding(self::otherFinding('OTHER-' . ++$round)), $current->version));
        }, times: 3);

        self::assertSame([], $this->look(repository: $repository));
        self::assertSame([self::hash('OTHER-1'), self::hash('OTHER-2'), self::hash('OTHER-3')], array_column($this->stored($refund)->findings, 'hash'), 'only the rival changes');
        self::assertContains('LedgerDirect: a payment after a refund could not be recorded, the refund kept changing', array_column($this->logger->records(), 'message'));

        self::assertCount(1, $this->look(), 'the next look writes it');
    }

    public function testARefundCancelledInBetweenGetsNoFinding(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $refund = $this->refund(createdLedger: 250);
        $this->received('AGAIN', '24000000', ledgerIndex: 300);
        $inner = $this->refunds;
        $repository = $this->racing(function () use ($inner, $refund): void {
            $current = $inner->find($refund->id);
            self::assertNotNull($current);
            self::assertTrue($inner->update($current->cancelled(self::NOW), $current->version));
        }, times: 1);

        self::assertSame([], $this->look(repository: $repository));
        self::assertSame([], $this->stored($refund)->findings);
    }

    public function testAStoredHashInLowerCaseIsRecordedInUpperCaseOnce(): void
    {
        $this->received('SOURCE', '40000000', ledgerIndex: 100);
        $refund = $this->refund(createdLedger: 250);
        $this->store('AGAIN', ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => '1000000'], ledgerIndex: 300, lowerCase: true);

        self::assertCount(1, $this->look());
        self::assertSame([self::hash('AGAIN')], array_column($this->stored($refund)->findings, 'hash'));
        self::assertSame([], $this->look());
    }

    /**
     * @return list<\Hardcastle\LedgerDirect\Core\Refund\RefundChange>
     */
    private function look(string $platformReference = self::REFERENCE, ?RefundRepositoryInterface $repository = null): array
    {
        return (new PaymentsAfterRefund($this->transactions, $repository ?? $this->refunds, $this->logger))
            ->lookFor(self::intent(), $platformReference, self::NOW, self::CLOSED_SINCE);
    }

    /**
     * A repository whose first $times updates find the refund changed by somebody else just before.
     */
    private function racing(Closure $rival, int $times): RefundRepositoryInterface
    {
        return new class ($this->refunds, $rival, $times) implements RefundRepositoryInterface {
            public function __construct(
                private readonly RefundRepositoryInterface $inner,
                private readonly Closure $rival,
                private int $times,
            ) {
            }

            public function insert(Refund $refund): bool
            {
                return $this->inner->insert($refund);
            }

            public function update(Refund $refund, int $expectedVersion): bool
            {
                if ($this->times > 0) {
                    $this->times--;
                    ($this->rival)();
                }

                return $this->inner->update($refund, $expectedVersion);
            }

            public function find(string $id): ?Refund
            {
                return $this->inner->find($id);
            }

            public function findByReference(string $network, string $reference): ?Refund
            {
                return $this->inner->findByReference($network, $reference);
            }

            public function findBySource(string $network, string $sourceHash): array
            {
                return $this->inner->findBySource($network, $sourceHash);
            }

            public function findByPlatformReference(string $platformReference): array
            {
                return $this->inner->findByPlatformReference($platformReference);
            }

            public function findByDestination(string $network, string $payingAccount, string $destination): array
            {
                return $this->inner->findByDestination($network, $payingAccount, $destination);
            }

            public function findWatched(string $network, string $payingAccount, int $closedSince): array
            {
                return $this->inner->findWatched($network, $payingAccount, $closedSince);
            }

            public function watchedAccounts(string $network, int $closedSince): array
            {
                return $this->inner->watchedAccounts($network, $closedSince);
            }
        };
    }

    /**
     * @param string|array{currency: string, issuer: string, value: string} $delivered
     */
    private function received(string $name, string|array $delivered, int $ledgerIndex, string $network = 'testnet'): void
    {
        $this->store($name, ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => $delivered], $ledgerIndex, $network);
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $tx
     */
    private function store(string $name, array $meta, int $ledgerIndex, string $network = 'testnet', array $tx = [], bool $lowerCase = false): void
    {
        $hash = self::hash($name);
        $this->transactions->saveTransactions([new XrplTransaction(
            network: $network,
            ledgerIndex: (string) $ledgerIndex,
            hash: $lowerCase ? strtolower($hash) : $hash,
            ctid: 'C000006400000001',
            account: self::CUSTOMER,
            destination: self::MERCHANT,
            destinationTag: self::TAG,
            date: 848500490,
            meta: $meta,
            tx: $tx,
        )]);
    }

    private function refund(
        int $createdLedger,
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
            // Open refunds with the same key cannot exist side by side.
            amount: LedgerAmount::native((string) (10 + $number)),
            reference: self::hash('reference-' . $number),
            createdAt: 1_800_000_000 + $number,
            createdLedger: $createdLedger,
            createdBy: 'admin',
        );
        self::assertTrue($this->refunds->insert($refund));

        return $refund;
    }

    private function executeRefund(Refund $refund, int $closedAt): void
    {
        $current = $this->stored($refund);
        self::assertTrue($this->refunds->update(
            $current->executed(self::hash('execution-' . $refund->id), $current->createdLedger + 10, $closedAt, self::MERCHANT, $current->amount, Refund::MATCHED_BY_KEY, $closedAt),
            $current->version,
        ));
    }

    private function stored(Refund $refund): Refund
    {
        $stored = $this->refunds->find($refund->id);
        self::assertNotNull($stored);

        return $stored;
    }

    /** What another process adds to the refund in between: a finding of the reconciler. */
    private static function otherFinding(string $name = 'OTHER'): RefundFinding
    {
        return new RefundFinding(
            code: RefundFinding::FAILED_ATTEMPT,
            hash: self::hash($name),
            ledgerIndex: 260,
            account: self::MERCHANT,
            destination: self::CUSTOMER,
            destinationTag: 4711,
            delivered: null,
            result: 'tecDST_TAG_NEEDED',
            transactionType: 'Payment',
            recordedAt: self::NOW,
        );
    }

    private static function intent(): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xrp-payment',
            chain: 'XRPL',
            network: 'testnet',
            baseAsset: 'XRP',
            quoteCurrency: 'EUR',
            pairing: 'XRP/EUR',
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
