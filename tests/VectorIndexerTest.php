<?php

declare(strict_types=1);

use GeoOptimizer\Service\VectorIndexer;

TestRunner::run('VectorIndexer::build_s3_label normalise les accents et borne à 60 caractères', function (): void {
    TestRunner::assertSame('a-propos-de-l-ile-de-france', VectorIndexer::build_s3_label("À propos de l'Île-de-France !"));
    TestRunner::assertSame('page', VectorIndexer::build_s3_label('***'));

    $long = str_repeat('abcdefg-', 15);
    $slug = VectorIndexer::build_s3_label($long);
    TestRunner::assertTrue(strlen($slug) <= 60, 'Slug must be <= 60 chars');
    TestRunner::assertFalse(str_ends_with($slug, '-'), 'Slug must not end with a hyphen');
});

TestRunner::run('VectorIndexer::build_kb_flat_txt formate en mono-ligne avec ponctuation finale', function (): void {
    $post = WpTestStore::addPost([
        'ID'           => 10,
        'post_title'   => 'Mobilité <strong>urbaine</strong>',
        'post_excerpt' => 'Résumé court de la page',
        'post_content' => json_encode([
            ['blockName' => 'core/heading', 'innerHTML' => '<h2>Chiffres clés</h2>'],
            ['blockName' => 'core/paragraph', 'innerHTML' => '<p>Plus de <a href="/details">120 lignes</a> actives.</p>'],
        ]),
    ]);

    $built = VectorIndexer::build_kb_flat_txt($post);

    TestRunner::assertSame('Mobilité urbaine', $built['title']);
    TestRunner::assertContains("Mobilité urbaine\n\nExcerpt: Résumé court de la page\n", $built['txt']);
    TestRunner::assertContains('Chiffres clés. Plus de 120 lignes actives.', $built['txt']);
    TestRunner::assertNotContains('/details', $built['txt']);
});

TestRunner::run('VectorIndexer::is_indexable vérifie statut, visibilité, mot de passe et noindex Yoast', function (): void {
    $valid = WpTestStore::addPost(['ID' => 11, 'post_type' => 'page', 'post_status' => 'publish']);
    $draft = WpTestStore::addPost(['ID' => 12, 'post_type' => 'page', 'post_status' => 'draft']);
    $prot  = WpTestStore::addPost(['ID' => 13, 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'secret']);
    $att   = WpTestStore::addPost(['ID' => 14, 'post_type' => 'attachment', 'post_status' => 'publish']);
    $noind = WpTestStore::addPost(['ID' => 15, 'post_type' => 'page', 'post_status' => 'publish']);
    update_post_meta(15, '_yoast_wpseo_meta-robots-noindex', '1');

    TestRunner::assertTrue(VectorIndexer::is_indexable($valid));
    TestRunner::assertFalse(VectorIndexer::is_indexable($draft));
    TestRunner::assertFalse(VectorIndexer::is_indexable($prot));
    TestRunner::assertFalse(VectorIndexer::is_indexable($att));
    TestRunner::assertFalse(VectorIndexer::is_indexable($noind));
});
