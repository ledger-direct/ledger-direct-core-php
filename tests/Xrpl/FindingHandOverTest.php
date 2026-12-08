<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Tests\Xrpl;

use Closure;
use GuzzleHttp\Psr7\HttpFactory;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Refund\ReconcileResult;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundChange;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Core\Testing\FrozenClock;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryRefundRepository;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryXrplTransactionRepository;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Core\Xrpl\PaymentsAfterRefund;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundReconciler;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplClient;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;

/**
 * Every finding a look stores reaches the platform once: by that look, or, when it failed on the
 * way, by a later look on the same refund while the refund is followed up. Both looks: the
 * reconciler's pass over a paying account, and the look for payments after a refund.
 * INVARIANTS.md, "Refund", "Handing findings over".
 */
final class FindingHandOverTest extends TestCase
{
    private const MERCHANT = 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL';
    private const CUSTOMER = 'rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk';
    private const ELSEWHERE = 'rB2CxqjRjUkbebPZ6MgnXEaoSUFrmfsC9';
    /** The intent's tag: what the customer pays the order with. */
    private const TAG = 31337;
    private const REFERENCE = 'order-transaction-1';
    private const NOW = 1_800_000_000;
    private const CREATED = 1000;
    private const VALIDATED = 1100;

    private InMemoryRefundRepository $refunds;
    private InMemoryXrplTransactionRepository $transactions;
    private FakeNode $node;
    private RecordingLogger $logger;
    private int $refundNumber = 0;

    protected function setUp(): void
    {
        $this->refunds = new InMemoryRefundRepository();
        $this->transactions = new InMemoryXrplTransactionRepository();
        $this->node = new FakeNode();
        $this->logger = new RecordingLogger();
    }

    /* ---------- a failure while a look stores ---------- */

    public function testFindingsOfAPaymentsLookThatFailedComeWithTheNextLook(): void
    {
        $refund = $this->refund();
        $this->received('ONE', 1010);
        $this->received('TWO', 1020);
        $failing = $this->failing(static fn (Refund $refund, int $update): bool => $update === 2);

        $this->assertThrows(fn () => $this->payments($failing));

        $waiting = $this->stored($refund)->pendingFindings();
        self::assertCount(1, $waiting, 'the first finding is stored, not handed over');

        $changes = $this->payments();

        self::assertEqualsCanonicalizing([self::hash('ONE'), self::hash('TWO')], self::hashes($changes));
        self::assertSame([], $this->stored($refund)->pendingFindings());
        self::assertSame([], $this->payments(), 'and handed over once');
    }

    public function testFindingsOfAPassThatFailedComeWithTheNextPass(): void
    {
        $refund = $this->refund(tag: 4711);
        $this->history(self::MERCHANT, [
            self::payment('no tag', 1010),
            self::payment('other tag', 1020, tag: 4712),
        ]);
        $failing = $this->failing(static fn (Refund $refund, int $update): bool => $update === 2);

        $this->assertThrows(fn () => $this->reconciler($failing)->reconcile(self::MERCHANT, 'testnet'));

        self::assertCount(1, $this->stored($refund)->pendingFindings(), 'the first finding is stored, not handed over');

        $result = $this->reconciler()->reconcile(self::MERCHANT, 'testnet');

        self::assertEqualsCanonicalizing([self::hash('no tag'), self::hash('other tag')], self::hashes($result->findings));
        self::assertSame([], $this->stored($refund)->pendingFindings());
        self::assertSame([], $this->reconciler()->reconcile(self::MERCHANT, 'testnet')->findings, 'and handed over once');
    }

    /**
     * The scheduled pass reads every account before it hands anything over: a later account
     * that fails does not take the findings of an earlier one with it.
     */
    public function testAScheduledPassThatFailsOnALaterAccountKeepsTheEarlierOnesWaiting(): void
    {
        $first = $this->refund(tag: 4711);
        $second = $this->refund(tag: 4711, payingAccount: self::ELSEWHERE);
        $this->history(self::MERCHANT, [self::payment('no tag', 1010)]);
        $this->history(self::ELSEWHERE, [self::payment('no tag either', 1010, from: self::ELSEWHERE)]);
        $failing = $this->failing(static fn (Refund $refund): bool => $refund->payingAccount === self::ELSEWHERE);

        $this->assertThrows(fn () => $this->reconciler($failing)->reconcileWatched('testnet'));

        self::assertCount(1, $this->stored($first)->pendingFindings(), 'the first account was read, nothing handed over');

        $results = $this->reconciler()->reconcileWatched('testnet');

        self::assertEqualsCanonicalizing(
            [self::hash('no tag'), self::hash('no tag either')],
            self::hashes(array_merge(...array_map(static fn (ReconcileResult $result): array => $result->findings, $results))),
        );
        self::assertSame([], $this->stored($first)->pendingFindings());
        self::assertSame([], $this->stored($second)->pendingFindings());
    }

