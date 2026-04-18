<?php
declare(strict_types=1);

/**
 * Billing Catalog — Rate Lookup & Calculation Helpers.
 *
 * Provides the single source of truth for billing rates by reading from the
 * products_services catalog table. Falls back to legacy settings if no active
 * product is found, logging a deprecation warning.
 *
 * Loaded as a core module by api.php — available to database.php, arrears.php,
 * and calculations.php.
 */

// ═══════════════════════════════════════════════════════════════════════════
// DUES PRODUCT
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Fetch the active monthly dues product from the catalog.
 *
 * Returns the product row with keys: code, pricing_type, unit_amount, etc.
 * Falls back to legacy settings if no active dues product exists.
 *
 * @return array{code: string, pricing_type: string, unit_amount: string}
 * @throws \RuntimeException if no valid rate is available from either source
 */
function get_active_dues_product(PDO $pdo): array {
    $stmt = $pdo->prepare(
        "SELECT code, pricing_type, unit_amount
         FROM products_services
         WHERE category = 'dues'
           AND is_recurring = 1
           AND recurrence_interval = 'monthly'
           AND status = 'active'
         ORDER BY sort_order ASC
         LIMIT 1"
    );
    $stmt->execute();
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($product && bccomp((string)$product['unit_amount'], '0', 2) > 0) {
        $product['unit_amount'] = (string)$product['unit_amount'];
        return $product;
    }

    // No active product — this should not happen since MONTHLY_DUES is a protected product
    throw new \RuntimeException(
        'No active MONTHLY_DUES product with valid rate found in products_services. '
        . 'Please check the Products & Services catalog.'
    );
}

// ═══════════════════════════════════════════════════════════════════════════
// MEMBERSHIP FEE PRODUCT
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Fetch the active membership fee product from the catalog.
 *
 * Fallback chain:
 *   1. MEMBERSHIP_FEE product in catalog (pricing_type = per_sqm)
 *   2. membership_fee_per_sqm setting
 *   3. 4 × active dues product unit_amount
 *
 * @return array{code: string, pricing_type: string, unit_amount: string}
 */
function get_active_membership_product(PDO $pdo): array {
    $stmt = $pdo->prepare(
        "SELECT code, pricing_type, unit_amount
         FROM products_services
         WHERE code = 'MEMBERSHIP_FEE'
           AND status = 'active'
         LIMIT 1"
    );
    $stmt->execute();
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($product && bccomp((string)$product['unit_amount'], '0', 2) > 0) {
        $product['unit_amount'] = (string)$product['unit_amount'];
        return $product;
    }

    // No active product — this should not happen since MEMBERSHIP_FEE is a protected product
    throw new \RuntimeException(
        'No active MEMBERSHIP_FEE product with valid rate found in products_services. '
        . 'Please check the Products & Services catalog.'
    );
}

// ═══════════════════════════════════════════════════════════════════════════
// BOND NON-REFUNDABLE FEES
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Fetch the non-refundable processing fee for a construction bond type.
 *
 * @param string $bond_type  'interior' or 'exterior'
 * @return string  Decimal amount as string (e.g. '1000.00')
 */
function get_bond_nr_fee(PDO $pdo, string $bond_type): string {
    $allowed = ['interior' => 'BOND_NR_INTERIOR', 'exterior' => 'BOND_NR_EXTERIOR'];
    $code    = $allowed[$bond_type] ?? null;

    if ($code === null) {
        throw new \InvalidArgumentException("Invalid bond type: {$bond_type}. Must be 'interior' or 'exterior'.");
    }

    $stmt = $pdo->prepare(
        "SELECT unit_amount FROM products_services WHERE code = ? AND status = 'active' LIMIT 1"
    );
    $stmt->execute([$code]);
    $amount = $stmt->fetchColumn();

    if ($amount !== false && bccomp((string)$amount, '0', 2) > 0) {
        return (string)$amount;
    }

    // Bond NR fees are optional — not all HOAs charge them
    return '0.00';
}

// ═══════════════════════════════════════════════════════════════════════════
// CALCULATION HELPER
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Calculate the dues amount for a property based on the product pricing type.
 *
 * Pure function — no DB access, fully deterministic.
 *
 * @param string $pricing_type  'per_sqm' or 'fixed'
 * @param string $unit_amount   Rate or fixed amount (decimal string)
 * @param string $lot_area      Property lot area in sqm (decimal string)
 * @return string  Calculated amount as decimal string with 2 decimal places
 */
function calculate_dues_amount(string $pricing_type, string $unit_amount, string $lot_area): string {
    if ($pricing_type === 'fixed') {
        return bcadd($unit_amount, '0', 2);
    }
    // per_sqm: unit_amount × lot_area
    return bcmul($lot_area, $unit_amount, 2);
}
