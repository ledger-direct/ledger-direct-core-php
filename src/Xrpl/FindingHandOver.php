<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Xrpl;

use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundChange;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Throwable;

/**
 * The last step of a look: hands its findings to the platform, each once (INVARIANTS.md,
 * "Refund", "Handing findings over").
 *
 * A look stores every finding as not handed over yet. When it has stored all it found, the
 * findings still waiting on the refunds it looked at — its own, and those of an earlier look that
 * failed before it got here — are marked handed over, one version-checked write per refund, and
 * exactly the findings that write turned are returned. A finding another look marked in between
 * is that look's to return.
 *
 * Never throws, not even when the logger does. A refund whose mark cannot be stored keeps its
 * findings waiting, the failure is logged, and the next look on the refund hands them over.
 *
 * @internal used by RefundReconciler and PaymentsAfterRefund
 */
final class FindingHandOver
{
    /** How often a mark is written again when another process changed the refund in between. */
    private const MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly RefundRepositoryInterface $refunds,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<RefundChange> $stored what the look stored, in that order. Each refund in it is
     *     looked at too, as it was last stored; an execution hands nothing over.
     * @param array<string, Refund> $refunds the other refunds the look looked at, by id
     * @return list<RefundChange> the findings handed over: those in $stored first, in their order,
     *     then those an earlier look stored, refund by refund. `before` is the refund before the
     *     finding was stored — for an earlier look's finding, the refund as read here, already
     *     carrying it; `after` is the refund as stored by the mark, every finding handed over.
     */
    public function handOver(array $stored, array $refunds): array
    {
        foreach ($stored as $change) {
            $known = $refunds[$change->after->id] ?? null;
            if ($known === null || $change->after->version > $known->version) {
                $refunds[$change->after->id] = $change->after;
            }
        }

        /** @var array<string, array{0: Refund, 1: Refund}> $marked the refund as read, and as marked */
        $marked = [];
        foreach ($refunds as $id => $refund) {
            $mark = $this->mark($refund);
            if ($mark !== null) {
                $marked[$id] = $mark;
            }
        }

        $changes = [];
        /** @var array<string, true> $given */
        $given = [];

        foreach ($stored as $change) {
            $id = $change->after->id;
            $hash = $change->finding?->hash;
            $finding = $hash === null || !isset($marked[$id]) ? null : self::waiting($marked[$id][0], $hash);
            if ($finding === null) {
                continue;
            }

            $changes[] = new RefundChange($change->before, $marked[$id][1], $finding->asHandedOver());
            $given[$id . ' ' . $finding->hash] = true;
        }

        foreach ($marked as $id => [$read, $after]) {
            foreach ($read->pendingFindings() as $finding) {
                if (isset($given[$id . ' ' . $finding->hash])) {
                    continue;
                }

                $changes[] = new RefundChange($read, $after, $finding->asHandedOver());
                $this->log(LogLevel::INFO, 'LedgerDirect: a refund finding of an earlier look is handed over now', [
                    'refund' => $id,
                    'finding' => $finding->code,
                    'hash' => $finding->hash,
                ]);
            }
        }

        return $changes;
    }

    /**
     * Stores the refund with every finding handed over.
     *
     * @return array{0: Refund, 1: Refund}|null the refund the mark was made on, and as stored with
     *     it; null when nothing was waiting or the mark could not be stored
     */
    private function mark(Refund $refund): ?array
    {
        $current = $refund;

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $marked = $current->withFindingsHandedOver();
            if ($marked === $current) {
                return null;
            }

            try {
                if ($this->refunds->update($marked, $current->version)) {
                    return [$current, $marked];
                }

                $current = $this->refunds->find($refund->id);
            } catch (Throwable $exception) {
                $this->log(LogLevel::WARNING, 'LedgerDirect: refund findings could not be handed over, the next look hands them over', [
                    'refund' => $refund->id,
                    'exception' => $exception->getMessage(),
                ]);

                return null;
            }

            if ($current === null) {
                return null;
            }
        }

        $this->log(LogLevel::WARNING, 'LedgerDirect: refund findings could not be handed over, the refund kept changing; the next look hands them over', [
            'refund' => $refund->id,
        ]);

        return null;
    }

    /**
     * Logs, and throws nothing: the marks of other refunds may be stored already, and a logger
     * that fails must not take the findings they hand over with it.
     *
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context): void
    {
        try {
            $this->logger->log($level, $message, $context);
        } catch (Throwable) {
            // The findings count for more than the line.
        }
    }

    private static function waiting(Refund $refund, string $hash): ?RefundFinding
    {
        foreach ($refund->pendingFindings() as $finding) {
            if ($finding->hash === $hash) {
                return $finding;
            }
        }

        return null;
    }
}
