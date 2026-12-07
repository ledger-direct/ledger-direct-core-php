<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Tests\Xrpl;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Hardcastle\LedgerDirect\Core\Testing\FakeHttpClient;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryCache;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryXrplTransactionRepository;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncService;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplClient;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplRpcException;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use Hardcastle\LedgerDirect\Core\Tests\IniPrecision;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SyncServiceTest extends TestCase
{
    use IniPrecision;

    private const OWN_ADDRESS = 'rOwnAddress';

    private const RLUSD_CURRENCY = '524C555344000000000000000000000000000000';

    private const RLUSD_ISSUER = 'rQhWct2fv4Vc4KRjRgMrxa8xPN9Zx9iLKV';

    public function testSyncStoresOnlyIncomingTransactions(): void
    {
        [$client, $repository, $service] = $this->makeService();

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([
            $this->rawTx(hash: 'HASH_IN', account: 'rSender', destination: self::OWN_ADDRESS),
            $this->rawTx(hash: 'HASH_OUT', account: self::OWN_ADDRESS, destination: 'rSomeoneElse'),
        ]));

        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $hashes = array_map(static fn (XrplTransaction $t): string => $t->hash, $repository->storedTransactions());
        self::assertSame(['HASH_IN'], $hashes);
    }

    public function testDoesNotDuplicateAnAlreadyStoredHash(): void
    {
        [$client, $repository, $service] = $this->makeService();

        $repository->saveTransactions([$this->hydrated(hash: 'HASH_EXISTING', ledgerIndex: '100')]);

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([
            $this->rawTx(hash: 'HASH_EXISTING', account: 'rSender', destination: self::OWN_ADDRESS),
            $this->rawTx(hash: 'HASH_NEW', account: 'rSender', destination: self::OWN_ADDRESS),
        ]));

        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        self::assertCount(2, $repository->storedTransactions());
    }

    public function testFollowsPaginationAcrossMultiplePages(): void
    {
        [$client, $repository, $service] = $this->makeService();

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse(
            [$this->rawTx(hash: 'HASH_PAGE_1', account: 'rSender', destination: self::OWN_ADDRESS)],
            marker: 'page-2-marker',
        ));
        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse(
            [$this->rawTx(hash: 'HASH_PAGE_2', account: 'rSender', destination: self::OWN_ADDRESS)],
        ));

        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $hashes = array_map(static fn (XrplTransaction $t): string => $t->hash, $repository->storedTransactions());
        sort($hashes);
        self::assertSame(['HASH_PAGE_1', 'HASH_PAGE_2'], $hashes);
    }

    public function testResumesFromTheLastSyncedLedgerIndex(): void
    {
        [$client, $repository, $service] = $this->makeService();

        $repository->saveTransactions([$this->hydrated(hash: 'HASH_OLD', ledgerIndex: '500')]);

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([]));

        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $sentBody = json_decode((string) $client->lastRequest()?->getBody(), true);
        self::assertSame(500, $sentBody['params'][0]['ledger_index_min'], 'the stored ledger itself is read again');
    }

    /**
     * A stored row says that its ledger was reached, not that it was read to its end: the pass
     * that stored it may have failed before the next page. Ledger 150 continues on the page that
     * never came, so the next pass has to read it again instead of starting after it.
     */
    #[DataProvider('answersThatFailAPass')]
    public function testAPassThatFailsBetweenTwoPagesLosesNothingOfItsLastLedger(Response $failure): void
    {
        [$client, $repository, $service] = $this->makeService();

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([
            $this->rawTx(hash: 'HASH_LEDGER_100', account: 'rSender', destination: self::OWN_ADDRESS, ledgerIndex: 100),
            $this->rawTx(hash: 'HASH_LEDGER_150_A', account: 'rSender', destination: self::OWN_ADDRESS, ledgerIndex: 150),
        ], marker: 'page-2-marker'));
        $client->queueResponse('s.altnet.rippletest.net', $failure);

        try {
            $service->syncTransactions(self::OWN_ADDRESS, 'testnet');
            self::fail('The failed page has to fail the pass.');
        } catch (XrplRpcException) {
            // The adapter logs it and syncs again later.
        }

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([
            $this->rawTx(hash: 'HASH_LEDGER_150_A', account: 'rSender', destination: self::OWN_ADDRESS, ledgerIndex: 150),
            $this->rawTx(hash: 'HASH_LEDGER_150_B', account: 'rSender', destination: self::OWN_ADDRESS, ledgerIndex: 150),
        ]));
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $params = self::sentParams($client);
        self::assertCount(3, $params);
        self::assertArrayNotHasKey('marker', $params[2], 'a marker does not outlive its pass');
        self::assertSame(150, $params[2]['ledger_index_min'], 'ledger 150 was only partly read');

        $hashes = array_map(static fn (XrplTransaction $t): string => $t->hash, $repository->storedTransactions());
        sort($hashes);
        self::assertSame(['HASH_LEDGER_100', 'HASH_LEDGER_150_A', 'HASH_LEDGER_150_B'], $hashes);
    }

    /**
     * @return iterable<string, array{Response}>
     */
    public static function answersThatFailAPass(): iterable
    {
        yield 'an error of the node' => [new Response(200, [], json_encode([
            'result' => ['status' => 'error', 'error' => 'tooBusy'],
        ]))];
        yield 'an answer without a transaction list' => [new Response(200, [], json_encode([
            'result' => ['status' => 'success'],
        ]))];
        yield 'a server error' => [new Response(503, [], 'Service Unavailable')];
    }

    /**
     * The page cap ends a pass the same way: the last ledger it stored from may go on behind
     * the marker. Without a cache there is nothing but the stored rows to continue from.
     */
    public function testAPassStoppedAtThePageCapReadsItsLastLedgerAgainWithoutACache(): void
    {
        [$client, , $service] = $this->makeService();

        for ($page = 1; $page <= 1000; $page++) {
            $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([
                $this->rawTx(hash: "HASH_PAGE_{$page}", account: 'rSender', destination: self::OWN_ADDRESS, ledgerIndex: 100 + intdiv($page, 2)),
            ], 'MARKER'));
        }
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([]));
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $params = self::sentParams($client);
        self::assertCount(1001, $params);
        self::assertSame(600, $params[1000]['ledger_index_min'], 'ledger 600 was only partly read');
    }

    /**
     * A single mainnet row (ledger index ~100 million) used to pin the
     * global cursor above every testnet ledger, so the testnet sync asked
     * for a range that does not exist and silently returned nothing —
     * permanently, with no way out but editing the database.
     */
    public function testTheCursorIgnoresRowsFromAnotherNetwork(): void
    {
        [$client, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            $this->hydrated(hash: 'HASH_MAINNET', ledgerIndex: '100000000', network: 'mainnet'),
            $this->hydrated(hash: 'HASH_TESTNET', ledgerIndex: '500', network: 'testnet'),
        ]);

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([]));

        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $sentBody = json_decode((string) $client->lastRequest()?->getBody(), true);
        self::assertSame(500, $sentBody['params'][0]['ledger_index_min']);
    }

    public function testTheCursorIgnoresRowsForAnotherDestinationAccount(): void
    {
        [$client, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            $this->hydrated(hash: 'HASH_OTHER_ACCOUNT', ledgerIndex: '900000', destination: 'rPreviousAddress'),
            $this->hydrated(hash: 'HASH_OURS', ledgerIndex: '500'),
        ]);

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([]));

        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $sentBody = json_decode((string) $client->lastRequest()?->getBody(), true);
        self::assertSame(500, $sentBody['params'][0]['ledger_index_min']);
    }

    /**
     * The testnet reset case. Rows from the previous epoch sat at ledger
     * index ~45 million while the live testnet was back at ~20.5 million,
     * so every sync failed with lgrIdxsInvalid — for every order, forever,
     * until the rows were deleted by hand.
     */
    public function testRecoversFromATestnetResetByResyncingWithoutACursor(): void
    {
        [$client, $repository, $service, $logger] = $this->makeService();

        $repository->saveTransactions([$this->hydrated(hash: 'HASH_STALE_EPOCH', ledgerIndex: '45000000')]);

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxErrorResponse('lgrIdxsInvalid'));
        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([
            $this->rawTx(hash: 'HASH_AFTER_RESET', account: 'rSender', destination: self::OWN_ADDRESS),
        ]));

        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $requests = $client->sentRequests();
        self::assertCount(2, $requests);

        $first = json_decode((string) $requests[0]->getBody(), true);
        self::assertSame(45000000, $first['params'][0]['ledger_index_min']);

        $retry = json_decode((string) $requests[1]->getBody(), true);
        self::assertArrayNotHasKey('ledger_index_min', $retry['params'][0]);

        $hashes = array_map(static fn (XrplTransaction $t): string => $t->hash, $repository->storedTransactions());
        self::assertContains('HASH_AFTER_RESET', $hashes);
        self::assertSame('warning', $logger->records()[0]['level']);
        self::assertSame(45000000, $logger->records()[0]['context']['cursor'], 'the warning names the stored cursor');
    }

    /**
     * The stale rows stay after a reset, so the stored cursor stays above the live ledger for
     * the whole new epoch. With a cache, only the first sync after the reset fails and resyncs;
     * later ones continue from the ledger the resync reached.
     */
    public function testAfterAResetOnlyTheFirstSyncFailsWhenACacheRemembersTheNewEpoch(): void
    {
        [$client, $repository, $service, $logger] = $this->makeService(new InMemoryCache());
        $repository->saveTransactions([$this->hydrated(hash: 'HASH_STALE_EPOCH', ledgerIndex: '45000000')]);

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxErrorResponse('lgrIdxsInvalid'));
        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([
            $this->rawTx(hash: 'HASH_FIRST', account: 'rSender', destination: self::OWN_ADDRESS, ledgerIndex: 300),
        ]));
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([
            $this->rawTx(hash: 'HASH_SECOND', account: 'rSender', destination: self::OWN_ADDRESS, ledgerIndex: 900),
        ]));
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([]));
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $params = self::sentParams($client);
        self::assertCount(4, $params, 'one failing request, the resync, then one request per sync');
        self::assertSame(45000000, $params[0]['ledger_index_min']);
        self::assertArrayNotHasKey('ledger_index_min', $params[1]);
        self::assertSame(301, $params[2]['ledger_index_min']);
        self::assertSame(901, $params[3]['ledger_index_min']);

        $hashes = array_map(static fn (XrplTransaction $t): string => $t->hash, $repository->storedTransactions());
        self::assertContains('HASH_SECOND', $hashes, 'a payment after the reset arrives');
        self::assertCount(1, array_filter($logger->records(), static fn (array $r): bool => $r['level'] === 'warning'));
    }

    /**
     * A resync that stops at the page cap may have fetched only part of its last ledger. The
     * remembered cursor then fetches that ledger again instead of starting after it.
     */
    public function testAResyncStoppedAtThePageCapFetchesItsLastLedgerAgain(): void
    {
        [$client, $repository, $service] = $this->makeService(new InMemoryCache());
        $repository->saveTransactions([$this->hydrated(hash: 'HASH_STALE_EPOCH', ledgerIndex: '45000000')]);

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxErrorResponse('lgrIdxsInvalid'));
        for ($page = 1; $page <= 1000; $page++) {
            $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([
                $this->rawTx(hash: "HASH_PAGE_{$page}", account: 'rSender', destination: self::OWN_ADDRESS, ledgerIndex: 100 + intdiv($page, 2)),
            ], 'MARKER'));
        }
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([]));
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $params = self::sentParams($client);
        self::assertCount(1002, $params);
        self::assertSame(600, $params[1001]['ledger_index_min'], 'ledger 600 was only partly fetched');
    }

    /** A fresh account after a reset has nothing to continue from: no cursor, which is cheap. */
    public function testAnEmptyResyncLeavesTheNextSyncWithoutACursorAndWithoutAFailure(): void
    {
        [$client, $repository, $service] = $this->makeService(new InMemoryCache());
        $repository->saveTransactions([$this->hydrated(hash: 'HASH_STALE_EPOCH', ledgerIndex: '45000000')]);

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxErrorResponse('lgrIdxsInvalid'));
        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([]));
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([]));
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $params = self::sentParams($client);
        self::assertCount(3, $params);
        self::assertArrayNotHasKey('ledger_index_min', $params[2]);
    }

    /** No cache, or the note evicted: the behaviour before, a failing request on every sync. */
    public function testWithoutACacheEverySyncAfterAResetFailsFirst(): void
    {
        [$client, $repository, $service] = $this->makeService();
        $repository->saveTransactions([$this->hydrated(hash: 'HASH_STALE_EPOCH', ledgerIndex: '45000000')]);

        for ($i = 0; $i < 2; $i++) {
            $client->queueResponse('s.altnet.rippletest.net', $this->accountTxErrorResponse('lgrIdxsInvalid'));
            $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([]));
            $service->syncTransactions(self::OWN_ADDRESS, 'testnet');
        }

        $params = self::sentParams($client);
        self::assertCount(4, $params);
        self::assertSame(45000000, $params[2]['ledger_index_min']);
    }

    /**
     * Xahau trims history: a cursor below a node's oldest ledger fails the same way, and the
     * resync then stores rows above it. The repository reports a new cursor, the note no
     * longer matches it and the stored cursor is used as it always was.
     */
    public function testANoteForAnotherCursorIsIgnored(): void
    {
        [$client, $repository, $service] = $this->makeService(new InMemoryCache(), 'XAHAU');
        $repository->saveTransactions([$this->hydrated(hash: 'HASH_OLD', ledgerIndex: '500')]);

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxErrorResponse('lgrIdxsInvalid'));
        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([
            $this->rawTx(hash: 'HASH_NEWER', account: 'rSender', destination: self::OWN_ADDRESS, ledgerIndex: 8000),
        ]));
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([]));
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        self::assertSame(8000, self::sentParams($client)[2]['ledger_index_min']);
    }

    /** Without a reset nothing is written and the stored cursor is used, as before. */
    public function testAnOrdinarySyncNeitherReadsNorNeedsANote(): void
    {
        $cache = new InMemoryCache();
        [$client, $repository, $service] = $this->makeService($cache);
        $repository->saveTransactions([$this->hydrated(hash: 'HASH_OLD', ledgerIndex: '500')]);

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([]));
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        self::assertSame(500, self::sentParams($client)[0]['ledger_index_min']);
        self::assertSame([], $cache->keys());
    }

    /** A cache that fails degrades to the behaviour before, never to no sync. */
    public function testABrokenCacheStillSyncs(): void
    {
        $cache = new InMemoryCache();
        $cache->failOn('get', 'set');
        [$client, $repository, $service] = $this->makeService($cache);
        $repository->saveTransactions([$this->hydrated(hash: 'HASH_STALE_EPOCH', ledgerIndex: '45000000')]);

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxErrorResponse('lgrIdxsInvalid'));
        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([
            $this->rawTx(hash: 'HASH_AFTER_RESET', account: 'rSender', destination: self::OWN_ADDRESS, ledgerIndex: 300),
        ]));
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $hashes = array_map(static fn (XrplTransaction $t): string => $t->hash, $repository->storedTransactions());
        self::assertContains('HASH_AFTER_RESET', $hashes);
    }

    public function testTheNoteKeyUsesOnlyCharactersPsr16Guarantees(): void
    {
        $cache = new InMemoryCache();
        [$client, $repository, $service] = $this->makeService($cache, 'XAHAU');
        $repository->saveTransactions([$this->hydrated(hash: 'HASH_STALE_EPOCH', ledgerIndex: '45000000')]);

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxErrorResponse('lgrIdxsInvalid'));
        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([]));
        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        self::assertCount(1, $cache->keys());
        foreach ($cache->keys() as $key) {
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_.]{1,64}$/', $key);
        }
    }

    public function testAnRpcErrorThatIsNotAStaleCursorStillPropagates(): void
    {
        [$client, $repository, $service] = $this->makeService();

        $repository->saveTransactions([$this->hydrated(hash: 'HASH_OLD', ledgerIndex: '500')]);

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxErrorResponse('actNotFound'));

        $this->expectException(XrplRpcException::class);

        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');
    }

    /**
     * Without a cursor there is nothing to recover *from*: retrying the
     * identical call would fail identically, so the error must surface
     * rather than double every failing sync.
     */
    public function testAStaleCursorErrorWithoutACursorIsNotRetried(): void
    {
        [$client, , $service] = $this->makeService();

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxErrorResponse('lgrIdxsInvalid'));

        try {
            $service->syncTransactions(self::OWN_ADDRESS, 'testnet');
            self::fail('Expected XrplRpcException.');
        } catch (XrplRpcException) {
            self::assertCount(1, $client->sentRequests());
        }
    }

    public function testSyncedTransactionsRecordTheNetworkTheyCameFrom(): void
    {
        [$client, $repository, $service] = $this->makeService();

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([
            $this->rawTx(hash: 'HASH_IN', account: 'rSender', destination: self::OWN_ADDRESS),
        ]));

        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        self::assertSame('testnet', $repository->storedTransactions()[0]->network);
    }

    public function testSkipsAMalformedEntryAndLogsAWarningWithoutLosingTheRest(): void
    {
        [$client, $repository, $service, $logger] = $this->makeService();

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([
            ['tx' => ['Destination' => self::OWN_ADDRESS, 'Account' => 'rSender']], // missing hash, ledger_index, ...
            $this->rawTx(hash: 'HASH_VALID', account: 'rSender', destination: self::OWN_ADDRESS),
        ]));

        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $hashes = array_map(static fn (XrplTransaction $t): string => $t->hash, $repository->storedTransactions());
        self::assertSame(['HASH_VALID'], $hashes);
        self::assertSame(1, $logger->count());
        self::assertSame('warning', $logger->records()[0]['level']);
    }

    /**
     * The tx_ctid column is sixteen characters, and not every database
     * refuses a longer value — MySQL under INSERT IGNORE or without strict
     * mode truncates silently. So the core refuses it before storage, the
     * way it refuses an entry with a missing hash.
     */
    public function testSkipsATransactionWithAMalformedCtidInsteadOfLettingADatabaseTruncateIt(): void
    {
        [$client, $repository, $service, $logger] = $this->makeService();

        $overlong = $this->rawTx(hash: 'HASH_OVERLONG', account: 'rSender', destination: self::OWN_ADDRESS);
        $overlong['tx']['ctid'] = 'C0000000000000000000000';
        $lowercase = $this->rawTx(hash: 'HASH_LOWERCASE', account: 'rSender', destination: self::OWN_ADDRESS);
        $lowercase['tx']['ctid'] = 'c000006400000001';

        $client->queueResponse('s.altnet.rippletest.net', $this->accountTxResponse([
            $overlong,
            $lowercase,
            $this->rawTx(hash: 'HASH_VALID', account: 'rSender', destination: self::OWN_ADDRESS),
        ]));

        $service->syncTransactions(self::OWN_ADDRESS, 'testnet');

        $hashes = array_map(static fn (XrplTransaction $t): string => $t->hash, $repository->storedTransactions());
        self::assertSame(['HASH_VALID'], $hashes);
        self::assertSame(2, $logger->count());
        self::assertStringContainsString('malformed ctid', $logger->records()[0]['context']['exception']);
    }

    public function testFindTransactionsReturnsEveryCandidateNewestFirst(): void
    {
        [, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            $this->hydrated(hash: 'HASH_OLD', ledgerIndex: '100', destination: 'rDest', destinationTag: 123),
            $this->hydrated(hash: 'HASH_NEW', ledgerIndex: '900', destination: 'rDest', destinationTag: 123),
            $this->hydrated(hash: 'HASH_OTHER_TAG', ledgerIndex: '950', destination: 'rDest', destinationTag: 999),
        ]);

        $hashes = array_map(
            static fn (XrplTransaction $t): string => $t->hash,
            $service->findTransactions('rDest', 123),
        );

        self::assertSame(['HASH_NEW', 'HASH_OLD'], $hashes);
        self::assertSame([], $service->findTransactions('rDest', 4242));
    }

    /**
     * WooCommerce order #135: an old RLUSD payment sat on the tag an XRP
     * order was quoted against. Taking "the first" candidate handed an
     * issued-currency amount to a native-asset intent, withFulfillment()
     * threw, and the order stayed open forever — with the real XRP payment
     * present and never looked at.
     */
    public function testFindTransactionForSkipsTheOtherAssetClassAndPicksTheRealPayment(): void
    {
        [, $repository, $service, $logger] = $this->makeService();

        $repository->saveTransactions([
            $this->hydrated(
                hash: 'HASH_STRAY_RLUSD',
                ledgerIndex: '900',
                destination: 'rDest',
                destinationTag: 114729,
                meta: ['delivered_amount' => [
                    'currency' => self::RLUSD_CURRENCY,
                    'value' => '10.00',
                    'issuer' => self::RLUSD_ISSUER,
                ]],
            ),
            $this->hydrated(
                hash: 'HASH_REAL_XRP',
                ledgerIndex: '800',
                destination: 'rDest',
                destinationTag: 114729,
                meta: ['delivered_amount' => '827440'],
            ),
        ]);

        $found = $service->findTransactionFor($this->xrpIntent());

        self::assertSame('HASH_REAL_XRP', $found?->hash);
        self::assertSame('warning', $logger->records()[0]['level']);
    }

    public function testFindTransactionForPrefersTheNewestCandidateOfTheQuotedClass(): void
    {
        [, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            $this->hydrated(
                hash: 'HASH_EARLIER',
                ledgerIndex: '700',
                destination: 'rDest',
                destinationTag: 114729,
                meta: ['delivered_amount' => '100000'],
            ),
            $this->hydrated(
                hash: 'HASH_LATER',
                ledgerIndex: '800',
                destination: 'rDest',
                destinationTag: 114729,
                meta: ['delivered_amount' => '827440'],
            ),
        ]);

        self::assertSame('HASH_LATER', $service->findTransactionFor($this->xrpIntent())?->hash);
    }

    public function testFindTransactionForReturnsNullWhenOnlyTheWrongAssetClassIsPresent(): void
    {
        [, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            $this->hydrated(
                hash: 'HASH_STRAY_RLUSD',
                ledgerIndex: '900',
                destination: 'rDest',
                destinationTag: 114729,
                meta: ['delivered_amount' => [
                    'currency' => self::RLUSD_CURRENCY,
                    'value' => '10.00',
                    'issuer' => self::RLUSD_ISSUER,
                ]],
            ),
        ]);

        self::assertNull($service->findTransactionFor($this->xrpIntent()));
    }

    /**
     * A wrong-issuer token is a real payment attempt on this order, not
     * noise: SettlementPolicy is what declares it non-settling, so the
     * platform can tell the customer their token was wrong. Skipping it
     * here would show them nothing at all.
     */
    public function testFindTransactionForKeepsAWrongIssuerCandidateForSettlementPolicy(): void
    {
        [, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            $this->hydrated(
                hash: 'HASH_WRONG_ISSUER',
                ledgerIndex: '900',
                destination: 'rDest',
                destinationTag: 114729,
                meta: ['delivered_amount' => [
                    'currency' => self::RLUSD_CURRENCY,
                    'value' => '10.00',
                    'issuer' => 'rImpostorIssuerAddress',
                ]],
            ),
        ]);

        self::assertSame('HASH_WRONG_ISSUER', $service->findTransactionFor($this->rlusdIntent())?->hash);
    }

    public function testFindTransactionForSkipsAnUnreadableDeliveredAmountRatherThanAborting(): void
    {
        [, $repository, $service, $logger] = $this->makeService();

        $repository->saveTransactions([
            $this->hydrated(
                hash: 'HASH_UNAVAILABLE',
                ledgerIndex: '900',
                destination: 'rDest',
                destinationTag: 114729,
                meta: ['delivered_amount' => 'unavailable'],
            ),
            $this->hydrated(
                hash: 'HASH_REAL_XRP',
                ledgerIndex: '800',
                destination: 'rDest',
                destinationTag: 114729,
                meta: ['delivered_amount' => '827440'],
            ),
        ]);

        self::assertSame('HASH_REAL_XRP', $service->findTransactionFor($this->xrpIntent())?->hash);
        self::assertSame('warning', $logger->records()[0]['level']);
    }

    public function testFindTransactionForSkipsATransactionThatDeliveredNothing(): void
    {
        [, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            // An EscrowCreate carries a Destination and lands in the same table.
            $this->hydrated(hash: 'HASH_ESCROW', ledgerIndex: '900', destination: 'rDest', destinationTag: 114729),
            $this->hydrated(
                hash: 'HASH_REAL_XRP',
                ledgerIndex: '800',
                destination: 'rDest',
                destinationTag: 114729,
                meta: ['delivered_amount' => '827440'],
            ),
        ]);

        self::assertSame('HASH_REAL_XRP', $service->findTransactionFor($this->xrpIntent())?->hash);
    }

    /* ---- findFulfillmentFor(): payments in the quoted asset add up ---- */

    public function testFindFulfillmentForAddsUpTwoNativePartialPayments(): void
    {
        [, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            $this->xrpPayment('HASH_FIRST_0_3', ledgerIndex: '800', drops: '300000'),
            $this->xrpPayment('HASH_SECOND_0_7', ledgerIndex: '900', drops: '700000'),
        ]);

        $fulfillment = $service->findFulfillmentFor($this->xrpIntent(1.0));

        self::assertNotNull($fulfillment);
        self::assertSame(1.0, $fulfillment->amountPaid);
        self::assertSame(2, $fulfillment->count());
        self::assertSame('HASH_SECOND_0_7', $fulfillment->hash(), 'the newest contributing transaction');

        $fulfilled = $fulfillment->applyTo($this->xrpIntent(1.0));
        self::assertSame('HASH_SECOND_0_7', $fulfilled->hash);
        self::assertSame(PaymentStatus::SETTLED, PaymentStatus::fromIntent($fulfilled, new SettlementPolicy())->state());
    }

    /**
     * The loop the payment page used to send customers into: "0.3 received,
     * send 0.7" — they send 0.7 — "0.7 received, send 0.3". With one
     * transaction judged at a time the order never settled. A top-up of the
     * shortfall has to settle, or the instruction on the page is a lie.
     */
    public function testAToppedUpShortfallSettlesInsteadOfLooping(): void
    {
        [, $repository, $service] = $this->makeService();
        $policy = new SettlementPolicy();
        $intent = $this->xrpIntent(1.0);

        $repository->saveTransactions([$this->xrpPayment('HASH_0_3', ledgerIndex: '800', drops: '300000')]);

        $afterFirst = $service->findFulfillmentFor($intent)?->applyTo($intent);
        $status = PaymentStatus::fromIntent($afterFirst, $policy);
        self::assertSame(PaymentStatus::PARTIAL, $status->state());
        self::assertSame(0.7, $status->toArray()['shortfall']);

        // The customer follows the instruction and sends exactly the shortfall.
        $repository->saveTransactions([$this->xrpPayment('HASH_0_7', ledgerIndex: '900', drops: '700000')]);

        $afterTopUp = $service->findFulfillmentFor($intent)?->applyTo($intent);
        self::assertSame(PaymentStatus::SETTLED, PaymentStatus::fromIntent($afterTopUp, $policy)->state());
        self::assertSame('1', $afterTopUp?->amountPaidValue());
    }

    public function testFindFulfillmentForSumsOnlyTheQuotedIssuedCurrencyAndLogsTheForeignOne(): void
    {
        [, $repository, $service, $logger] = $this->makeService();

        $repository->saveTransactions([
            $this->issuedPayment('HASH_RLUSD_4', ledgerIndex: '700', value: '4.00'),
            $this->issuedPayment('HASH_RLUSD_5', ledgerIndex: '800', value: '5.00'),
            // Newest of all, same currency code, another issuer: not this order's money.
            $this->issuedPayment('HASH_IMPOSTOR', ledgerIndex: '900', value: '10.00', issuer: 'rImpostorIssuerAddress'),
        ]);

        $fulfillment = $service->findFulfillmentFor($this->rlusdIntent('10.00'));

        self::assertNotNull($fulfillment);
        self::assertSame(['currency' => self::RLUSD_CURRENCY, 'value' => '9', 'issuer' => self::RLUSD_ISSUER], $fulfillment->amountPaid);
        self::assertSame(2, $fulfillment->count());
        self::assertSame('HASH_RLUSD_5', $fulfillment->hash(), 'the newest *contributing* one, not the newest on the tag');

        $ignored = array_filter($logger->records(), static fn (array $r): bool => str_contains($r['message'], 'another asset on this tag ignored'));
        self::assertCount(1, $ignored);
        self::assertSame('HASH_IMPOSTOR', array_values($ignored)[0]['context']['hash']);
    }

    /**
     * Nothing in the quoted asset, but a payment in another one: that is
     * the fulfillment on its own, so the page can say "wrong token" with
     * the delivered amount — the same outcome findTransactionFor() gave.
     */
    public function testAPaymentInAnotherAssetAloneIsTheFulfillmentSoWrongAssetStaysReachable(): void
    {
        [, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            $this->issuedPayment('HASH_IMPOSTOR', ledgerIndex: '900', value: '10.00', issuer: 'rImpostorIssuerAddress'),
        ]);

        $intent = $this->rlusdIntent('10.00');
        $fulfillment = $service->findFulfillmentFor($intent);

        self::assertNotNull($fulfillment);
        self::assertSame(1, $fulfillment->count());
        self::assertSame('rImpostorIssuerAddress', $fulfillment->amountPaid['issuer'], 'the delivered asset, unchanged');

        $status = PaymentStatus::fromIntent($fulfillment->applyTo($intent), new SettlementPolicy());
        self::assertSame(PaymentStatus::WRONG_ASSET, $status->state());
        self::assertSame('10', $status->toArray()['shortfall']['value']);
    }

    public function testOnceTheQuotedAssetArrivesOnlyItCountsEvenIfTheWrongOneCameFirst(): void
    {
        [, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            $this->issuedPayment('HASH_IMPOSTOR', ledgerIndex: '700', value: '10.00', issuer: 'rImpostorIssuerAddress'),
            $this->issuedPayment('HASH_RLUSD_3', ledgerIndex: '800', value: '3.00'),
        ]);

        $intent = $this->rlusdIntent('10.00');
        $fulfilled = $service->findFulfillmentFor($intent)?->applyTo($intent);
        $status = PaymentStatus::fromIntent($fulfilled, new SettlementPolicy());

        self::assertSame(PaymentStatus::PARTIAL, $status->state());
        self::assertSame('3', $status->toArray()['amount_paid']['value']);
        self::assertSame('7', $status->toArray()['shortfall']['value']);
    }

    /**
     * 0.1 + 0.2 as floats is 0.30000000000000004; amountPaidValue() and
     * shortfall() would carry that noise through to the page.
     */
    public function testNativeAmountsAreSummedExactly(): void
    {
        [, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            $this->xrpPayment('HASH_0_1', ledgerIndex: '800', drops: '100000'),
            $this->xrpPayment('HASH_0_2', ledgerIndex: '900', drops: '200000'),
        ]);

        $intent = $this->xrpIntent(1.0);
        $fulfilled = $service->findFulfillmentFor($intent)?->applyTo($intent);

        self::assertSame(0.3, $fulfilled?->amountPaid);
        self::assertSame('0.3', $fulfilled?->amountPaidValue());
    }

    public function testIssuedAmountsAreSummedAsPlainDecimals(): void
    {
        [, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            $this->issuedPayment('HASH_A', ledgerIndex: '800', value: '0.10'),
            $this->issuedPayment('HASH_B', ledgerIndex: '900', value: '0.2'),
        ]);

        self::assertSame('0.3', $service->findFulfillmentFor($this->rlusdIntent('1.00'))?->amountPaid['value']);
    }

    public function testFindFulfillmentForSkipsNoisePutsTheOtherClassAsideAndSumsTheRest(): void
    {
        [, $repository, $service, $logger] = $this->makeService();

        $repository->saveTransactions([
            $this->xrpPayment('HASH_0_3', ledgerIndex: '600', drops: '300000'),
            $this->hydrated(hash: 'HASH_ESCROW', ledgerIndex: '700', destination: 'rDest', destinationTag: 114729),
            $this->hydrated(hash: 'HASH_UNAVAILABLE', ledgerIndex: '800', destination: 'rDest', destinationTag: 114729, meta: ['delivered_amount' => 'unavailable']),
            $this->issuedPayment('HASH_OTHER_CLASS', ledgerIndex: '850', value: '10.00'),
            $this->xrpPayment('HASH_0_7', ledgerIndex: '900', drops: '700000'),
        ]);

        $fulfillment = $service->findFulfillmentFor($this->xrpIntent(1.0));

        self::assertSame(1.0, $fulfillment?->amountPaid);
        self::assertSame(['HASH_0_7', 'HASH_0_3'], array_map(static fn (XrplTransaction $t): string => $t->hash, $fulfillment->transactions));
        // Newest first: unavailable (800), escrow (700); then the sum, then the
        // token put aside because payments in the quoted asset exist.
        self::assertSame(['warning', 'debug', 'info', 'warning'], array_column($logger->records(), 'level'));
        self::assertSame('HASH_OTHER_CLASS', $logger->records()[3]['context']['hash']);
    }

    /**
     * The case that used to vanish: an XRP order paid with a token (or a
     * token order paid with XRP). The money is on the tag, the wallet said
     * success, and the page said "waiting" forever because the sync threw
     * the candidate away as the wrong class. It is a wrong-asset payment
     * like any other: nothing credited, the whole request still due.
     */
    public function testATokenAloneOnANativeQuoteIsTheFulfillmentSoWrongAssetIsReachableAcrossClasses(): void
    {
        [, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            $this->issuedPayment('HASH_RLUSD_FOR_XRP', ledgerIndex: '900', value: '0.80'),
        ]);

        $intent = $this->xrpIntent(0.80674);
        $fulfillment = $service->findFulfillmentFor($intent);

        self::assertNotNull($fulfillment);
        self::assertSame('HASH_RLUSD_FOR_XRP', $fulfillment->transactions[0]->hash);
        self::assertSame(self::RLUSD_ISSUER, $fulfillment->amountPaid['issuer'], 'the delivered asset, unchanged');

        $status = PaymentStatus::fromIntent($fulfillment->applyTo($intent), new SettlementPolicy());
        self::assertSame(PaymentStatus::WRONG_ASSET, $status->state());
        self::assertSame(0.80674, $status->toArray()['shortfall'], 'the whole request, in the requested shape');
        self::assertSame('0.80', $status->toArray()['amount_paid']['value']);
    }

    public function testXrpAloneOnATokenQuoteIsTheFulfillmentSoWrongAssetIsReachableAcrossClasses(): void
    {
        [, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            $this->xrpPayment('HASH_XRP_FOR_RLUSD', ledgerIndex: '900', drops: '10000000'),
        ]);

        $intent = $this->rlusdIntent('10.00');
        $fulfillment = $service->findFulfillmentFor($intent);

        self::assertNotNull($fulfillment);
        self::assertSame(10.0, $fulfillment->amountPaid);

        $status = PaymentStatus::fromIntent($fulfillment->applyTo($intent), new SettlementPolicy());
        self::assertSame(PaymentStatus::WRONG_ASSET, $status->state());
        self::assertSame('10', $status->toArray()['shortfall']['value']);
        self::assertSame(self::RLUSD_ISSUER, $status->toArray()['shortfall']['issuer']);
        self::assertSame(10.0, $status->toArray()['amount_paid']);
    }

    public function testOnceTheQuotedClassArrivesOnlyItCountsEvenIfTheOtherClassCameFirst(): void
    {
        [, $repository, $service] = $this->makeService();

        $repository->saveTransactions([
            $this->issuedPayment('HASH_RLUSD_FIRST', ledgerIndex: '800', value: '0.80'),
            $this->xrpPayment('HASH_XRP_LATER', ledgerIndex: '900', drops: '806740'),
        ]);

        $intent = $this->xrpIntent(0.80674);
        $fulfilled = $service->findFulfillmentFor($intent)?->applyTo($intent);

        self::assertSame('HASH_XRP_LATER', $fulfilled?->hash);
        self::assertTrue((new SettlementPolicy())->isSettled($fulfilled));
    }

    /**
     * The same key pair is an account on both networks and the tag counter
     * is per account. A merchant who moves from testnet to mainnet keeps
     * account and tag on a refreshed quote, so without this rule the test
     * payment would settle the real order — or, in another asset, show as
     * wrong_asset. It is neither: it does not exist on this network.
     */
    public function testAPaymentFromAnotherNetworkNeverSettlesOrCountsAtAll(): void
    {
        [, $repository, $service, $logger] = $this->makeService();

        $repository->saveTransactions([
            $this->hydrated(hash: 'HASH_TESTNET_XRP', ledgerIndex: '900', destination: 'rDest', destinationTag: 114729, meta: ['delivered_amount' => '827440'], network: 'testnet'),
            $this->hydrated(hash: 'HASH_TESTNET_RLUSD', ledgerIndex: '901', destination: 'rDest', destinationTag: 114729, meta: ['delivered_amount' => ['currency' => self::RLUSD_CURRENCY, 'value' => '0.80', 'issuer' => self::RLUSD_ISSUER]], network: 'testnet'),
        ]);

        $mainnetIntent = PaymentIntent::fromArray(array_replace($this->xrpIntent()->toArray(), ['network' => 'mainnet']));

        self::assertNull($service->findFulfillmentFor($mainnetIntent));
        self::assertNull($service->findTransactionFor($mainnetIntent));
        self::assertSame(PaymentStatus::WAITING, PaymentStatus::fromIntent($mainnetIntent, new SettlementPolicy())->state());

        $skipped = array_filter($logger->records(), static fn (array $r): bool => str_contains($r['message'], 'another network'));
        self::assertCount(4, $skipped, 'both transactions, in both lookups');

        self::assertNotNull($service->findFulfillmentFor($this->xrpIntent()), 'on its own network the same payment settles');
    }

    public function testFindFulfillmentForReturnsNullWithoutCandidates(): void
    {
        [, , $service] = $this->makeService();

        self::assertNull($service->findFulfillmentFor($this->xrpIntent()));
    }

    /**
     * Settlement vectors B-014, B-016 and B-020: native payments add up to the exact sum whatever
     * php.ini's precision is. A cast lost a drop of 123456789.123456 at the default 14, and at 17
     * left 832.86877 short by 0.00000000000011, so an exact split never settled at tolerance 0.
     */
    #[DataProvider('precisions')]
    public function testNativePaymentsAddUpExactlyUnderEveryPrecision(string $precision): void
    {
        $cases = [
            'B-014' => [123456789.123456, ['100000000000001', '23456789123455'], '123456789.123456'],
            'B-016' => [1.0, ['100000', '200000'], '0.3'],
            'B-020' => [832.86877, ['787846415', '45022355'], '832.86877'],
        ];

        foreach ($cases as $case => [$requested, $drops, $sum]) {
            [, $repository, $service] = $this->makeService();
            $repository->saveTransactions(array_map(
                fn (int $i): XrplTransaction => $this->xrpPayment("HASH_{$i}", ledgerIndex: (string) (800 + $i), drops: $drops[$i]),
                array_keys($drops),
            ));
            $intent = $this->xrpIntent($requested);

            [$paid, $settled] = self::atPrecision($precision, static function () use ($service, $intent): array {
                $fulfilled = $service->findFulfillmentFor($intent)?->applyTo($intent);

                return [$fulfilled?->amountPaidValue(), $fulfilled !== null && (new SettlementPolicy('0'))->isSettled($fulfilled)];
            });

            self::assertSame($sum, $paid, $case);
            self::assertSame($case !== 'B-016', $settled, $case);
        }
    }

    /**
     * Settlement vector B-015 and its cases: a transaction that delivered zero is no payment — not
     * in the quoted asset, not in another one. The order goes on waiting and can expire.
     */
    public function testATransactionThatDeliveredZeroIsNoPayment(): void
    {
        $zeros = [
            'native zero on a native quote' => [$this->xrpIntent(2.0), $this->xrpPayment('HASH_ZERO', ledgerIndex: '900', drops: '0')],
            'quoted token zero' => [$this->rlusdIntent('2.00'), $this->issuedPayment('HASH_ZERO', ledgerIndex: '900', value: '0')],
            'quoted token zero with a scale' => [$this->rlusdIntent('2.00'), $this->issuedPayment('HASH_ZERO', ledgerIndex: '900', value: '0.00')],
            'token zero from another issuer' => [$this->rlusdIntent('2.00'), $this->issuedPayment('HASH_ZERO', ledgerIndex: '900', value: '0', issuer: 'rImpostorIssuerAddress')],
            'native zero on a token quote' => [$this->rlusdIntent('2.00'), $this->xrpPayment('HASH_ZERO', ledgerIndex: '900', drops: '0')],
            'token zero on a native quote' => [$this->xrpIntent(2.0), $this->issuedPayment('HASH_ZERO', ledgerIndex: '900', value: '0')],
        ];

        foreach ($zeros as $case => [$intent, $zero]) {
            [, $repository, $service, $logger] = $this->makeService();
            $repository->saveTransactions([$zero]);

            self::assertNull($service->findFulfillmentFor($intent), $case);
            self::assertSame(PaymentStatus::WAITING, PaymentStatus::fromIntent($intent, new SettlementPolicy())->state(), $case);

            $skipped = array_filter($logger->records(), static fn (array $r): bool => str_contains($r['message'], 'delivered zero'));
            self::assertCount(1, $skipped, $case);
        }
    }

    /**
     * A zero in the quoted asset does not hide a payment in another asset: with nothing above zero
     * in the quoted asset, the foreign payment is the fulfillment and the order is wrong_asset.
     */
    public function testAQuotedZeroDoesNotHideAPaymentInAnotherAsset(): void
    {
        [, $repository, $service] = $this->makeService();
        $repository->saveTransactions([
            $this->xrpPayment('HASH_XRP', ledgerIndex: '800', drops: '1000000'),
            $this->issuedPayment('HASH_RLUSD_ZERO', ledgerIndex: '900', value: '0'),
        ]);
        $intent = $this->rlusdIntent('2.00');

        $fulfillment = $service->findFulfillmentFor($intent);

        self::assertSame('HASH_XRP', $fulfillment?->hash());
        self::assertSame(PaymentStatus::WRONG_ASSET, PaymentStatus::fromIntent($fulfillment->applyTo($intent), new SettlementPolicy())->state());
    }

    /**
     * When the newest foreign transaction delivered zero, the newest one that delivered something
     * is the wrong-asset fulfillment.
     */
    public function testAForeignZeroIsNotTheNewestForeignPayment(): void
    {
        [, $repository, $service] = $this->makeService();
        $repository->saveTransactions([
            $this->issuedPayment('HASH_RLUSD_3', ledgerIndex: '800', value: '3'),
            $this->issuedPayment('HASH_RLUSD_ZERO', ledgerIndex: '900', value: '0'),
        ]);

        self::assertSame('HASH_RLUSD_3', $service->findFulfillmentFor($this->xrpIntent(2.0))?->hash());
    }

    /**
     * A zero next to real payments in the quoted asset changes nothing: the sum stays, and the
     * zero is not the newest *contributing* transaction even when it is the newest on the tag.
     */
    public function testAZeroNextToPaymentsInTheQuotedAssetDoesNotContribute(): void
    {
        [, $repository, $service] = $this->makeService();
        $repository->saveTransactions([
            $this->xrpPayment('HASH_1', ledgerIndex: '800', drops: '1000000'),
            $this->xrpPayment('HASH_ZERO', ledgerIndex: '900', drops: '0'),
        ]);

        $fulfillment = $service->findFulfillmentFor($this->xrpIntent(2.0));

        self::assertSame(1, $fulfillment?->count());
        self::assertSame('HASH_1', $fulfillment?->hash());
        self::assertSame(1.0, $fulfillment?->amountPaid);
    }

    /**
     * Reading a value to tell a zero must not turn an unreadable candidate into an abort: a token
     * value that is no number is skipped like 'unavailable', and the real payment still counts.
     */
    public function testAnUnreadableTokenValueIsSkippedNotAReasonToAbort(): void
    {
        [, $repository, $service, $logger] = $this->makeService();
        $repository->saveTransactions([
            $this->xrpPayment('HASH_XRP', ledgerIndex: '800', drops: '2000000'),
            $this->issuedPayment('HASH_GARBAGE', ledgerIndex: '900', value: 'not-a-number'),
        ]);

        self::assertSame('HASH_XRP', $service->findFulfillmentFor($this->xrpIntent(2.0))?->hash());
        self::assertSame('HASH_XRP', $service->findFulfillmentFor($this->rlusdIntent('2.00'))?->hash(), 'the garbage is skipped; the XRP is the wrong-asset fulfillment');

        $skipped = array_filter($logger->records(), static fn (array $r): bool => str_contains($r['message'], 'unreadable delivered amount'));
        self::assertCount(2, $skipped);
    }

    /**
     * The other shapes of an unreadable amount: drops the decoder refuses, drops too many for a
     * float, and a token amount without an issuer. Each one is skipped, and the real payment on
     * the tag still counts, for the quoted asset and as the wrong-asset fulfillment.
     */
    public function testEveryUnreadableShapeIsSkippedNotAReasonToAbort(): void
    {
        $unreadable = [
            'drops in exponent notation' => '1e309',
            'drops too many for a float' => str_repeat('9', 320),
            'a token amount without an issuer' => ['currency' => self::RLUSD_CURRENCY, 'value' => '5'],
        ];

        foreach ($unreadable as $shape => $delivered) {
            [, $repository, $service, $logger] = $this->makeService();
            $repository->saveTransactions([
                $this->xrpPayment('HASH_XRP', ledgerIndex: '800', drops: '2000000'),
                $this->hydrated(hash: 'HASH_GARBAGE', ledgerIndex: '900', destination: 'rDest', destinationTag: 114729, meta: ['delivered_amount' => $delivered]),
            ]);

            self::assertSame('HASH_XRP', $service->findFulfillmentFor($this->xrpIntent(2.0))?->hash(), $shape);
            self::assertSame('HASH_XRP', $service->findFulfillmentFor($this->rlusdIntent('2.00'))?->hash(), $shape);

            $skipped = array_filter($logger->records(), static fn (array $r): bool => str_contains($r['message'], 'unreadable delivered amount'));
            self::assertCount(2, $skipped, $shape);
        }
    }

    /**
     * The deprecated single-candidate lookup keeps its old behaviour until it is removed, zero
     * included: INVARIANTS.md promises adapters on it no change.
     */
    public function testTheDeprecatedLookupStillThrowsOnAnAmountTheDecoderRefuses(): void
    {
        [, $repository, $service] = $this->makeService();
        $repository->saveTransactions([
            $this->xrpPayment('HASH_XRP', ledgerIndex: '800', drops: '2000000'),
            $this->hydrated(hash: 'HASH_GARBAGE', ledgerIndex: '900', destination: 'rDest', destinationTag: 114729, meta: ['delivered_amount' => '1e309']),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $service->findTransactionFor($this->xrpIntent(2.0));
    }

    public function testTheDeprecatedLookupStillReturnsAZeroCandidate(): void
    {
        [, $repository, $service] = $this->makeService();
        $repository->saveTransactions([$this->xrpPayment('HASH_ZERO', ledgerIndex: '900', drops: '0')]);

        self::assertSame('HASH_ZERO', $service->findTransactionFor($this->xrpIntent(2.0))?->hash);
    }

    private function xrpPayment(string $hash, string $ledgerIndex, string $drops): XrplTransaction
    {
        return $this->hydrated(
            hash: $hash,
            ledgerIndex: $ledgerIndex,
            destination: 'rDest',
            destinationTag: 114729,
            meta: ['delivered_amount' => $drops],
        );
    }

    private function issuedPayment(string $hash, string $ledgerIndex, string $value, string $issuer = self::RLUSD_ISSUER): XrplTransaction
    {
        return $this->hydrated(
            hash: $hash,
            ledgerIndex: $ledgerIndex,
            destination: 'rDest',
            destinationTag: 114729,
            meta: ['delivered_amount' => ['currency' => self::RLUSD_CURRENCY, 'value' => $value, 'issuer' => $issuer]],
        );
    }

    /**
     * @return array{0: FakeHttpClient, 1: InMemoryXrplTransactionRepository, 2: SyncService, 3: RecordingLogger}
     */
    private function makeService(?InMemoryCache $cache = null, string $chain = 'XRPL'): array
    {
        $client = new FakeHttpClient();
        $repository = new InMemoryXrplTransactionRepository();
        $logger = new RecordingLogger();
        $service = new SyncService(
            new XrplClient($client, new HttpFactory(), new HttpFactory()),
            $repository,
            $logger,
            $cache,
            $chain,
        );

        return [$client, $repository, $service, $logger];
    }

    /**
     * @return list<array<string, mixed>> the account_tx parameters of every request sent
     */
    private static function sentParams(FakeHttpClient $client): array
    {
        return array_map(
            static fn ($request): array => json_decode((string) $request->getBody(), true)['params'][0],
            $client->sentRequests(),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $transactions
     */
    private function accountTxResponse(array $transactions, string|null $marker = null): Response
    {
        return new Response(200, [], json_encode([
            'result' => [
                'status' => 'success',
                'transactions' => $transactions,
                'marker' => $marker,
            ],
        ]));
    }

    private function accountTxErrorResponse(string $error): Response
    {
        return new Response(200, [], json_encode([
            'result' => [
                'status' => 'error',
                'error' => $error,
            ],
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function rawTx(string $hash, string $account, string $destination, ?int $destinationTag = null, int $ledgerIndex = 100): array
    {
        return [
            'tx' => array_filter([
                'ledger_index' => $ledgerIndex,
                'hash' => $hash,
                'ctid' => 'C000006400000001',
                'Account' => $account,
                'Destination' => $destination,
                'DestinationTag' => $destinationTag,
                'date' => 800000000,
            ], static fn ($value) => $value !== null),
            'meta' => [],
        ];
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function hydrated(
        string $hash,
        string $ledgerIndex,
        string $destination = self::OWN_ADDRESS,
        ?int $destinationTag = null,
        array $meta = [],
        string $network = 'testnet',
    ): XrplTransaction {
        return new XrplTransaction(
            network: $network,
            ledgerIndex: $ledgerIndex,
            hash: $hash,
            ctid: 'C000006400000001',
            account: 'rSender',
            destination: $destination,
            destinationTag: $destinationTag,
            date: 800000000,
            meta: $meta,
            tx: [],
        );
    }

    private function xrpIntent(float $requested = 0.82744): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xrp-payment',
            chain: 'XRPL',
            network: 'testnet',
            baseAsset: 'XRP',
            quoteCurrency: 'EUR',
            pairing: 'XRP/EUR',
            exchangeRate: 2.0,
            amountRequested: $requested,
            destinationAccount: 'rDest',
            destinationTag: 114729,
        );
    }

    private function rlusdIntent(string $requested = '10.00'): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'rlusd-payment',
            chain: 'XRPL',
            network: 'testnet',
            baseAsset: 'RLUSD',
            quoteCurrency: 'USD',
            pairing: 'RLUSD/USD',
            exchangeRate: 1.0,
            amountRequested: [
                'currency' => self::RLUSD_CURRENCY,
                'value' => $requested,
                'issuer' => self::RLUSD_ISSUER,
            ],
            destinationAccount: 'rDest',
            destinationTag: 114729,
        );
    }
}
