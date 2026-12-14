# GEO Optimizer (WordPress Plugin)

Plugin WordPress autonome d'optimisation **GEO (Generative Engine Optimization)**, **SEO** et d'indexation **RAG (Retrieval-Augmented Generation)**.

## Fonctionnalités principales

* **Exposition Markdown universelle & Content Negotiation (`llms.txt` v2.1) :** Tous les contenus publics visibles disposent automatiquement d'une variante `.md` propre (`get_md_permalink()`, ex. `/ma-page.md` et `/index.md`), de la négociation d'en-tête HTTP `Accept: text/markdown`, de la balise `<link rel="alternate" type="text/markdown">` et des en-têtes `Link` — compatible avec les générateurs de sites statiques (SSG) et les agents IA.
* **Route dynamique `/llms.txt` :** Génération automatique (mise en cache transient 12h) référençant directement les URLs `.md` des pages sélectionnées.
* **Génération éditoriale assistée par IA (RAG) :** Sur les types de contenus cochés dans les réglages, ajout dans la barre latérale de l'assistant de génération du bloc *Résumé*, de la *FAQ* non redondante, des métadonnées Yoast SEO et de l'alerte de divergence factuelle inter-pages.
* **Pipeline de nettoyage unifié HTML / WAI-ARIA -> Markdown -> Vector DB :** Extraction basée sur `DOMDocument` + `XPath` éliminant le bruit d'interface (`role="tablist"`, `role="navigation"`, `data-llm-ignore`, `data-nosnippet`, `sr-only`), préservant les images typographiques inline (`class="text-to-image"`), conservant les liens éditoriaux sur le `.md` public et les retirant des prompts LLM / fichiers `.txt` S3.
* **Audit IA de l'extraction & Mode Debug :** Bouton d'audit comparatif (`HTML brut` vs `Markdown` vs `Texte plat`) dans l'aperçu des exports et capture optionnelle des prompts envoyés au LLM.
* **Synchronisation Vector DB & Suivi budgétaire :** Export automatique vers S3 (`pages/<idWP>-<libelle>.txt` + `.metadata.json`) avec déduplication par hash MD5, ingestion regroupée via WP-Cron, purge S3 parallélisée (`CommandPool`) et compteur de tokens/coût USD dans l'Admin Bar.
* **Conformité EU AI Act (Contenus & Médias) :** Mise en quarantaine (`needs_review`) jusqu'à validation humaine, attributs `ai-disclosure` automatiques sur les médias (`wp_get_attachment_image_attributes` & `wp_content_img_tag`) et enrichissement du graphe Schema.org / JSON-LD Yoast.

## Filtres d'extension disponibles

* `geoopt_md_permalink` : personnalise l'URL `.md` retournée par `get_md_permalink($post)`.
* `geoopt_is_markdown_eligible` : contrôle l'éligibilité d'un post à l'exposition `.md` publique.
* `geoopt_clean_markdown` : filtre le Markdown nettoyé commun (prompts, Vector DB et `.md` public).
* `geoopt_markdown_frontmatter` : enrichit les métadonnées YAML du fichier `.md` public.
* `geoopt_markdown_document_body` / `geoopt_markdown_document` : filtre le corps ou l'intégralité du fichier `.md` public.
* `geoopt_indexable_post_types` : filtre la liste des `post_types` synchronisés avec la Vector DB.

## Commandes WP-CLI

```bash
wp geoopt sync-s3 [--force]
wp geoopt ingest
```