    /**
     * sync() gives nothing back to anybody: what it stores waits for the next pass that does.
     */
    public function testSyncHandsNothingOverAndTheNextPassDoes(): void
    {
        $refund = $this->refund(tag: 4711);
        $this->history(self::MERCHANT, [self::payment('no tag', 1010)]);

        $this->reconciler()->sync(self::MERCHANT, 'testnet');

        self::assertCount(1, $this->stored($refund)->pendingFindings());
        self::assertSame([self::hash('no tag')], self::hashes($this->reconciler()->reconcile(self::MERCHANT, 'testnet')->findings));
    }

    /* ---------- handing over ---------- */

    public function testAFailureWhileHandingOverIsLoggedAndTheOtherRefundsAreHandedOver(): void
    {
        $older = $this->refund();
        $newer = $this->refund(createdLedger: 1015);
        $this->received('TO OLDER', 1010);
        $this->received('TO NEWER', 1020);
        $failing = $this->failing(static fn (Refund $refund, int $update, bool $handOver): bool => $handOver && $refund->id === $older->id);

        $changes = $this->payments($failing);

        self::assertSame([self::hash('TO NEWER')], self::hashes($changes));
        self::assertCount(1, $this->stored($older)->pendingFindings(), 'stays waiting');
        self::assertContains('LedgerDirect: refund findings could not be handed over, the next look hands them over', array_column($this->logger->records(), 'message'));

        self::assertSame([self::hash('TO OLDER')], self::hashes($this->payments()));
    }

    public function testAFailureWhileAPassHandsOverIsLoggedAndTheOtherRefundsAreHandedOver(): void
    {
        $first = $this->refund(tag: 4711);
        $second = $this->refund(tag: 4712);
        // No refund has tag 9999: a finding on both open refunds to the destination.
        $this->history(self::MERCHANT, [self::payment('wrong tag', 1010, tag: 9999)]);
        $failing = $this->failing(static fn (Refund $refund, int $update, bool $handOver): bool => $handOver && $refund->id === $first->id);

        $result = $this->reconciler($failing)->reconcile(self::MERCHANT, 'testnet');

        self::assertSame([$second->id], array_map(static fn (RefundChange $change): string => $change->after->id, $result->findings));
        self::assertTrue($result->complete, 'the pass itself read to the end');
        self::assertCount(1, $this->stored($first)->pendingFindings());

        $next = $this->reconciler()->reconcile(self::MERCHANT, 'testnet');
        self::assertSame([$first->id], array_map(static fn (RefundChange $change): string => $change->after->id, $next->findings));
    }

    /**
     * A pass can store a finding on a refund it no longer looks after: a payment that names an
     * old refund by its reference. The pass that stored the finding hands it over.
     */
    public function testAFindingOnARefundThePassNoLongerLooksAfterIsHandedOverByThePassThatStoredIt(): void
    {
        $old = $this->refund(tag: 4711);
        $current = $this->stored($old);
        $closedAt = self::NOW - RefundReconciler::GRACE_SECONDS - 60;
        self::assertTrue($this->refunds->update($current->executed(self::hash('execution'), 1005, $closedAt, self::MERCHANT, $current->amount, Refund::MATCHED_BY_KEY, $closedAt), $current->version));
        // An open refund of the same account: the account is read.
        $this->refund(tag: 4712);
        $this->history(self::MERCHANT, [self::payment('naming the old one', 1010, tag: 4711, invoiceId: $old->reference)]);

        $result = $this->reconciler()->reconcile(self::MERCHANT, 'testnet');

        self::assertSame([$old->id], array_map(static fn (RefundChange $change): string => $change->after->id, $result->findings));
        self::assertSame([], $this->stored($old)->pendingFindings());
    }

