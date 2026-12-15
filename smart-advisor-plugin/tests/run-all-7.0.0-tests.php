<?php
/**
 * Unified Test Runner for Smart Advisor 7.0.1 (Phases 1 - 11).
 *
 * Usage on any PHP 7.4+ host:
 *   php tests/run-all-7.0.0-tests.php
 */

$suites = [
    'Phase 1 (Outbox & Agent Store)'               => __DIR__ . '/test-7.0.0-phase1-outbox-and-store.php',
    'Phase 2 (Webhook, Cards & Hybrid Mode)'       => __DIR__ . '/test-7.0.0-phase2-webhook-cards-hybrid.php',
    'Phase 3 (Hybrid Agent Core)'                  => __DIR__ . '/test-7.0.0-phase3-agent-core.php',
    'Phase 4 (Commerce Tools & Guards)'            => __DIR__ . '/test-7.0.0-phase4-commerce-tools.php',
    'Phase 5 (Dashboard, Retry & Simulator)'       => __DIR__ . '/test-7.0.0-phase5-dashboard-and-retry.php',
    'Phase 6 (Audit Regressions & Arabic NLU)'     => __DIR__ . '/test-7.0.0-phase6-audit-regressions.php',
    'Phase 7 (Meta Settings, AES-256-GCM & Env)'   => __DIR__ . '/test-7.0.0-phase7-meta-settings-crypto.php',
    'Phase 8 (Intent-First Hybrid Search & Cards)' => __DIR__ . '/test-7.0.0-phase8-intent-hybrid-search.php',
    'Phase 9 (Live Log Regressions & One-Time Handoff)' => __DIR__ . '/test-7.0.0-phase9-log-and-handoff.php',
    'Phase 10 (Webhook Raw Challenge & Verify Token)' => __DIR__ . '/test-7.0.0-phase10-webhook-verify-token.php',
    'Phase 11 (AI Provider Fallback & Circuit Hygiene)' => __DIR__ . '/test-7.0.0-phase11-provider-fallback.php',
    'Phase 12 (Coexistence, SecretVault & Embedded Signup)' => __DIR__ . '/test-7.0.0-phase12-coexistence-embedded-signup.php',
    'Phase 13 (Custom Instructions 7.0.2)' => __DIR__ . '/test-7.0.2-custom-instructions.php',
    'Phase 14 (Message Pre-Filter 7.0.2)' => __DIR__ . '/test-7.0.2-message-prefilter.php',
    'Phase 15 (Unified Card Display Template 7.0.3)' => __DIR__ . '/test-7.0.3-unified-card-template.php',
    'Phase 16 (Admin Reorg, Category Templates & Rules 7.0.4)' => __DIR__ . '/test-7.0.4-admin-reorg-and-rules.php',
];

$php_bin = defined( 'PHP_BINARY' ) && PHP_BINARY ? PHP_BINARY : 'php';
$failed  = 0;

foreach ( $suites as $label => $file ) {
    echo "============================================================\n";
    echo "Running {$label}...\n";
    if ( ! is_readable( $file ) ) {
        fwrite( STDERR, "MISSING TEST FILE: {$file}\n" );
        $failed++;
        continue;
    }
    $cmd  = escapeshellarg( $php_bin ) . ' ' . escapeshellarg( $file );
    $out  = [];
    $code = 0;
    exec( $cmd . ' 2>&1', $out, $code );
    echo implode( "\n", $out ) . "\n";
    if ( 0 !== $code ) {
        fwrite( STDERR, "FAILED ({$label}) with exit code {$code}\n" );
        $failed++;
    }
}

echo "============================================================\n";
if ( $failed > 0 ) {
    fwrite( STDERR, "SUMMARY: {$failed} suite(s) failed.\n" );
    exit( 1 );
}
echo 'SUMMARY: ALL ' . count( $suites ) . " SMART ADVISOR TEST SUITES PASSED!\n";
exit( 0 );
