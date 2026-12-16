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

TestRunner::run('VectorIndexer::is_indexable exige un post_type coché dans les réglages, contrairement à is_publicly_indexable', function (): void {
    WpTestStore::setSettings(['post_types' => ['page']]);

    $validPage     = WpTestStore::addPost(['ID' => 11, 'post_type' => 'page', 'post_status' => 'publish']);
    $uncheckedPost = WpTestStore::addPost(['ID' => 16, 'post_type' => 'post', 'post_status' => 'publish']);
    $draft         = WpTestStore::addPost(['ID' => 12, 'post_type' => 'page', 'post_status' => 'draft']);
    $prot          = WpTestStore::addPost(['ID' => 13, 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'secret']);
    $att           = WpTestStore::addPost(['ID' => 14, 'post_type' => 'attachment', 'post_status' => 'publish']);
    $noind         = WpTestStore::addPost(['ID' => 15, 'post_type' => 'page', 'post_status' => 'publish']);
    update_post_meta(15, '_yoast_wpseo_meta-robots-noindex', '1');

    TestRunner::assertSame(['page'], VectorIndexer::get_indexable_post_types());
    TestRunner::assertTrue(VectorIndexer::is_indexable($validPage));
    TestRunner::assertFalse(VectorIndexer::is_indexable($uncheckedPost), 'Un post_type non coché ne doit pas être envoyé sur S3');
    TestRunner::assertTrue(VectorIndexer::is_publicly_indexable($uncheckedPost), 'Un post_type public non coché reste éligible au .md public');
    TestRunner::assertFalse(VectorIndexer::is_indexable($draft));
    TestRunner::assertFalse(VectorIndexer::is_indexable($prot));
    TestRunner::assertFalse(VectorIndexer::is_indexable($att));
    TestRunner::assertFalse(VectorIndexer::is_indexable($noind));
});

TestRunner::run('Multisite S3: deux sous-sites (FR blog 1 / EN blog 2) avec le même ID et slug ne s\'écrasent pas', function (): void {
    $provider = new \GeoOptimizer\Provider\TestProvider();
    add_filter('geoopt_provider_instance', static fn () => $provider);
    WpTestStore::$isMultisite = true;
    WpTestStore::setSettings(['post_types' => ['page'], 's3_bucket' => 'shared-bucket']);

    // Blog 1 (FR) — Post #12 slug "contact"
    WpTestStore::$blogId  = 1;
    WpTestStore::$locale  = 'fr_FR';
    WpTestStore::$homeUrl = 'https://example.com';
    $frPost = WpTestStore::addPost([
        'ID'           => 12,
        'post_title'   => 'Contact',
        'post_name'    => 'contact',
        'post_content' => '<p>Contactez notre équipe France.</p>',
    ]);
    $frPayload = VectorIndexer::compute_post_payload($frPost);
    $frKey     = $provider->upsert_page(12, $frPayload['label'], $frPayload['txt'], $frPayload['metadata']);

    // Blog 2 (EN) — Même Post #12 et même slug "contact"
    WpTestStore::$blogId  = 2;
    WpTestStore::$locale  = 'en_US';
    WpTestStore::$homeUrl = 'https://example.com/en';
    $enPost = WpTestStore::addPost([
        'ID'           => 12,
        'post_title'   => 'Contact',
        'post_name'    => 'contact',
        'post_content' => '<p>Contact our international team.</p>',
    ]);
    $enPayload = VectorIndexer::compute_post_payload($enPost);
    $enKey     = $provider->upsert_page(12, $enPayload['label'], $enPayload['txt'], $enPayload['metadata']);

    TestRunner::assertSame('pages/b1-12-contact.txt', $frKey);
    TestRunner::assertSame('pages/b2-12-contact.txt', $enKey);
    TestRunner::assertSame('fr', $frPayload['metadata']['language']);
    TestRunner::assertSame('en', $enPayload['metadata']['language']);
    TestRunner::assertSame('1', $frPayload['metadata']['blog_id']);
    TestRunner::assertSame('2', $enPayload['metadata']['blog_id']);
    TestRunner::assertTrue($frPayload['hash'] !== $enPayload['hash'], 'Les hashs S3 des deux sous-sites doivent être distincts');
});
