<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Xrpl;

use Brick\Math\BigDecimal;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Port\XrplTransactionRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundChange;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Payments that arrived on an order after a refund of its money was created, kept as findings
 * (`payment_after_refund`) on that refund: a customer who pays a refunded order again is not
 * left to the list of received payments alone. See INVARIANTS.md, "Refund".
 *
 * Reads the database only. What it sees is what the payment sync stored for the intent's
 * account and tag, so the adapter syncs that account before it asks.
 */
final class PaymentsAfterRefund
{
    /** How often a finding is written again when another process changed the refund in between. */
    private const MAX_ATTEMPTS = 3;

    /**
     * The types that deliver to their Destination, so money arrived even when the row says
     * nothing readable about how much. A row without a type is read as a Payment.
     */
    private const DELIVERING_TYPES = ['Payment', 'Remit'];

    public function __construct(
        private readonly XrplTransactionRepositoryInterface $transactions,
        private readonly RefundRepositoryInterface $refunds,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Every payment on the intent's identifier, in any asset and on the intent's network, that
     * arrived in a ledger after an order refund under the platform reference was created. It
     * becomes a finding on the newest such refund that is not cancelled, once, while that refund
     * is followed up (open, or closed at or after $closedSince).
     *
     * @return list<RefundChange> the findings this look added, each with the refund as stored
     */
    public function lookFor(PaymentIntent $intent, string $platformReference, int $now, int $closedSince): array
    {
        /** @var array<string, Refund> $holding */
        $holding = [];
        foreach ($this->refunds->findByPlatformReference($platformReference) as $refund) {
            if ($refund->network === $intent->network && $refund->purpose === Refund::PURPOSE_ORDER_REFUND && !$refund->isCancelled()) {
                $holding[$refund->id] = $refund;
            }
        }

        if ($holding === []) {
            return [];
        }

        $changes = [];
        foreach ($this->transactions->findTransactions($intent->destinationAccount, $intent->destinationTag) as $transaction) {
            // The same account and tag exist on testnet and mainnet; test money is not the order's.
            if ($transaction->network !== $intent->network) {
                continue;
            }

            if (($transaction->meta['TransactionResult'] ?? LedgerTransaction::RESULT_SUCCESS) !== LedgerTransaction::RESULT_SUCCESS) {
                continue;
            }

            $ledgerIndex = (int) $transaction->ledgerIndex;
            $carrier = self::carrier($holding, $ledgerIndex);
            if ($carrier === null || !self::followedUp($carrier, $closedSince)) {
                continue;
            }

            $delivered = $this->delivered($transaction);
            $type = self::type($transaction);
            if (!self::isPayment($delivered, $type)) {
                continue;
            }

            $finding = $this->finding($transaction, $ledgerIndex, $delivered, $type, $now);
            if ($finding === null) {
                continue;
            }

            $change = $this->record($carrier, $finding);
            if ($change !== null) {
                $changes[] = $change;
                $holding[$change->after->id] = $change->after;
            }
        }

        return $changes;
    }

    /**
     * The newest refund created in a ledger before the payment's. Created in the same ledger is
     * not before: the refund was made on what that ledger showed.
     *
     * @param array<string, Refund> $holding oldest first
     */
    private static function carrier(array $holding, int $ledgerIndex): ?Refund
    {
        $carrier = null;
        foreach ($holding as $refund) {
            if ($refund->createdLedger < $ledgerIndex && ($carrier === null || $refund->createdLedger >= $carrier->createdLedger)) {
                $carrier = $refund;
            }
        }

        return $carrier;
    }

    private static function followedUp(Refund $refund, int $closedSince): bool
    {
        return $refund->isAwaitingExecution() || ($refund->closedAt !== null && $refund->closedAt >= $closedSince);
    }

    /**
     * Whether money arrived. A readable amount decides, whatever the type, as in the payment
     * sync; a zero is no payment (INVARIANTS.md, "Settlement"). Without one, only a type that
     * delivers to its Destination did: an EscrowCreate or a CheckCreate names the account too,
     * and delivered nothing.
     */
    private static function isPayment(?LedgerAmount $delivered, string $type): bool
    {
        if ($delivered !== null) {
            return !BigDecimal::of($delivered->value)->isZero();
        }

        return in_array($type, self::DELIVERING_TYPES, true);
    }

    private static function type(XrplTransaction $transaction): string
    {
        $type = $transaction->tx['TransactionType'] ?? null;

        return is_string($type) ? $type : 'Payment';
    }

    private function finding(XrplTransaction $transaction, int $ledgerIndex, ?LedgerAmount $delivered, string $type, int $now): ?RefundFinding
    {
        try {
            return new RefundFinding(
                code: RefundFinding::PAYMENT_AFTER_REFUND,
                hash: strtoupper($transaction->hash),
                ledgerIndex: $ledgerIndex,
                account: $transaction->account,
                destination: $transaction->destination,
                destinationTag: $transaction->destinationTag,
                delivered: $delivered,
                result: LedgerTransaction::RESULT_SUCCESS,
                transactionType: $type,
                recordedAt: $now,
            );
        } catch (InvalidArgumentException $exception) {
            $this->logger->warning('LedgerDirect: a payment after a refund could not be recorded, its stored row is unreadable', [
                'hash' => $transaction->hash,
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * What arrived; null when the row says nothing readable about it. A payment without one is
     * still reported: that it arrived is what the merchant has to know.
     */
    private function delivered(XrplTransaction $transaction): ?LedgerAmount
    {
        $wire = $transaction->meta['delivered_amount'] ?? $transaction->meta['DeliveredAmount'] ?? null;
        if ($wire === null) {
            return null;
        }

        try {
            return LedgerAmount::fromWire($wire);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Stores the finding on the refund. Another process may change the refund in between: read
     * it again and try again; a refund that was cancelled meanwhile carries nothing, and the next
     * look picks the carrier again.
     */
    private function record(Refund $refund, RefundFinding $finding): ?RefundChange
    {
        $current = $refund;
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            if ($current->isCancelled()) {
                return null;
            }

            $after = $current->withFinding($finding);
            if ($after === $current) {
                return null;
            }

            if ($this->refunds->update($after, $current->version)) {
                $this->logger->warning('LedgerDirect: refund finding', [
                    'refund' => $after->id,
                    'finding' => $finding->code,
                    'hash' => $finding->hash,
                    'result' => $finding->result,
                ]);

                return new RefundChange($current, $after, $finding);
            }

            $current = $this->refunds->find($refund->id);
            if ($current === null) {
                return null;
            }
        }

        $this->logger->warning('LedgerDirect: a payment after a refund could not be recorded, the refund kept changing', [
            'refund' => $refund->id,
            'hash' => $finding->hash,
        ]);

        return null;
    }
}
