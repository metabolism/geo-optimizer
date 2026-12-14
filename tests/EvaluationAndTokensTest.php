<?php

declare(strict_types=1);

use GeoOptimizer\Helper;
use GeoOptimizer\Service\Evaluation;
use GeoOptimizer\Service\TokenTracker;

TestRunner::run('Evaluation::compute_score calcule le score sur 100 à partir des 7 critères', function (): void {
    $zero = Evaluation::compute_score([
        'has_summary'      => false,
        'has_faq'          => false,
        'has_discrepancy'  => true,
        'is_outdated'      => true,
        'needs_review'     => true,
        'has_seo_title'    => false,
        'has_seo_metadesc' => false,
    ]);
    TestRunner::assertSame(0.0, $zero);

    $full = Evaluation::compute_score([
        'has_summary'      => true,
        'has_faq'          => true,
        'has_discrepancy'  => false,
        'is_outdated'      => false,
        'needs_review'     => false,
        'has_seo_title'    => true,
        'has_seo_metadesc' => true,
    ]);
    TestRunner::assertSame(100, (int) round($full));
});

TestRunner::run('TokenTracker comptabilise les tokens et calcule les coûts par modèle', function (): void {
    WpTestStore::setSettings(['model' => 'eu.anthropic.claude-haiku-4-5']);

    TokenTracker::record(1_000_000, 500_000, 0, 'eu.anthropic.claude-haiku-4-5');
    $stats = TokenTracker::get_stats();

    TestRunner::assertSame(1_500_000, $stats['total_tokens']);
    TestRunner::assertSame('Claude Haiku', $stats['model_label']);
    // 1M * $1 + 0.5M * $5 = $3.50
    TestRunner::assertSame(3.5, $stats['estimated_cost_usd']);
    TestRunner::assertSame('1.50M', TokenTracker::format_compact(1_500_000));
    TestRunner::assertSame('14.2k', TokenTracker::format_compact(14_200));
});

TestRunner::run('Helper chiffre/déchiffre les secrets AES-256-CBC et réécrit prod_host', function (): void {
    $secret = 'AKIAIOSFODNN7EXAMPLE';
    $cipher = Helper::encrypt_secret($secret);

    TestRunner::assertTrue($cipher !== '' && $cipher !== $secret, 'Cipher must differ from plaintext');
    TestRunner::assertSame($secret, Helper::decrypt_secret($cipher));
    TestRunner::assertSame('', Helper::decrypt_secret('invalid-payload'));

    WpTestStore::setSettings(['prod_host' => 'https://www.prod-site.fr/']);
    TestRunner::assertSame(
        'https://www.prod-site.fr/qui-sommes-nous/',
        Helper::normalize_prod_url('https://example.com/qui-sommes-nous/')
    );
});
