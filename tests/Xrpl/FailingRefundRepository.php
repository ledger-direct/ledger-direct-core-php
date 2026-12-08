<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Tests\Xrpl;

use Closure;
use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use RuntimeException;

/**
 * A repository whose database goes away: an update the given rule picks throws, as a platform's
 * repository does when its connection drops. Everything else reaches the inner repository.
 */
final class FailingRefundRepository implements RefundRepositoryInterface
{
    /** How many updates were asked for, the failing ones included. */
    public int $updates = 0;

    /**
     * @param Closure(Refund, int, bool): bool $fails whether the update of this refund throws;
     *     gets the number of the update, from 1, and whether it is the one that hands the
     *     refund's findings over
     * @param bool $findFails whether find() throws, every time
     */
    public function __construct(
        private readonly RefundRepositoryInterface $inner,
        private readonly Closure $fails,
        private readonly bool $findFails = false,
    ) {
    }

    public function insert(Refund $refund): bool
    {
        return $this->inner->insert($refund);
    }

    public function update(Refund $refund, int $expectedVersion): bool
    {
        $stored = $this->inner->find($refund->id);
        $handOver = $stored !== null && $stored->pendingFindings() !== [] && $refund->pendingFindings() === [];

        if (($this->fails)($refund, ++$this->updates, $handOver)) {
            throw new RuntimeException('The database went away.');
        }

        return $this->inner->update($refund, $expectedVersion);
    }

    public function find(string $id): ?Refund
    {
        if ($this->findFails) {
            throw new RuntimeException('The database went away.');
        }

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
}
