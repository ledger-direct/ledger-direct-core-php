<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Payment;

use Brick\Math\BigDecimal;
use InvalidArgumentException;

/**
 * The decimal a float stands for: the shortest decimal that reads back as exactly the same float.
 *
 * Schema v1 keeps a native amount as a float (INVARIANTS.md, "PaymentIntent"), and every exact
 * comparison or sum has to turn it into a decimal first. A cast does that with as many significant
 * digits as the `precision` setting of php.ini allows: 14 by default, so 123456789.123455 XRP
 * reads as 123456789.12346, while at 17 an ordinary 149.024128 reads as 149.02412799999999. The
 * verdict on a payment would then depend on the server's configuration. This reads the same
 * decimal under every setting and every locale.
 *
 * Nothing is rounded to a chain's resolution here. A float that is no amount at that resolution
 * (0.1 + 0.2 is 0.30000000000000004) stays what it is, so XrplAmount::xrpToDrops() can still
 * refuse it instead of rounding it away.
 *
 * @internal shared by the core's amount handling; not part of the public API
 */
final class FloatDecimal
{
    private function __construct()
    {
    }

    public static function of(float $value): BigDecimal
    {
        if (!is_finite($value)) {
            throw new InvalidArgumentException('An amount must be a finite number.');
        }

        // %h is %g without the locale: under de_DE, %g writes "1,5".
        for ($digits = 1; $digits < 17; $digits++) {
            $text = sprintf("%.{$digits}h", $value);

            if ((float) $text === $value) {
                return BigDecimal::of($text);
            }
        }

        // Seventeen significant digits always read back as the same double.
        return BigDecimal::of(sprintf('%.17h', $value));
    }
}
