<?php

declare(strict_types=1);

use GeoOptimizer\Generation;
use GeoOptimizer\Provider\TestProvider;
use GeoOptimizer\Service\Evaluation;

TestRunner::run('Generation: insère les blocs sur une page vierge et active needs_review', function (): void {
    $provider = new TestProvider();
    $provider->mainResponse = [
        'summary'         => ['Point clé <strong>2026</strong>'],
        'faq'             => [['question' => 'Combien de lignes ?', 'answer' => 'Plus de 100 lignes.']],
        'choices'         => 'Répartition synthèse vs FAQ.',
        'discrepancies'   => '',
        'seo_title'       => 'Titre SEO Test',
        'seo_description' => 'Meta description test.',
    ];

    add_filter('geoopt_provider_instance', static fn () => $provider);
    WpTestStore::setSettings([
        'summary_block_name'     => 'acf/geo-resume',
        'acf_summary_field'      => 'summary_list',
        'faq_block_name'         => 'acf/geo-faq',
        'acf_faq_repeater_field' => 'items',
        'acf_faq_q_field'        => 'question',
        'acf_faq_a_field'        => 'answer',
        'model'                  => 'test-model',
        'provider'               => 'TestProvider',
    ]);

    $post = WpTestStore::addPost([
        'ID'           => 50,
        'post_title'   => 'Offre Mobilité',
        'post_content' => json_encode([
            ['blockName' => 'core/paragraph', 'innerHTML' => '<p>Contenu éditorial riche.</p>'],
        ]),
    ]);

    $gen  = new Generation();
    $eval = $gen->generate_content($post, ['update_seo_meta' => true, 'rewrite_blocs' => false]);

    TestRunner::assertTrue($eval['has_summary']);
    TestRunner::assertTrue($eval['has_faq']);
    TestRunner::assertTrue($eval['needs_review']);
    TestRunner::assertSame('Répartition synthèse vs FAQ.', $eval['choices']);
    TestRunner::assertContains('acf/geo-resume', $post->post_content);
    TestRunner::assertContains('acf/geo-faq', $post->post_content);
    TestRunner::assertSame('Titre SEO Test', get_post_meta(50, '_yoast_wpseo_title', true));
});

TestRunner::run('Generation: préserve needs_review=false et has_faq=true si rewrite_blocs est décoché', function (): void {
    $provider = new TestProvider();
    $provider->mainResponse = [
        'summary'         => ['Nouveau résumé ignoré car rewrite_blocs=false'],
        'faq'             => [],
        'choices'         => 'Pas de FAQ pertinente.',
        'discrepancies'   => 'Écart détecté',
        'seo_title'       => 'Titre SEO Mis à jour',
        'seo_description' => 'Meta mise à jour.',
    ];

    add_filter('geoopt_provider_instance', static fn () => $provider);
    WpTestStore::setSettings([
        'summary_block_name' => 'acf/geo-resume',
        'faq_block_name'     => 'acf/geo-faq',
        'model'              => 'test-model',
        'provider'           => 'TestProvider',
    ]);

    $post = WpTestStore::addPost([
        'ID'           => 51,
        'post_title'   => 'Page déjà validée',
        'post_content' => json_encode([
            ['blockName' => 'core/paragraph', 'innerHTML' => '<p>Contenu existant.</p>'],
        ]),
    ]);

    Evaluation::set(51, [
        'has_summary'  => true,
        'has_faq'      => true,
        'needs_review' => false,
        'validated_at' => '2026-03-01T09:00:00+00:00',
    ]);

    $gen  = new Generation();
    $eval = $gen->generate_content($post, ['update_seo_meta' => true, 'rewrite_blocs' => false]);

    TestRunner::assertFalse($eval['needs_review'], 'Ne doit pas masquer les blocs déjà validés');
    TestRunner::assertSame('2026-03-01T09:00:00+00:00', $eval['validated_at']);
    TestRunner::assertTrue($eval['has_faq'], 'Doit conserver has_faq=true si le bloc FAQ n\'a pas été touché');
    TestRunner::assertTrue($eval['has_discrepancy']);
});

TestRunner::run('Generation: calcule la moyenne glissante des durées de génération (20 derniers appels)', function (): void {
    TestRunner::assertSame(Generation::DEFAULT_DURATION_SECONDS, Generation::get_avg_duration());

    // Simuler 25 générations : 5 anciennes à 100s puis 20 récentes à 10s
    for ($i = 0; $i < 5; $i++) {
        Generation::record_duration(100.0);
    }
    for ($i = 0; $i < 20; $i++) {
        Generation::record_duration(10.0);
    }

    TestRunner::assertSame(10.0, Generation::get_avg_duration());
});
