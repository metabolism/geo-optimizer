<?php

if (!defined('ABSPATH')) exit;

class GEOOPT_Post{

   public function __construct()
   {
       add_action('add_meta_boxes', [$this, 'add_meta_boxes']);
   }

   public function add_meta_boxes()
   {
       $postTypes = GEOOPT::get_option('post_types', []);
       if (empty($postTypes)) return;

       add_meta_box(
               'llms_markdown_preview',
               'Aperçu des exports IA (Markdown LLM & Texte brut VectorDB)',
               [$this, 'render_markdown_metabox'],
               $postTypes,
               'normal',
               'low'
       );
   }

    public function render_markdown_metabox(\WP_Post $post): void
    {
        if ($post->post_status === 'auto-draft' || empty($post->post_content)) {
            echo '<p><em>Enregistrez ou ajoutez du contenu à la page pour générer l’aperçu.</em></p>';
            return;
        }

        $markdown   = GEOOPT_Helper::get_clean_markdown($post);
        $built      = GEOOPT_Helper::build_kb_flat_txt($post);
        $mdChars    = mb_strlen($markdown);
        $mdTokens   = (int) ceil($mdChars / 4);
        $txtChars   = mb_strlen($built['txt']);
        $txtTokens  = (int) ceil($txtChars / 4);
        $mdId       = 'llms-markdown-output-' . $post->ID;
        $txtId      = 'llms-flattxt-output-' . $post->ID;
        ?>
        <div style="margin-top: 8px; display: grid; grid-template-columns: 1fr 1fr; gap: 16px;">
            <div>
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                    <span style="color: #1d2327; font-size: 12px;">
                        <strong>Markdown (Prompt LLM)</strong> — <?= number_format($mdChars, 0, ',', ' ') ?> car. (~<?= number_format($mdTokens, 0, ',', ' ') ?> tokens)
                    </span>
                    <button type="button" class="button button-secondary button-small"
                        onclick="const el=document.getElementById('<?= esc_attr($mdId) ?>');el.select();navigator.clipboard.writeText(el.value);this.textContent='Copié !';setTimeout(()=>this.textContent='Copier',2000);">
                        Copier
                    </button>
                </div>
                <textarea id="<?= esc_attr($mdId) ?>" readonly rows="14"
                    style="width: 100%; font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: 12px; line-height: 1.5; background: #f6f7f7; color: #1d2327; border: 1px solid #c3c4c7; padding: 10px; resize: vertical;"
                ><?= esc_textarea($markdown) ?></textarea>
            </div>

            <div>
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                    <span style="color: #1d2327; font-size: 12px;">
                        <strong>Texte brut (.txt VectorDB S3)</strong> — <?= number_format($txtChars, 0, ',', ' ') ?> car. (~<?= number_format($txtTokens, 0, ',', ' ') ?> tokens)
                    </span>
                    <button type="button" class="button button-secondary button-small"
                        onclick="const el=document.getElementById('<?= esc_attr($txtId) ?>');el.select();navigator.clipboard.writeText(el.value);this.textContent='Copié !';setTimeout(()=>this.textContent='Copier',2000);">
                        Copier
                    </button>
                </div>
                <textarea id="<?= esc_attr($txtId) ?>" readonly rows="14"
                    style="width: 100%; font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: 12px; line-height: 1.5; background: #f6f7f7; color: #1d2327; border: 1px solid #c3c4c7; padding: 10px; resize: vertical;"
                ><?= esc_textarea($built['txt']) ?></textarea>
            </div>
        </div>
        <?php
    }
}

new GEOOPT_Post();
