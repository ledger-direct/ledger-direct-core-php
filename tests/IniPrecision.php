<?php

declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Core\Tests;

/**
 * Runs a check under a given php.ini `precision`, then restores it. The default is 14; 17 and -1
 * are both allowed settings a merchant's server may have. A verdict on a payment must not change
 * with any of them.
 */
trait IniPrecision
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function precisions(): array
    {
        return [
            'precision 14 (default)' => ['14'],
            'precision 17' => ['17'],
            'precision -1' => ['-1'],
        ];
    }

    /**
     * @template T
     * @param callable(): T $check
     * @return T
     */
    private static function atPrecision(string $precision, callable $check): mixed
    {
        $before = ini_get('precision');
        ini_set('precision', $precision);

        try {
            return $check();
        } finally {
            ini_set('precision', $before === false ? '14' : $before);
        }
    }
}
