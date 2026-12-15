<?php

namespace GeoOptimizer\Service;

use GeoOptimizer\Plugin;
use League\HTMLToMarkdown\HtmlConverter;

if (!defined('ABSPATH')) {
    exit;
}

class ContentExtractor
{
    private static bool $rendering_export = false;

    public const XPATH_EXCLUDED_NODES =
        // 1. Balises HTML techniques, médias et formulaires
        '//script | //style | //svg | //canvas | //img | //video | //audio | //source | //track | ' .
        '//form | //button | //select | //datalist | //output | //dialog | //nav | //picture | //iframe | //object | //embed | //noscript | ' .
        // 2. Rôles WAI-ARIA purement UI / navigation / messages système
        '//*[@role="tablist"] | //*[@role="toolbar"] | //*[@role="menubar"] | //*[@role="menu"] | ' .
        '//*[@role="navigation"] | //*[@role="search"] | //*[@role="dialog"] | //*[@role="alertdialog"] | ' .
        '//*[@role="status"] | //*[@role="alert"] | //*[@role="tooltip"] | //*[@role="progressbar"] | //*[@role="scrollbar"] | //*[@role="timer"] | ' .
        // 3. Attributs de masquage & exclusion SEO / IA
        '//*[@aria-hidden="true"] | //*[@hidden] | //*[@inert] | //*[@data-llm-ignore] | //*[@data-nosnippet] | ' .
        // 4. Classes utilitaires lecteur d'écran / exclusion
        '//*[contains(concat(" ", normalize-space(@class), " "), " sr-only ")] | ' .
        '//*[contains(concat(" ", normalize-space(@class), " "), " visually-hidden ")] | ' .
        '//*[contains(concat(" ", normalize-space(@class), " "), " screen-reader-text ")] | ' .
        '//*[contains(concat(" ", normalize-space(@class), " "), " llm-ignore ")] | ' .
        '//*[contains(concat(" ", normalize-space(@class), " "), " no-index ")]';

    /**
     * Indique si le plugin est en train de rendre les blocs pour un export propre (Markdown / VectorDB / Audit).
     */
    public static function is_rendering_export(): bool
    {
        return self::$rendering_export;
    }

    /**
     * Retourne le HTML brut rendu par Gutenberg (hors blocs IA selon $include_reviewed_ai_blocks).
     */
    public static function get_rendered_html($post, bool $include_reviewed_ai_blocks = false): string
    {
        $post = get_post($post);
        if (!$post || empty($post->post_content)) {
            return '';
        }

        $summary_block = Plugin::get_option('summary_block_name', '');
        $faq_block     = Plugin::get_option('faq_block_name', '');
        $ai_blocks     = array_filter([$summary_block, $faq_block]);

        $exclude_ai = true;
        if ($include_reviewed_ai_blocks) {
            $eval       = Evaluation::get($post->ID);
            $exclude_ai = !empty($eval['needs_review']);
        }

        $prev_post              = $GLOBALS['post'] ?? null;
        $GLOBALS['post']        = $post;
        self::$rendering_export = true;
        setup_postdata($post);

        $filtered_html = '';

        try {

            if( has_blocks($post->post_content) ){

                $blocks = parse_blocks($post->post_content);

                foreach ($blocks as $block) {
                    $name = $block['blockName'] ?? '';
                    if ($exclude_ai && $name && in_array($name, $ai_blocks, true)) {
                        continue;
                    }
                    $filtered_html .= render_block($block);
                }
            }
            else{

                $post_content  = get_the_content();
                $filtered_html = apply_filters( 'the_content', $post_content );
            }
        } finally {
            self::$rendering_export = false;
            if ($prev_post instanceof \WP_Post) {
                $GLOBALS['post'] = $prev_post;
                setup_postdata($prev_post);
            } else {
                wp_reset_postdata();
            }
        }

        return trim($filtered_html);
    }