    /**
     * The executed refunds are read once more after the hand-over. When that read fails the
     * result still reaches the platform, with each refund as the pass last stored it.
     */
    public function testAnExecutedRefundThatCannotBeReadAgainComesAsThePassStoredIt(): void
    {
        $refund = $this->refund(tag: 4711);
        $this->history(self::MERCHANT, [
            self::payment('paid', 1010, tag: 4711, drops: '41000000'),
            self::payment('paid again', 1020, tag: 4711, drops: '41000000'),
        ]);
        $unreadable = new FailingRefundRepository($this->refunds, static fn (): bool => false, findFails: true);

        $result = $this->reconciler($unreadable)->reconcile(self::MERCHANT, 'testnet');

        self::assertEquals([$this->stored($refund)], $result->executed);
        self::assertSame([self::hash('paid again')], self::hashes($result->findings));
        self::assertContains('LedgerDirect: an executed refund could not be read again after the pass', array_column($this->logger->records(), 'message'));
    }

    /**
     * A logger that fails while the findings are handed over — a log file that cannot be opened —
     * takes none with it: the marks stored before are returned, the failed one stays waiting.
     */
    public function testALoggerThatFailsWhileALookHandsOverTakesNoFindingWithIt(): void
    {
        $older = $this->refund();
        $newer = $this->refund(createdLedger: 1015);
        $this->received('TO OLDER', 1010);
        $this->received('TO NEWER', 1020);
        self::assertSame([], $this->payments($this->failingHandOver()), 'stored, and left waiting');
        $failing = $this->failing(static fn (Refund $refund, int $update, bool $handOver): bool => $handOver && $refund->id === $older->id);
        $logger = self::loggerFailingOn(
            'LedgerDirect: a refund finding of an earlier look is handed over now',
            'LedgerDirect: refund findings could not be handed over, the next look hands them over',
        );

        self::assertSame([self::hash('TO NEWER')], self::hashes($this->payments($failing, $logger)));
        self::assertSame([], $this->stored($newer)->pendingFindings());
        self::assertCount(1, $this->stored($older)->pendingFindings());
    }

    public function testALoggerThatFailsAfterAPassHandedOverTakesNoResultWithIt(): void
    {
        $refund = $this->refund(tag: 4711);
        $this->history(self::MERCHANT, [
            self::payment('paid', 1010, tag: 4711, drops: '41000000'),
            self::payment('paid again', 1020, tag: 4711, drops: '41000000'),
        ]);
        $unreadable = new FailingRefundRepository($this->refunds, static fn (): bool => false, findFails: true);
        $logger = self::loggerFailingOn('LedgerDirect: an executed refund could not be read again after the pass');

        $result = $this->reconciler($unreadable, $logger)->reconcile(self::MERCHANT, 'testnet');

        self::assertEquals([$this->stored($refund)], $result->executed);
        self::assertSame([self::hash('paid again')], self::hashes($result->findings));
    }

    /**
     * Another look hands the finding over first: this look's mark is refused, it reads again,
     * finds nothing waiting, and returns nothing.
     */
    public function testAFindingAnotherLookHandedOverInBetweenIsNotHandedOverTwice(): void
    {
        $refund = $this->refund();
        $this->received('AGAIN', 1010);
        $inner = $this->refunds;
        $rival = $this->failing(static function (Refund $refund, int $update, bool $handOver) use ($inner): bool {
            if ($handOver) {
                $current = $inner->find($refund->id);
                self::assertNotNull($current);
                self::assertTrue($inner->update($current->withFindingsHandedOver(), $current->version));
            }

            return false;
        });

        self::assertSame([], $this->payments($rival));
        self::assertSame([], $this->stored($refund)->pendingFindings(), 'handed over by the other look');
    }

    /**
     * Another look hands this look's finding over and stores one of its own: this look returns
     * the other one, which it marked, and not its own, which it did not.
     */
    public function testALookReturnsOnlyWhatItsOwnMarkHandedOver(): void
    {
        $refund = $this->refund();
        $this->received('AGAIN', 1010);
        $inner = $this->refunds;
        $rival = $this->failing(static function (Refund $refund, int $update, bool $handOver) use ($inner): bool {
            if ($handOver && $update === 2) {
                $current = $inner->find($refund->id);
                self::assertNotNull($current);
                $handedOver = $current->withFindingsHandedOver();
                self::assertTrue($inner->update($handedOver, $current->version));
                self::assertTrue($inner->update($handedOver->withFinding(self::waiting('THEIRS')), $handedOver->version));
            }

            return false;
        });

        self::assertSame([self::hash('THEIRS')], self::hashes($this->payments($rival)));
        self::assertSame([], $this->stored($refund)->pendingFindings());
    }

