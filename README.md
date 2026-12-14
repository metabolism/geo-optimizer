# GEO Optimizer (WordPress Plugin)

Plugin WordPress autonome d'optimisation **GEO (Generative Engine Optimization)**, **SEO** et d'indexation **RAG (Retrieval-Augmented Generation)**, structuré en **PSR-4 (`GeoOptimizer\`)** via Composer.

## Architecture PSR-4 (`src/`)

* `geo-optimizer.php` : Bootstrap racine (charge `vendor/autoload.php`, fallback PSR-4 natif, hooks d'activation et `Plugin::instance()->boot()`).
* `src/functions.php` : Helpers globaux WordPress (`get_md_permalink()`, `get_geo_evaluation()`).
* `src/Plugin.php` : Registre de services et configuration globale (`GeoOptimizer\Plugin`).
* `src/Helper.php` : Micro-utilitaire technique transverse (chiffrement AES-256-CBC, chargement des templates de prompts, détection de langue et types de contenus visibles).
* `src/Service/ContentExtractor.php` : Pipeline unifié DOM/XPath (WAI-ARIA) -> Markdown nettoyé.
* `src/Service/Evaluation.php` : État GEO d'un post, calcul du score sur 100 et hash MD5 de fraîcheur éditoriale.
* `src/Service/TokenTracker.php` : Suivi cumulé des tokens consommés et estimation budgétaire USD par modèle.
* `src/Service/VectorIndexer.php` : Formatage `.txt` à plat, synchronisation incrémentale S3 (déduplication MD5), WP-Cron d'ingestion et commandes WP-CLI.
* `src/Provider/ProviderInterface.php` & `src/Provider/AwsProvider.php` : Abstraction et implémentation AWS (S3 + Bedrock Agent + Bedrock Runtime).
* `src/MarkdownNegotiation.php` : Permaliens `.md` (`get_md_permalink`), négociation HTTP `Accept: text/markdown` et découverte `<link rel="alternate" type="text/markdown">` (`llms.txt` v2.1).
* `src/LlmsTxt.php` : Route virtuelle `/llms.txt` avec cache transient.
* `src/Generation.php`, `src/Review.php`, `src/Schema.php`, `src/Media.php` : Génération RAG + insertion Gutenberg/Yoast, validation humaine (*Human-in-the-Loop*) et conformité *EU AI Act*.
* `src/Settings.php`, `src/Tools.php`, `src/Metabox.php`, `src/Post.php`, `src/Listing.php` : Interfaces d'administration WordPress.

## Installation & Autoloading

```bash
composer install --no-dev -o
# Ou après ajout d'une classe dans src/ :
composer dump-autoload -o
```

## Filtres d'extension disponibles

* `geoopt_provider_instance` : injecte un provider custom implémentant `GeoOptimizer\Provider\ProviderInterface`.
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
