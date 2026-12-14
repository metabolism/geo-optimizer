<?php

if (!defined('ABSPATH')) exit;

class GEOOPT_Schema
{
    public function __construct()
    {
        add_filter('wpseo_schema_webpage', [$this, 'enrich_yoast_webpage_schema'], 10, 2);
        add_filter('wpseo_schema_article', [$this, 'enrich_yoast_webpage_schema'], 10, 2);
        add_filter('wpseo_schema_graph', [$this, 'append_faq_to_yoast_graph'], 20, 2);

        add_filter('render_block_data', [$this, 'process_block_data'], 10);

        add_action('wp_head', [$this, 'add_header_meta'], 5);
    }

    public function append_faq_to_yoast_graph($graph, $context)
    {
        $post_id = $context->post->ID ?? get_the_ID();
        if (!$post_id) {
            return $graph;
        }

        $evaluation = get_geo_evaluation($post_id);
        if (!empty($evaluation['needs_review'])) {
            return $graph;
        }

        $post = get_post($post_id);
        if (!$post || empty($post->post_content)) {
            return $graph;
        }

        $faq_block = GEOOPT::get_option('faq_block_name', 'acf/geo-faq');
        $blocks    = parse_blocks($post->post_content);
        $questions = [];

        foreach ($blocks as $block) {
            if (($block['blockName'] ?? '') === $faq_block && !empty($block['attrs']['data'])) {
                $data           = $block['attrs']['data'];
                $repeater_field = GEOOPT::get_option('acf_faq_repeater_field', 'items');
                $title_field    = GEOOPT::get_option('acf_faq_q_field', 'title');
                $answer_field   = GEOOPT::get_option('acf_faq_a_field', 'description');

                $count = (int) ($data[$repeater_field] ?? 0);

                for ($i = 0; $i < $count; $i++) {
                    $q = trim(wp_strip_all_tags($data["{$repeater_field}_{$i}_{$title_field}"] ?? ''));
                    $a = trim(wp_kses_post($data["{$repeater_field}_{$i}_{$answer_field}"] ?? ''));

                    if ($q && $a) {
                        $questions[] = [
                            '@type'          => 'Question',
                            'name'           => $q,
                            'acceptedAnswer' => [
                                '@type' => 'Answer',
                                'text'  => $a,
                            ],
                        ];
                    }
                }
            }
        }

        if (empty($questions)) {
            return $graph;
        }

        $permalink = get_permalink($post_id);

        $faq_node = [
            '@type'              => 'FAQPage',
            '@id'                => $permalink . '#geo-faq',
            'isPartOf'           => ['@id' => $permalink],
            'mainEntity'         => $questions,
            'additionalProperty' => [
                [
                    '@type' => 'PropertyValue',
                    'name'  => 'ai-disclosure',
                    'value' => 'ai-assisted',
                ],
            ],
        ];

        if (!empty($evaluation['provider']) || !empty($evaluation['model'])) {
            $contributor = [
                '@type' => 'SoftwareApplication',
                'name'  => !empty($evaluation['provider']) ? $evaluation['provider'] : 'AI Editorial Assistant',
            ];
            if (!empty($evaluation['model'])) {
                $contributor['softwareVersion'] = $evaluation['model'];
            }
            $faq_node['contributor'] = $contributor;
        }

        $graph[] = $faq_node;

        return $graph;
    }

    public function add_header_meta(): void
    {
        if (!is_singular()) {
            return;
        }

        $level = GEOOPT::get_disclosure_level(get_the_ID());

        if (in_array($level, ['human-only', 'ai-assisted', 'ai-autonomous'], true)) {
            echo '<meta name="ai-disclosure" content="' . esc_attr($level) . '">' . "\n";
        }
    }

    public function process_block_data($parsed_block)
    {
        if (is_admin() || GEOOPT_Helper::is_rendering_export() || empty($parsed_block['blockName'])) {
            return $parsed_block;
        }

        $post_id = get_the_ID();
        if (!$post_id) {
            return $parsed_block;
        }

        $evaluation    = get_geo_evaluation($post_id);
        $summary_block = GEOOPT::get_option('summary_block_name', 'acf/geo-resume');
        $faq_block     = GEOOPT::get_option('faq_block_name', 'acf/geo-faq');

        if (!in_array($parsed_block['blockName'], [$summary_block, $faq_block], true)) {
            $attributes = sprintf(' ai-disclosure="%s"', esc_attr('human-only'));
        } else {
            $attributes = ' ai-disclosure="ai-assisted"';
            if (!empty($evaluation['provider'])) {
                $attributes .= sprintf(' ai-provider="%s"', esc_attr($evaluation['provider']));
            }
            if (!empty($evaluation['model'])) {
                $attributes .= sprintf(' ai-model="%s"', esc_attr($evaluation['model']));
            }
        }

        $parsed_block['attrs']['attributes'] = ($parsed_block['attrs']['attributes'] ?? '') . $attributes;

        return $parsed_block;
    }

    public function enrich_yoast_webpage_schema($data, $context)
    {
        $post_id = $context->post->ID ?? get_the_ID();
        if (!$post_id) {
            return $data;
        }

        $level       = GEOOPT::get_disclosure_level($post_id);
        $evaluation  = get_geo_evaluation($post_id);
        $has_ai_eval = (!empty($evaluation['has_summary']) || !empty($evaluation['has_faq'])) && empty($evaluation['needs_review']);

        // Si la page n'a ni niveau déclaré explicite ni blocs IA validés, on ne modifie pas le schéma Yoast
        if ($level === '' && !$has_ai_eval) {
            return $data;
        }

        $has_ai_level = in_array($level, ['ai-assisted', 'ai-autonomous'], true);

        if ($level !== 'human-only' && ($has_ai_level || $has_ai_eval)) {
            $ai_software = [
                '@type'               => 'SoftwareApplication',
                'name'                => !empty($evaluation['provider']) ? $evaluation['provider'] : 'AI Editorial Assistant',
                'applicationCategory' => 'Generative AI / Editorial Synthesis',
            ];
            if (!empty($evaluation['model'])) {
                $ai_software['softwareVersion'] = $evaluation['model'];
            }

            $role_key = ($level === 'ai-autonomous') ? 'author' : 'contributor';

            if (isset($data[$role_key])) {
                $data[$role_key] = is_array($data[$role_key]) && isset($data[$role_key][0])
                    ? array_merge($data[$role_key], [$ai_software])
                    : [$data[$role_key], $ai_software];
            } else {
                $data[$role_key] = $ai_software;
            }
        }

        $effective_disclosure = in_array($level, ['human-only', 'ai-assisted', 'ai-autonomous'], true)
            ? $level
            : 'ai-assisted';

        $data['creativeWorkStatus'] = !empty($evaluation['needs_review'])
            ? 'Draft / Pending Review'
            : 'Human Supervised and Verified';

        $disclosure_props = [
            [
                '@type' => 'PropertyValue',
                'name'  => 'ai-disclosure',
                'value' => $effective_disclosure,
            ],
        ];

        $data['additionalProperty'] = isset($data['additionalProperty']) && is_array($data['additionalProperty'])
            ? array_merge($data['additionalProperty'], $disclosure_props)
            : $disclosure_props;

        return $data;
    }
}

new GEOOPT_Schema();