    /**
     * A finding of an earlier look comes after this look's own. `before` is the refund as read,
     * still carrying it as waiting; `after` is the refund as stored once it is handed over.
     */
    public function testAFindingOfAnEarlierLookComesAfterTheLooksOwnWithTheRefundAsReadAndAsStored(): void
    {
        $refund = $this->refund();
        $this->received('EARLIER', 1010);
        self::assertSame([], $this->payments($this->failingHandOver()), 'stored, and left waiting');
        $this->received('NOW', 1020);

        $changes = $this->payments();

        self::assertSame([self::hash('NOW'), self::hash('EARLIER')], self::hashes($changes));
        $late = $changes[1];
        self::assertContains(self::hash('EARLIER'), array_column($late->before->pendingFindings(), 'hash'), 'before: waiting');
        self::assertEquals($this->stored($refund), $late->after);
        self::assertSame($changes[0]->after, $late->after, 'one write for both');
        self::assertTrue($late->finding?->handedOver);
        self::assertContains('LedgerDirect: a refund finding of an earlier look is handed over now', array_column($this->logger->records(), 'message'));
    }

    /*
     * Which look hands over what: every look hands over what waits on the refunds it looks at,
     * whatever the code. Both kinds of finding end in the same place of the platform.
     */

    public function testAPassHandsOverAPaymentAfterARefundThatWaits(): void
    {
        $refund = $this->refund(tag: 4711);
        $this->received('AGAIN', 1010);
        self::assertSame([], $this->payments($this->failingHandOver()), 'stored, and left waiting');
        $this->history(self::MERCHANT, []);

        $result = $this->reconciler()->reconcile(self::MERCHANT, 'testnet');

        self::assertSame([RefundFinding::PAYMENT_AFTER_REFUND], array_map(static fn (RefundChange $change): ?string => $change->finding?->code, $result->findings));
        self::assertSame([], $this->stored($refund)->pendingFindings());
        self::assertSame([], $this->payments());
    }

    public function testALookForPaymentsHandsOverAFindingOfThePassThatWaits(): void
    {
        $refund = $this->refund(tag: 4711);
        $this->history(self::MERCHANT, [self::payment('no tag', 1010)]);
        self::assertSame([], $this->reconciler($this->failingHandOver())->reconcile(self::MERCHANT, 'testnet')->findings, 'stored, and left waiting');

        $changes = $this->payments();

        self::assertSame([RefundFinding::TAG_MISMATCH], array_map(static fn (RefundChange $change): ?string => $change->finding?->code, $changes));
        self::assertSame([], $this->stored($refund)->pendingFindings());
    }

    /**
     * A refund cancelled since the look that failed carries no new payment after it, but it is
     * still followed up, and what waits on it is handed over.
     */
    public function testALookForPaymentsHandsOverWhatWaitsOnARefundCancelledSince(): void
    {
        $refund = $this->refund();
        $this->received('AGAIN', 1010);
        self::assertSame([], $this->payments($this->failingHandOver()), 'stored, and left waiting');
        $current = $this->stored($refund);
        self::assertTrue($this->refunds->update($current->cancelled(self::NOW), $current->version));

        self::assertSame([self::hash('AGAIN')], self::hashes($this->payments()));
    }

    /**
     * Seven days after a refund was closed nobody looks at it any more, and what still waits on
     * it stays on the record, where the administration shows it.
     */
    public function testWhatWaitsOnARefundThatIsNoLongerFollowedUpStaysThere(): void
    {
        $refund = $this->refund();
        $this->received('AGAIN', 1010);
        self::assertSame([], $this->payments($this->failingHandOver()), 'stored, and left waiting');
        $current = $this->stored($refund);
        self::assertTrue($this->refunds->update($current->cancelled(self::NOW - RefundReconciler::GRACE_SECONDS - 1), $current->version));
        $this->history(self::MERCHANT, []);

        self::assertSame([], $this->payments());
        self::assertSame([], $this->reconciler()->reconcile(self::MERCHANT, 'testnet')->findings);
        self::assertCount(1, $this->stored($refund)->pendingFindings());
    }

