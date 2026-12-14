<?php

namespace App\Modules\Products\Application;

/** Pure calculations for design references. Inputs and outputs are not physical measurements. */
final class ProductDesignCalculations
{
    /** Convert a UI millimetre value to the register's centimetre unit. */
    public static function millimetresToCentimetres(?float $value): ?float
    {
        self::nonNegative($value);

        return $value === null ? null : $value / 10;
    }

    /** A missing axis is unknown, not zero. */
    public static function unitsPerCarton(?int $length, ?int $width, ?int $height): ?int
    {
        foreach ([$length, $width, $height] as $axis) {
            if ($axis !== null && $axis <= 0) {
                throw new \InvalidArgumentException('Layout axes must be positive integers.');
            }
        }
        if ($length === null || $width === null || $height === null) {
            return null;
        }
        $result = $length * $width * $height;
        if (! is_int($result)) {
            throw new \InvalidArgumentException('Layout quantity is too large.');
        }

        return $result;
    }

    public static function estimatedGrossKg(?float $contents, ?float $cartonAndAuxiliary): ?float
    {
        self::nonNegative($contents);
        self::nonNegative($cartonAndAuxiliary);

        return $contents === null || $cartonAndAuxiliary === null ? null : $contents + $cartonAndAuxiliary;
    }

    public static function cubicMetres(?float $lengthCm, ?float $widthCm, ?float $heightCm): ?float
    {
        foreach ([$lengthCm, $widthCm, $heightCm] as $dimension) {
            self::nonNegative($dimension);
        }
        if ($lengthCm === null || $widthCm === null || $heightCm === null) {
            return null;
        }

        return $lengthCm * $widthCm * $heightCm / 1_000_000;
    }

    private static function nonNegative(?float $value): void
    {
        if ($value !== null && (! is_finite($value) || $value < 0)) {
            throw new \InvalidArgumentException('Values must be finite and non-negative.');
        }
    }
}