    /**
     * Source unique de nettoyage : rend les blocs et retourne un Markdown propre.
     * - $include_reviewed_ai_blocks : inclut Résumé/FAQ validés (VectorDB & .md public).
     * - $keep_links : conserve les liens éditoriaux [Texte](URL) uniquement pour le .md public.
     */
    public static function get_clean_markdown($post, bool $include_reviewed_ai_blocks = false, bool $keep_links = false): string
    {
        $post = get_post($post);
        if (!($post instanceof \WP_Post)) {
            return '';
        }

        $html     = self::get_rendered_html($post, $include_reviewed_ai_blocks);
        $markdown = self::to_markdown($html, $keep_links);

        return trim((string) apply_filters('geoopt_clean_markdown', $markdown, $post, $include_reviewed_ai_blocks, $keep_links));
    }

    /**
     * Nettoie le HTML via DOMDocument/XPath, gère les liens selon $keep_links et convertit en Markdown.
     */
    public static function to_markdown(string $html, bool $keep_links = false): string
    {
        if (trim($html) === '') {
            return '';
        }

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        $xpath = new \DOMXPath($dom);

        // 0. Préserver le texte alternatif des images typographiques inline (ex: class="text-to-image") avant suppression des <img>
        foreach (iterator_to_array($xpath->query('//img[contains(concat(" ", normalize-space(@class), " "), " text-to-image ") and normalize-space(@alt) != ""]')) as $img) {
            $altText = trim($img->getAttribute('alt'));
            $img->parentNode?->replaceChild($dom->createTextNode($altText), $img);
        }

        // 1. Suppression de tous les nœuds non éditoriaux, médias et contrôles ARIA
        foreach ($xpath->query(self::XPATH_EXCLUDED_NODES) as $node) {
            $node->parentNode?->removeChild($node);
        }

        // 2. Gestion des liens <a> selon la cible (Prompt/VectorDB vs .md public pour agents IA)
        foreach (iterator_to_array($xpath->query('//a')) as $a) {
            $link_text = trim((string) preg_replace('/\s+/u', ' ', $a->textContent));
            if ($link_text === '') {
                $a->parentNode?->removeChild($a);
                continue;
            }

            $href          = trim($a->getAttribute('href'));
            $is_useless    = ($href === '' || str_starts_with($href, '#') || (bool) preg_match('/^(javascript|vbscript|data):/i', $href));
            $is_block_card = $xpath->query('.//h1 | .//h2 | .//h3 | .//h4 | .//h5 | .//h6 | .//div | .//p | .//ul | .//ol | .//table | .//article | .//section', $a)->length > 0;

            if (!$keep_links || $is_useless || $is_block_card) {
                while ($a->firstChild) {
                    $a->parentNode?->insertBefore($a->firstChild, $a);
                }
                $a->parentNode?->removeChild($a);
                continue;
            }

            if (str_starts_with($href, '//')) {
                $a->setAttribute('href', (is_ssl() ? 'https:' : 'http:') . $href);
            } elseif (str_starts_with($href, '/')) {
                $a->setAttribute('href', home_url($href));
            } elseif (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $href)) {
                $a->setAttribute('href', home_url('/' . ltrim($href, './')));
            }
        }

        // 3. Séparation propre des balises <time>
        foreach ($xpath->query('//time') as $time) {
            $time->parentNode?->insertBefore($dom->createElement('br'), $time->nextSibling);
        }

        $converter = new HtmlConverter([
            'suppress_errors' => true,
            'header_style'    => 'atx',
            'strip_tags'      => true,
            'hard_break'      => false,
            'list_item_style' => '-',
        ]);

        $markdown = $converter->convert($dom->saveHTML());
        $markdown = str_replace('<?xml encoding="utf-8" ?>', '', $markdown);
        $markdown = html_entity_decode($markdown, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $markdown = preg_replace('/[\x{00A0}\x{200B}-\x{200D}\x{FEFF}]/u', ' ', $markdown);
        $markdown = preg_replace('/[ \t]{2,}/', ' ', $markdown);
        $markdown = preg_replace('/^[ \t]+|[ \t]+$/m', '', $markdown);
        $markdown = preg_replace("/\n{3,}/", "\n\n", $markdown);

        return trim($markdown);
    }
}
