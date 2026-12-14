<?php

declare(strict_types=1);

use GeoOptimizer\MarkdownNegotiation;
use GeoOptimizer\Schema;
use GeoOptimizer\Service\Evaluation;

TestRunner::run('MarkdownNegotiation::get_md_permalink gère accueil, traductions et slugs courts (/rh/)', function (): void {
    $home = WpTestStore::addPost([
        'ID'        => 1,
        'post_name' => 'accueil',
        'permalink' => 'https://example.com/',
    ]);
    $homeEn = WpTestStore::addPost([
        'ID'        => 2,
        'post_name' => 'home',
        'permalink' => 'https://example.com/en/',
    ]);
    $shortSlug = WpTestStore::addPost([
        'ID'        => 3,
        'post_name' => 'rh',
        'permalink' => 'https://example.com/rh/',
    ]);
    $htmlSlug = WpTestStore::addPost([
        'ID'        => 4,
        'post_name' => 'contact',
        'permalink' => 'https://example.com/contact.html',
    ]);

    WpTestStore::$pllTranslations[1] = ['fr' => 1, 'en' => 2];

    TestRunner::assertSame('https://example.com/index.md', MarkdownNegotiation::get_md_permalink($home));
    TestRunner::assertSame('https://example.com/en/index.md', MarkdownNegotiation::get_md_permalink($homeEn));
    TestRunner::assertSame('https://example.com/rh.md', MarkdownNegotiation::get_md_permalink($shortSlug));
    TestRunner::assertSame('https://example.com/contact.md', MarkdownNegotiation::get_md_permalink($htmlSlug));
});

TestRunner::run('MarkdownNegotiation::render_post_markdown inclut frontmatter sobre et last_verified uniquement après validation', function (): void {
    $post = WpTestStore::addPost([
        'ID'           => 25,
        'post_title'   => 'Rapport annuel',
        'post_name'    => 'rapport-annuel',
        'post_content' => json_encode([
            ['blockName' => 'core/paragraph', 'innerHTML' => '<p>Résultats 2026.</p>'],
        ]),
    ]);
    update_post_meta(25, 'geo_ai_disclosure_level', 'ai-assisted');

    Evaluation::set(25, ['needs_review' => true, 'validated_at' => '2026-03-01T09:00:00+00:00']);
    $pending = MarkdownNegotiation::render_post_markdown($post);
    TestRunner::assertNotContains('last_verified', $pending);
    TestRunner::assertNotContains('"@graph"', $pending);
    TestRunner::assertContains('ai_disclosure: "ai-assisted"', $pending);
    TestRunner::assertContains('# Rapport annuel', $pending);

    Evaluation::set(25, ['needs_review' => false, 'validated_at' => '2026-03-01T09:00:00+00:00']);
    $verified = MarkdownNegotiation::render_post_markdown($post);
    TestRunner::assertContains('last_verified: "2026-03-01T09:00:00+00:00"', $verified);
});

TestRunner::run('Schema::process_block_data injecte ai-disclosure et ignore sans erreur si attrs[attributes] est un tableau', function (): void {
    WpTestStore::setSettings([
        'summary_block_name' => 'acf/geo-resume',
        'faq_block_name'     => 'acf/geo-faq',
    ]);
    WpTestStore::$currentPostId = 30;
    WpTestStore::addPost(['ID' => 30, 'post_title' => 'Test Schema']);
    Evaluation::set(30, ['provider' => 'AWS Bedrock', 'model' => 'claude-sonnet']);

    $schema = new Schema();

    $aiBlock = $schema->process_block_data([
        'blockName' => 'acf/geo-resume',
        'attrs'     => ['attributes' => 'data-custom="1"'],
    ]);
    TestRunner::assertContains('ai-disclosure="ai-assisted"', $aiBlock['attrs']['attributes']);
    TestRunner::assertContains('ai-provider="AWS Bedrock"', $aiBlock['attrs']['attributes']);

    $humanBlock = $schema->process_block_data([
        'blockName' => 'core/paragraph',
        'attrs'     => [],
    ]);
    TestRunner::assertContains('ai-disclosure="human-only"', $humanBlock['attrs']['attributes']);

    // Garde de type : ne doit pas lever de TypeError si attrs['attributes'] est un tableau
    $arrayAttrBlock = $schema->process_block_data([
        'blockName' => 'thirdparty/widget',
        'attrs'     => ['attributes' => ['foo' => 'bar']],
    ]);
    TestRunner::assertSame(['foo' => 'bar'], $arrayAttrBlock['attrs']['attributes']);
});