    /* ---------- records of 0.14.0 ---------- */

    /**
     * Rows as 0.14.0 stored them (`tests/Refund/fixtures/rows-0.14.0.json`): their findings have
     * no `handed_over`. They count as handed over, and no look hands them over again.
     */
    public function testTheFindingsOfARecordOf0140CountAsHandedOverAndNoLookHandsThemOver(): void
    {
        foreach (self::rows0140() as $row) {
            self::assertTrue($this->refunds->insert(Refund::fromRow($row, 'XRPL')));
        }
        $open = $this->stored(str_repeat('0', 31) . '1');
        self::assertCount(2, $open->findings);
        self::assertSame([], $open->pendingFindings());
        // The payment the record already carries as payment_after_refund, and the attempt it
        // carries as failed_attempt.
        $this->received('AGAIN', 1020);
        $this->history(self::MERCHANT, [self::payment('ATTEMPT', 1010, tag: 4711, result: 'tecDST_TAG_NEEDED')]);
        $versions = array_column($this->refunds->storedRows(), 'version');

        self::assertSame([], $this->payments());
        self::assertSame([], $this->reconciler()->reconcile(self::MERCHANT, 'testnet')->findings);
        self::assertSame($versions, array_column($this->refunds->storedRows(), 'version'), 'nothing written');
    }

    /* ---------- a look without a failure ---------- */

    /**
     * What a look returns is what it stored, in that order, each finding handed over and stored
     * as 0.14.0 stored it.
     */
    public function testALookWithoutAFailureReturnsWhatItStoredInTheOrderItStoredIt(): void
    {
        $older = $this->refund();
        $newer = $this->refund(createdLedger: 1015);
        $this->received('ONE', 1010);
        $this->received('TWO', 1020);
        $this->received('THREE', 1030);

        $changes = $this->payments();

        // Stored newest first, as the transaction table returns them.
        self::assertSame([self::hash('THREE'), self::hash('TWO'), self::hash('ONE')], self::hashes($changes));
        self::assertSame([$newer->id, $newer->id, $older->id], array_map(static fn (RefundChange $change): string => $change->after->id, $changes));
        foreach ($changes as $change) {
            self::assertTrue($change->finding?->handedOver);
            self::assertEquals($this->stored($change->after->id), $change->after);
        }
        foreach ($this->refunds->storedRows() as $row) {
            self::assertStringNotContainsString('handed_over', (string) $row['findings']);
        }
    }

    /* ---------- helpers ---------- */

    private function assertThrows(Closure $look): void
    {
        try {
            $look();
            self::fail('The look was expected to fail.');
        } catch (RuntimeException $exception) {
            self::assertSame('The database went away.', $exception->getMessage());
        }
    }

    /**
     * @param Closure(Refund, int, bool): bool $fails
     */
    private function failing(Closure $fails): FailingRefundRepository
    {
        return new FailingRefundRepository($this->refunds, $fails);
    }

    /** A repository that fails on every write that would hand findings over, and on no other. */
    private function failingHandOver(): FailingRefundRepository
    {
        return $this->failing(static fn (Refund $refund, int $update, bool $handOver): bool => $handOver);
    }

    /**
     * @return list<RefundChange>
     */
    private function payments(?RefundRepositoryInterface $refunds = null, ?LoggerInterface $logger = null): array
    {
        return (new PaymentsAfterRefund($this->transactions, $refunds ?? $this->refunds, $logger ?? $this->logger))
            ->lookFor(self::intent(), self::REFERENCE, self::NOW, self::NOW - RefundReconciler::GRACE_SECONDS);
    }

    private function reconciler(?RefundRepositoryInterface $refunds = null, ?LoggerInterface $logger = null): RefundReconciler
    {
        return new RefundReconciler(
            new XrplClient($this->node, new HttpFactory(), new HttpFactory()),
            $refunds ?? $this->refunds,
            $logger ?? $this->logger,
            new FrozenClock(self::NOW),
        );
    }

