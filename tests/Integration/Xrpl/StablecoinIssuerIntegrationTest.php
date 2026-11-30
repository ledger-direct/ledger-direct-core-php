<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Tests\Integration\Xrpl;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Hardcastle\LedgerDirect\Core\Xrpl\StablecoinRegistry;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Against the live XRPL testnet, opt-in like the other integration tests (README, "Running
 * tests"). Checks that every testnet issuer in the registry issues: the account exists and has
 * DefaultRipple, which only the holder of the address's key can switch on and every issuer of a
 * registry stablecoin sets. After a testnet reset a deleted issuer address becomes an account
 * again as soon as anybody sends it the reserve; that alone is not the issuer back.
 */
final class StablecoinIssuerIntegrationTest extends TestCase
{
    private const LSF_DEFAULT_RIPPLE = 0x00800000;

    /**
     * @return iterable<string, array{string}>
     */
    public static function issuerPerStablecoin(): iterable
    {
        $registry = new StablecoinRegistry();
        yield 'RLUSD' => [$registry->getRLUSDAmount('testnet', '1')['issuer']];
        yield 'USDC' => [$registry->getUSDCAmount('testnet', '1')['issuer']];
    }

    #[DataProvider('issuerPerStablecoin')]
    public function testTheRegistrysTestnetIssuerIssues(string $issuer): void
    {
        $client = new XrplClient(new Client(['timeout' => 15]), new HttpFactory(), new HttpFactory());

        $account = $client->accountInfo($issuer, 'testnet');

        self::assertNotNull($account, "{$issuer} is not on the testnet: after a reset, has the issuer come back, and under which address?");
        self::assertNotSame(
            0,
            ((int) ($account['Flags'] ?? 0)) & self::LSF_DEFAULT_RIPPLE,
            "{$issuer} is an account on the testnet but does not issue (no DefaultRipple): after a reset, has the issuer come back under another address?",
        );
    }
}
