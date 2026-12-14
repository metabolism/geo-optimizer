<?php

declare(strict_types=1);

use GeoOptimizer\Service\ContentExtractor;
use GeoOptimizer\Service\Evaluation;

TestRunner::run('ContentExtractor: exclut UI/ARIA/bruit et préserve img.text-to-image', function (): void {
    $html = <<<'HTML'
<section>
  <h2>Présentation</h2>
  <p>La société <img class="text-to-image" src="/logo.png" alt="Transdev"> opère 50 réseaux.</p>
  <button type="button">Envoyer un message</button>
  <nav role="navigation"><a href="/menu">Menu</a></nav>
  <div data-llm-ignore="true">Texte ignoré</div>
  <span class="sr-only">Texte lecteur écran</span>
  <script>alert("xss");</script>
</section>
HTML;

    $md = ContentExtractor::to_markdown($html, false);

    TestRunner::assertContains('## Présentation', $md);
    TestRunner::assertContains('La société Transdev opère 50 réseaux.', $md);
    TestRunner::assertNotContains('Envoyer un message', $md);
    TestRunner::assertNotContains('Menu', $md);
    TestRunner::assertNotContains('Texte ignoré', $md);
    TestRunner::assertNotContains('Texte lecteur écran', $md);
    TestRunner::assertNotContains('alert', $md);
});

TestRunner::run('ContentExtractor: gère les liens selon $keep_links et déplie les cartes <a>', function (): void {
    $html = <<<'HTML'
<p>Consultez <a href="/nos-offres/">nos offres</a> et <a href="#ancre">haut de page</a>.</p>
<a href="/actualite/1"><article><h3>Titre carte</h3><p>Extrait carte</p></article></a>
HTML;

    $mdNoLinks = ContentExtractor::to_markdown($html, false);
    TestRunner::assertContains('Consultez nos offres et haut de page.', $mdNoLinks);
    TestRunner::assertNotContains('https://example.com/nos-offres/', $mdNoLinks);
    TestRunner::assertContains('### Titre carte', $mdNoLinks);

    $mdWithLinks = ContentExtractor::to_markdown($html, true);
    TestRunner::assertContains('[nos offres](https://example.com/nos-offres/)', $mdWithLinks);
    TestRunner::assertNotContains('(#ancre)', $mdWithLinks);
    TestRunner::assertContains('### Titre carte', $mdWithLinks);
    TestRunner::assertNotContains('[### Titre carte]', $mdWithLinks);
});

TestRunner::run('ContentExtractor: exclut les blocs IA non validés en export S3/.md', function (): void {
    WpTestStore::setSettings([
        'summary_block_name' => 'acf/geo-resume',
        'faq_block_name'     => 'acf/geo-faq',
    ]);

    $blocks = json_encode([
        ['blockName' => 'core/paragraph', 'innerHTML' => '<p>Contenu principal vérifié.</p>'],
        ['blockName' => 'acf/geo-resume', 'innerHTML' => '<ul><li>Résumé IA</li></ul>'],
        ['blockName' => 'acf/geo-faq', 'innerHTML' => '<p>Question IA ?</p>'],
    ]);

    $post = WpTestStore::addPost([
        'ID'           => 42,
        'post_title'   => 'Page test',
        'post_content' => $blocks,
    ]);

    Evaluation::set(42, ['needs_review' => true]);
    $unreviewed = ContentExtractor::get_clean_markdown($post, true, true);
    TestRunner::assertContains('Contenu principal vérifié.', $unreviewed);
    TestRunner::assertNotContains('Résumé IA', $unreviewed);
    TestRunner::assertNotContains('Question IA', $unreviewed);

    Evaluation::set(42, ['needs_review' => false]);
    $reviewed = ContentExtractor::get_clean_markdown($post, true, true);
    TestRunner::assertContains('Résumé IA', $reviewed);
    TestRunner::assertContains('Question IA ?', $reviewed);

    $promptOnly = ContentExtractor::get_clean_markdown($post, false, false);
    TestRunner::assertNotContains('Résumé IA', $promptOnly);
});