    /** An open order refund under the order's reference, from the paying account to the customer. */
    private function refund(int $tag = 4711, int $createdLedger = self::CREATED, string $payingAccount = self::MERCHANT): Refund
    {
        $number = ++$this->refundNumber;
        $refund = Refund::request(
            id: str_pad(dechex(0x100 + $number), 32, '0', STR_PAD_LEFT),
            chain: 'XRPL',
            network: 'testnet',
            purpose: Refund::PURPOSE_ORDER_REFUND,
            platformReference: self::REFERENCE,
            sourceHash: self::hash('SOURCE'),
            serial: $number,
            payingAccount: $payingAccount,
            destination: new RefundDestination(self::CUSTOMER, $tag, RefundDestination::ORIGIN_SENDER),
            // Open refunds with the same key cannot exist side by side.
            amount: LedgerAmount::native((string) (40 + $number)),
            reference: self::hash('reference-' . $number),
            createdAt: self::NOW - 3600 + $number,
            createdLedger: $createdLedger,
            createdBy: 'admin',
        );
        self::assertTrue($this->refunds->insert($refund));

        return $refund;
    }

    private function stored(Refund|string $refund): Refund
    {
        $stored = $this->refunds->find($refund instanceof Refund ? $refund->id : $refund);
        self::assertNotNull($stored);

        return $stored;
    }

    /** A payment of the customer on the order, as the payment sync stored it. */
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
            meta: ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => '24000000'],
            tx: ['TransactionType' => 'Payment'],
        )]);
    }

    /**
     * The node's newest validated ledger and what a paying account sent.
     *
     * @param list<array<string, mixed>> $entries
     */
    private function history(string $account, array $entries): void
    {
        $state = FakeNode::result('server-state.json');
        $state['state']['validated_ledger']['seq'] = self::VALIDATED;

        $this->node
            ->answer('server_state', $state)
            ->answer('account_tx ' . $account, ['status' => 'success', 'ledger_index_max' => self::VALIDATED, 'transactions' => $entries]);
    }

    /**
     * A payment from the paying account to the customer, 40 unless said otherwise, as an entry
     * of `account_tx`.
     *
     * @return array<string, mixed>
     */
    private static function payment(
        string $name,
        int $ledgerIndex,
        ?int $tag = null,
        string $from = self::MERCHANT,
        string $result = 'tesSUCCESS',
        ?string $invoiceId = null,
        string $drops = '40000000',
    ): array {
        $tx = [
            'Account' => $from,
            'Amount' => $drops,
            'Destination' => self::CUSTOMER,
            'Flags' => 0,
            'TransactionType' => 'Payment',
            'date' => 848500511,
            'hash' => self::hash($name),
            'ledger_index' => $ledgerIndex,
        ];
        if ($tag !== null) {
            $tx['DestinationTag'] = $tag;
        }
        if ($invoiceId !== null) {
            $tx['InvoiceID'] = $invoiceId;
        }

        $meta = ['TransactionResult' => $result];
        if ($result === 'tesSUCCESS') {
            $meta['delivered_amount'] = $drops;
        }

        return ['meta' => $meta, 'tx' => $tx, 'validated' => true];
    }

    /** A logger that throws on these lines, as one does whose log file cannot be opened. */
    private static function loggerFailingOn(string ...$messages): LoggerInterface
    {
        return new class (array_values($messages)) extends AbstractLogger {
            /** @param list<string> $messages */
            public function __construct(private readonly array $messages)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (in_array((string) $message, $this->messages, true)) {
                    throw new RuntimeException('The log file cannot be opened.');
                }
            }
        };
    }

    /** A finding another look stored and has not handed over. */
    private static function waiting(string $name): RefundFinding
    {
        return new RefundFinding(
            code: RefundFinding::FAILED_ATTEMPT,
            hash: self::hash($name),
            ledgerIndex: 1012,
            account: self::MERCHANT,
            destination: self::CUSTOMER,
            destinationTag: null,
            delivered: null,
            result: 'tecDST_TAG_NEEDED',
            transactionType: 'Payment',
            recordedAt: self::NOW,
            handedOver: false,
        );
    }

    /**
     * @param list<RefundChange> $changes
     * @return list<string>
     */
    private static function hashes(array $changes): array
    {
        return array_map(static fn (RefundChange $change): string => (string) $change->finding?->hash, $changes);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows0140(): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = json_decode((string) file_get_contents(__DIR__ . '/../Refund/fixtures/rows-0.14.0.json'), true, flags: JSON_THROW_ON_ERROR);

        return $rows;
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
