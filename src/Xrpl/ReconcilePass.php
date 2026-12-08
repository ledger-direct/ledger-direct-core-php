<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Xrpl;

use Hardcastle\LedgerDirect\Core\Refund\ReconcileResult;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundChange;

/**
 * A pass of the reconciler before its findings are handed over: what RefundReconciler::pass()
 * stored, for RefundReconciler::handOver().
 *
 * @internal used by RefundReconciler and RefundService
 */
final readonly class ReconcilePass
{
    /**
     * @param ReconcileResult $result whether the ledger was read to the end, why not, and what
     *     could not be looked for; without executions and findings, which come from $stored
     * @param list<RefundChange> $stored executions and findings, in the order they were stored
     * @param array<string, Refund> $watched the refunds the pass looked after, by id, as read at
     *     its start
     */
    public function __construct(
        public ReconcileResult $result,
        public array $stored,
        public array $watched,
    ) {
    }
}
