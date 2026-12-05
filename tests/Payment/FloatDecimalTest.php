<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Tests\Payment;

use Brick\Math\BigDecimal;
use Hardcastle\LedgerDirect\Core\Payment\FloatDecimal;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Tests\IniPrecision;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class FloatDecimalTest extends TestCase
{
    use IniPrecision;

    /**
     * A cast reads 123456789.123455 as 123456789.12346 at the default precision and 149.024128 as
     * 149.02412799999999 at 17. The amounts are the ones the settlement vectors found.
     */
    #[DataProvider('precisions')]
    public function testReadsTheSameDecimalUnderEveryPrecision(string $precision): void
    {
        $cases = [
            '123456789.123455' => 123456789.123455,
            '149.024128' => 149.024128,
            '1.997' => 1.997,
            '0.000001' => 0.000001,
            '19.99' => 19.99,
            '3.2' => 3.2,
            '100' => 100.0,
            '1000000000000000000000' => 1.0E21,
            '0' => 0.0,
            // Not an amount at any chain's resolution, and kept as such rather than rounded.
            '0.30000000000000004' => 0.1 + 0.2,
        ];

        foreach ($cases as $expected => $value) {
            $read = self::atPrecision($precision, static fn (): string => PaymentIntent::plainDecimal(FloatDecimal::of($value)));

            self::assertSame((string) $expected, $read, "at precision {$precision}");
        }
    }

    /**
     * The reading is the shortest decimal that gives the float back — what PHP prints with
     * `serialize_precision = -1`. Pinned over random amounts and random doubles, from a seeded
     * generator of its own, so the shared one is left alone.
     */
    public function testAgreesWithTheShortestRoundTripRepresentation(): void
    {
        $before = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        $random = new Randomizer(new Mt19937(42));

        try {
            for ($i = 0; $i < 5000; $i++) {
                $drops = (float) $random->getInt(0, 1_000_000_000) * 1000 + $random->getInt(0, 999);
                $amount = $drops / 1_000_000;
                $bits = unpack('d', $random->getBytes(8))[1];

                foreach ([$amount, $bits] as $value) {
                    if (!is_finite($value)) {
                        continue;
                    }

                    $shortest = BigDecimal::of(var_export($value, true));

                    self::assertTrue(FloatDecimal::of($value)->isEqualTo($shortest), var_export($value, true));
                }
            }
        } finally {
            ini_set('serialize_precision', $before === false ? '-1' : $before);
        }
    }

    public function testIgnoresTheLocale(): void
    {
        $before = setlocale(LC_NUMERIC, '0');
        $german = setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE.utf8', 'de_DE', 'German');

        if ($german === false) {
            self::markTestSkipped('No German locale on this machine.');
        }

        try {
            self::assertSame('1,5', sprintf('%.2g', 1.5), 'the locale is in effect');
            self::assertSame('1.5', PaymentIntent::plainDecimal(FloatDecimal::of(1.5)));
        } finally {
            setlocale(LC_NUMERIC, $before === false ? 'C' : $before);
        }
    }

    public function testRefusesWhatIsNoNumber(): void
    {
        foreach ([INF, -INF, NAN] as $value) {
            try {
                FloatDecimal::of($value);
                self::fail('accepted ' . var_export($value, true));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
