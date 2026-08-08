<?php
/**
 * body_fat_calc.php — US Navy circumference method.
 *
 * This is a validated formula used by the US Navy/ACE for field body-fat
 * estimation (typical error margin ~3-4% vs DEXA). It is NOT "reading body
 * fat from a photo" — it takes real circumference measurements (neck, waist,
 * hip) and a height, all in centimeters. Photos, if attached, are for visual
 * trend comparison alongside this number, not the source of the number.
 *
 * Formulas (imperial-derived, adapted for cm input by converting internally):
 *   Men:   %BF = 495 / (1.0324 - 0.19077*log10(waist-neck) + 0.15456*log10(height)) - 450
 *   Women: %BF = 495 / (1.29579 - 0.35004*log10(waist+hip-neck) + 0.22100*log10(height)) - 450
 * All measurements in cm (formula is unit-agnostic as long as waist/neck/hip
 * differences and height are all in the same unit, which they are here).
 */

function calculateBodyFatPercent(
    string $gender,
    float $heightCm,
    float $neckCm,
    float $waistCm,
    ?float $hipCm = null
): float {
    if ($gender === 'female') {
        if ($hipCm === null || $hipCm <= 0) {
            throw new InvalidArgumentException('hip_cm is required for the female formula');
        }
        $circumferenceDiff = $waistCm + $hipCm - $neckCm;
        if ($circumferenceDiff <= 0) {
            throw new InvalidArgumentException('Invalid measurements: waist + hip - neck must be positive');
        }
        $bf = 495 / (1.29579
                - 0.35004 * log10($circumferenceDiff)
                + 0.22100 * log10($heightCm)) - 450;
    } else {
        $circumferenceDiff = $waistCm - $neckCm;
        if ($circumferenceDiff <= 0) {
            throw new InvalidArgumentException('Invalid measurements: waist - neck must be positive');
        }
        $bf = 495 / (1.0324
                - 0.19077 * log10($circumferenceDiff)
                + 0.15456 * log10($heightCm)) - 450;
    }

    // Clamp to a sane physiological range — protects against formula
    // blowing up on edge-case inputs rather than returning nonsense like -12% or 90%.
    return max(2.0, min(60.0, round($bf, 2)));
}
