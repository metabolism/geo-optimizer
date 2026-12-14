<?php

namespace GeoOptimizer;

if (!defined('ABSPATH')) {
    exit;
}

class Media
{
    public const META_KEY = 'geo_ai_disclosure_level';

    private array $disclosure_levels = [
        ''              => 'Non spécifié',
        'human-only'    => '100% Création humaine / prise de vue réelle',
        'ai-assisted'   => 'Assisté / retouché par IA',
        'ai-autonomous' => 'Généré à 100% par IA',
    ];

    public function __construct()
    {
        // 1. Champ dans la modale Médias & l'écran d'édition d'un attachment
        add_filter('attachment_fields_to_edit', [$this, 'add_attachment_disclosure_field'], 20, 2);
        add_filter('attachment_fields_to_save', [$this, 'save_attachment_disclosure_field'], 20, 2);

        // 2. Hooks 100% natifs WordPress pour le rendu front-office
        if (!is_admin()) {
            // Pour wp_get_attachment_image() / thumbnails / ACF
            add_filter('wp_get_attachment_image_attributes', [$this, 'filter_image_attributes'], 20, 3);

            // Filtre natif WP 6.0+ appelé sur chaque <img> de the_content avec son $attachment_id
            add_filter('wp_content_img_tag', [$this, 'filter_content_img_tag'], 20, 3);
        }
    }

    public function add_attachment_disclosure_field(array $form_fields, \WP_Post $post): array
    {
        $current = (string) get_post_meta($post->ID, self::META_KEY, true);

        $options_html = '';
        foreach ($this->disclosure_levels as $val => $label) {
            $options_html .= sprintf(
                '<option value="%s"%s>%s</option>',
                esc_attr($val),
                selected($current, $val, false),
                esc_html($label)
            );
        }

        $form_fields[self::META_KEY] = [
            'label' => __('Transparence IA', 'geo-optimizer'),
            'input' => 'html',
            'html'  => sprintf(
                '<select name="attachments[%1$d][%2$s]" id="attachments-%1$d-%2$s" class="geo-attachment-select">%3$s</select>',
                $post->ID,
                esc_attr(self::META_KEY),
                $options_html
            ),
            'helps' => __('Conformité EU AI Act : ajoute automatiquement l’attribut HTML ai-disclosure sur ce média.', 'geo-optimizer'),
        ];

        return $form_fields;
    }

    public function save_attachment_disclosure_field(array $post, array $attachment): array
    {
        if (isset($attachment[self::META_KEY])) {
            $val = sanitize_key(wp_unslash($attachment[self::META_KEY]));
            if (array_key_exists($val, $this->disclosure_levels)) {
                update_post_meta($post['ID'], self::META_KEY, $val);
            }
        }

        return $post;
    }

    /**
     * Hook natif : wp_get_attachment_image_attributes
     */
    public function filter_image_attributes(array $attr, \WP_Post $attachment, $size): array
    {
        $level = (string) get_post_meta($attachment->ID, self::META_KEY, true);

        if (in_array($level, ['ai-assisted', 'ai-autonomous'], true)) {
            $attr['ai-disclosure']      = $level;
            $attr['data-ai-disclosure'] = $level;
        }

        return $attr;
    }

    /**
     * Hook natif WP 6.0+ : wp_content_img_tag($filtered_image, $context, $attachment_id)
     */
    public function filter_content_img_tag(string $filtered_image, string $context, int $attachment_id): string
    {
        if ($attachment_id <= 0) {
            return $filtered_image;
        }

        $level = (string) get_post_meta($attachment_id, self::META_KEY, true);
        if (!in_array($level, ['ai-assisted', 'ai-autonomous'], true)) {
            return $filtered_image;
        }

        return $this->inject_attributes($filtered_image, $level);
    }

    private function inject_attributes(string $html, string $level): string
    {
        if (class_exists('\WP_HTML_Tag_Processor')) {
            $processor = new \WP_HTML_Tag_Processor($html);
            while ($processor->next_tag()) {
                $tag = strtolower($processor->get_tag() ?? '');
                if (in_array($tag, ['img', 'video', 'audio'], true) && !$processor->get_attribute('ai-disclosure')) {
                    $processor->set_attribute('ai-disclosure', $level);
                    $processor->set_attribute('data-ai-disclosure', $level);
                }
            }
            return $processor->get_updated_html();
        }

        return $html;
    }
}
