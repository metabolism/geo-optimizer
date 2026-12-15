# CONTEXT.md — Architecture Decision Record & Guide Agent IA (GEO Optimizer)

Ce document consigne **toutes les décisions d'architecture, conventions techniques et garde-fous** pris lors de la conception du plugin WordPress **GEO Optimizer**.
Il sert de référence principale (*System Context*) pour tout développeur ou agent de code (Google Antigravity, Cursor, Claude Code) intervenant sur le dépôt.

---

## 1. Vision & Principes Fondamentaux (Garde-fous absolus)

1. **WordPress comme unique source de vérité (*Single Source of Truth*) :**
   * Aucune dépendance externe (ni application Symfony tierce, ni scraper HTTP, ni capture de buffer `ob_start()` sur le front-office).
   * Toute l'extraction part du rendu serveur natif des blocs Gutenberg via `render_block()` sous verrou `ContentExtractor::is_rendering_export() === true`.
   * Lors d'une recherche RAG (`ProviderInterface::retrieve()`), la Vector DB sert uniquement à identifier les pages proches (`post_id` extrait de l'URI S3 `pages/<idWP>-<libelle>.txt` ou via `url_to_postid()`). Le plugin reconstruit ensuite le **Markdown complet et frais** (jusqu'à 25 000 car.) directement depuis WordPress pour alimenter le prompt principal.

2. **HTML sémantique & WAI-ARIA à la source plutôt que bricolage DOM en PHP :**
   * **RÈGLE STRICTE :** Ne **jamais** ajouter dans `ContentExtractor::XPATH_EXCLUDED_NODES` des classes CSS métier spécifiques à un thème ou des rustines XPath destinées à masquer un HTML mal structuré.
   * Si un élément parasite remonte dans le Markdown (ex. `<a role="button" href="#contact">Envoyer</a>`, carte cliquable englobée dans un `<a>`, date ou auteur placé *avant* son titre `<h3>` dans le DOM), **la correction doit se faire dans le template HTML/CSS du thème**, et l'outil d'audit IA (`prompt/audit.txt`) est justement là pour le détecter :
     * **Cartes cliquables :** utiliser le pattern *Stretched Link* (`<h3><a href="...">Titre</a></h3>` + `a::after { position: absolute; inset: 0; }`). Côté plugin, `$is_block_card` déplie simplement un `<a>` contenant des blocs (`h1-h6`, `div`, `p`, `article`...) pour ne jamais générer un Markdown cassé `[### Titre](url)`, sans tenter de réécrire l'arbre DOM.
     * **Ordre du DOM dans les cartes (`<article>`) :** placer le titre `<hX>` en premier dans le DOM (pour que les métadonnées lui soient rattachées en Markdown et en lecture d'écran RGAA) et utiliser `display: flex; flex-direction: column;` + `order: -1` en CSS pour afficher la date ou catégorie au-dessus visuellement.
     * **Boutons d'action / modales :** utiliser une vraie balise `<button type="button">` (exclue nativement par `//button`) plutôt qu'un faux `<a href="#">`.
     * **Exclusions sémantiques standards supportées par le plugin :** rôles WAI-ARIA non éditoriaux (`role="tablist"`, `navigation`, `dialog`, `menu`, `toolbar`, `search`, `status`, `alert`...), attributs `aria-hidden="true"`, `hidden`, `inert`, `data-llm-ignore`, `data-nosnippet`, et classes utilitaires d'accessibilité (`sr-only`, `visually-hidden`, `screen-reader-text`, `llm-ignore`, `no-index`).
     * **Images typographiques inline :** seule exception explicite, `<img class="text-to-image" alt="Mot">` est remplacée par son texte `alt` avant la suppression générale des médias `//img`.

3. **Zéro CSS inline, zéro JS inline :**
   * Aucun attribut `style="..."` ni `onclick="..."` dans les fichiers PHP ou les chaînes HTML générées en JS, et aucun appel jQuery `.css()`. **Seule exception :** `.geo-unreviewed-wrapper` et `.geo-unreviewed-badge` dans `Review::admin_filter_unreviewed_block()`, rendus dans l'`<iframe>` de l'éditeur Gutenberg où `public/style.css` n'est pas chargé.
   * Tous les styles résident dans `public/style.css` (les valeurs dynamiques comme les barres de progression utilisent des variables CSS `--geo-progress`), et les interactions JS utilisent des ES Modules Vanilla JS (`public/script.js` + `public/js/*.js`, sans jQuery, avec délégation `onDelegate` et client `fetch` `postAjax`).

---

## 2. Architecture Logicielle PSR-4 & Découpage Métier (SRP)

Le plugin respecte strictement **PSR-1** (zéro exécution ou `new` à l'inclusion d'un fichier) et **PSR-4** sous le namespace `GeoOptimizer\` (`src/`).

### Cycle de chargement (`geo-optimizer.php` & `src/Plugin.php`)
* `composer.json` déclare `"GeoOptimizer\\": "src/"` et `"files": ["src/functions.php"]`.
* `geo-optimizer.php` charge `vendor/autoload.php`, fournit un fallback léger `spl_autoload_register` sur `src/` (résilience si déployé avant un `composer dump-autoload -o`), enregistre les hooks d'activation/désactivation sur `LlmsTxt`, puis appelle `Plugin::instance()->boot()` sur `plugins_loaded`.
* `Plugin::boot()` agit comme **Service Registry** contextuel :
  * **Services communs (Front, Admin, AJAX, WP-CLI) :** `Service\VectorIndexer`, `Generation`, `Review`, `Schema`, `LlmsTxt`, `Media`.
  * **Front-office uniquement (`!is_admin()`) :** `MarkdownNegotiation`.
  * **Back-office uniquement (`is_admin()`) :** `Settings`, `Tools`, `Post`, `Metabox`, `Listing`.

### Répartition des responsabilités dans `src/`
* `src/functions.php` : Fonctions globales WordPress-style conservées pour les thèmes (`get_md_permalink($post = 0)` et `get_geo_evaluation($post_id)`).
* `src/Plugin.php` : Singleton, registre des services (`service(ClassName::class)`), lecture centralisée des options, factory du provider IA (`geoopt_provider_instance`), chargement des assets et indicateur Admin Bar.
* `src/Helper.php` : Micro-utilitaire technique transverse limité à 6 méthodes génériques (`get_viewable_post_types`, `encrypt_secret`, `decrypt_secret`, `get_prompt`, `get_post_language` compatible WPML/Polylang, `normalize_prod_url`).
* `src/Service/ContentExtractor.php` : Pipeline unique Gutenberg -> HTML -> DOM/XPath -> Markdown (`XPATH_EXCLUDED_NODES`, `is_rendering_export`, `get_rendered_html`, `get_clean_markdown`, `to_markdown`).
* `src/Service/Evaluation.php` : Lecture/écriture de la postmeta `geoopt_eval`, calcul du score GEO sur 100 (`get`, `set`, `compute_score`) et gestion du hash MD5 de fraîcheur éditoriale (`_geoopt_hash`).
* `src/Service/TokenTracker.php` : Comptabilité cumulée des tokens (entrée/sortie) et estimation des coûts en USD selon la grille tarifaire du modèle actif (Claude Haiku / Sonnet / Opus, Amazon Nova).
* `src/Service/VectorIndexer.php` : Éligibilité d'indexation (`is_indexable`), génération du format `.txt` plat mono-ligne (`build_kb_flat_txt`) et du slug ASCII 60 car. (`build_s3_label`), synchronisation incrémentale S3 dédupliquée par MD5 (`_geoopt_vector_hash`), WP-Cron d'ingestion regroupée et commandes WP-CLI (`wp geoopt sync-s3`, `wp geoopt ingest`).
* `src/Provider/ProviderInterface.php`, `src/Provider/AwsProvider.php` & `src/Provider/TestProvider.php` : Contrat d'abstraction cloud, implémentation AWS (S3 + Bedrock Agent + Bedrock Agent Runtime + Bedrock Runtime Converse API + purge S3 parallélisée via `Aws\CommandPool`) et provider simulé en mémoire pour les tests.
* `src/MarkdownNegotiation.php` : Génération des permaliens `.md` (`get_md_permalink`), interception `parse_request` des URLs `*.md`, négociation HTTP `Accept: text/markdown` (avec support des coefficients `q=`), headers `Link` / `Vary: Accept`, balise `<link rel="alternate" type="text/markdown">` et construction du document `.md` avec Frontmatter YAML.
* `src/LlmsTxt.php` : Exposition dynamique de `/llms.txt` (interception `parse_request` + rewrite rule + cache transient 12h invalidé à chaque modification de post, opt-in `_geo_include_in_llmstxt` ou réglage).
* `src/Generation.php` : Workflow RAG en 2 appels LLM (`prompt/summary.txt` -> `retrieve()` -> `prompt/main.txt`), écriture des métadonnées Yoast SEO et insertion/mise à jour directe des blocs ACF Gutenberg Résumé & FAQ dans `post_content` (avec résolution automatique des field keys ACF `_field`).
* `src/Review.php` : Quarantaine *Human-in-the-Loop* (`needs_review`), masquage front pour les visiteurs, encadré d'aperçu pour les éditeurs, endpoint AJAX de validation humaine (qui horodate `validated_at` et déclenche la synchro S3).
* `src/Schema.php` & `src/Media.php` : Conformité *EU AI Act* (`<meta name="ai-disclosure">`, graphe JSON-LD Yoast `FAQPage` + `SoftwareApplication` + `creativeWorkStatus`, injection `attrs['attributes']` sur les blocs et attributs HTML `ai-disclosure` sur les médias via les hooks natifs WP et `WP_HTML_Tag_Processor`).
* `src/Settings.php`, `src/Tools.php`, `src/Metabox.php`, `src/Post.php`, `src/Listing.php` : Écrans d'administration (note : `Settings` cible AWS Bedrock en UI/sanitize, tandis que `geoopt_provider_instance` permet de substituer le provider au runtime).

---

## 3. Triple Pipeline de Sortie (à partir de `ContentExtractor`)

Une même page produit **3 dérivés distincts** selon le consommateur afin d'optimiser la densité *information / token* :

| Sortie | Blocs IA (Résumé / FAQ) | Liens `<a href>` | Spécificités & Raison d'être |
| :--- | :--- | :--- | :--- |
| **1. Prompts LLM internes** (`$include_reviewed_ai_blocks = false`, `$keep_links = false`) | **Toujours exclus** | **Supprimés** (texte conservé) | Évite que l'IA ne s'auto-alimente lors d'une régénération, économise les tokens et empêche toute fuite d'URL de dev/staging dans les textes générés. |
| **2. Fichier `.txt` Vector DB S3** (`$include_reviewed_ai_blocks = true`, `$keep_links = false`) | **Inclus si validés** (`needs_review = false`) | **Supprimés** (texte conservé) | Format plat exigé pour un chunking/embedding optimal : `Titre` + ligne vide + `Excerpt: ...` (si présent) + corps nettoyé sur une seule ligne avec ponctuation finale garantie, accompagné de `.txt.metadata.json` (`language`, `url`, `title`). |
| **3. Endpoint `.md` public** (`$include_reviewed_ai_blocks = true`, `$keep_links = true`) | **Inclus si validés** (`needs_review = false`) | **Conservés** (normalisés en URLs absolues) | Destiné aux agents IA externes (`Claude`, `Cursor`, `Perplexity`, `ChatGPT`) et aux exports SSG : conserve le maillage interne cliquable, précédé d'un Frontmatter YAML léger et d'un `# Titre` (ajouté uniquement si le corps ne commence pas déjà par `# `). |

**Décision sur le Frontmatter `.md` public :**
* On inclut uniquement des métadonnées sobres, universelles et vérifiables (`title`, `canonical_url`, `publisher`, `language`, `published_at`, `updated_at`, `last_verified` branché sur le vrai clic humain `validated_at`, `summary`, `ai_disclosure`).
* **Interdiction d'injecter le bloc JSON-LD Schema.org dans le fichier `.md`** : cela doublerait le coût en tokens en répétant la FAQ et le bruit technique `@graph`. Le JSON-LD reste exclusivement dans le HTML. Les métadonnées métier spécifiques à un projet (prix, SIREN, ACF) s'ajoutent via le filtre `geoopt_markdown_frontmatter`.

---

## 4. Compatibilité Sites Statiques (SSG) & Périmètre des Contenus

### Pourquoi des URLs `.md` plutôt que `?format=markdown`
* Les générateurs de sites statiques (Simply Static, WP2Static, crawlers S3/CloudFront/Nginx) gèrent mal ou ignorent les query strings lors de l'écriture sur disque.
* `MarkdownNegotiation::get_md_permalink()` transforme `/ma-page/` en `/ma-page.md`, la page d'accueil `/` en `/index.md`, et les accueils traduites `/fr/` en `/fr/index.md` via `page_on_front` + traductions Polylang/WPML (sans faux positif sur les slugs courts type `/rh/` ; fallback `?format=markdown` uniquement si les permaliens WordPress ne sont pas activés).
* Grâce à `<link rel="alternate" type="text/markdown" href=".../ma-page.md" />` dans chaque `<head>` HTML et aux liens `.md` listés directement dans `/llms.txt`, tout crawler SSG découvre et exporte automatiquement l'intégralité des fichiers `.md` statiques.

### Périmètre exact des contenus pris en charge
* **Tous les `WP_Post` de types publics visibles (`Helper::get_viewable_post_types()`, hors `attachment`) :**
  * Sont éligibles à l'endpoint `.md` public (`VectorIndexer::is_publicly_indexable()`) et à la metabox `Aperçu Markdown IA (.md)` (dès lors qu'ils sont `publish`, sans mot de passe et non marqués `noindex` dans Yoast SEO), même s'ils ne sont pas cochés dans les réglages.
* **Rôle du réglage `post_types` (`Réglages -> Geo optimizer`) :**
  * Pilote à la fois **la synchronisation Vector DB S3** (`VectorIndexer::get_indexable_post_types()`, `VectorIndexer::is_indexable()`, tableau `Outils -> Geo optimizer`, hook `save_post` et `wp geoopt sync-s3`) et **l'assistant IA éditorial** dans l'admin (`Metabox` latérale, colonne `Listing` et metabox Debug des prompts).
* **Index `/llms.txt` :** fonctionne en **opt-in par page** (`_geo_include_in_llmstxt = '1'`, enregistré immédiatement en AJAX dans la metabox sans attendre la mise à jour du post) et reste un endpoint unique (pas de duplication/segmentation des traductions).
* **Exclusion volontaire des termes de taxonomie et pages d'archives :**
  * Le plugin ne génère **pas** de `.md` ni d'entrées Vector DB pour les archives ou taxonomies (évite la duplication superficielle dans les embeddings RAG, les pièges de pagination SSG et toute capture HTML dépendante du thème).
  * Si un site stocke du contenu éditorial hors `post_content` (champs ACF custom, pages d'options rattachées), l'enrichissement se fait dans le thème via les filtres du plugin.

---

## 5. Écosystème, Prompts, Données & Sécurité AWS

* **Dépendances écosystème assumées (état actuel) :**
  * **ACF Pro** (blocs `acf/*`, champs résumé et répéteur FAQ) & **Yoast SEO** (`_yoast_wpseo_*`, filtres `wpseo_schema_*`).
  * **Rendu Twig / Symfony (`Schema::process_block_data`) :** injecte `ai-disclosure`, `ai-provider`, `ai-model` dans `$parsed_block['attrs']['attributes']` pour les templates Twig du thème encapsulé (évolution prévue lors des futurs tests sur Bedrock natif).
* **Contrat des prompts (`prompt/*.txt`) :**
  * `summary.txt` (entrée max 15 000 car., `maxTokens: 400`) -> `retrieve()` (top 3, max 25 000 car./page reconstruit depuis WP) -> `main.txt` (`maxTokens: 1800`, JSON strict : `summary`, `faq`, `choices` affiché dans la metabox Debug IA, `discrepancies`, `seo_title`, `seo_description`).
  * `audit.txt` : compare HTML brut (max 40 000 car.) et Markdown avec liens (max 25 000 car.).
* **Sécurité & Performances AWS :**
  * Clés IAM chiffrées en **AES-256-CBC** (`LOGGED_IN_KEY . LOGGED_IN_SALT`) et masquées (`••••`) dans l'interface.
  * Préfixe S3 verrouillé sur `pages/` (en WordPress Multisite sur bucket partagé, les clés sont automatiquement préfixées par sous-site `pages/b<blog_id>-<idWP>-<libelle>.txt` afin d'éviter toute collision d'ID ou de purge entre blogs FR et EN, tout en respectant la politique IAM `pages/*`) ; métadonnées `.metadata.json` : `language`, `url`, `title`, `blog_id`.
  * `VectorIndexer::sync_post_to_s3()` compare le hash MD5 courant à `_geoopt_vector_hash` (aucun envoi S3 si inchangé).
  * `StartIngestionJob` regroupés via WP-Cron différé de 5 min (`geoopt_run_kb_ingestion_cron` + option `geoopt_kb_dirty`), replanifié automatiquement si un job est `STARTING`/`IN_PROGRESS`.
* **Inventaire des données & Endpoints AJAX (`nonce: geo-opt`) :**
  * **Options :** `geoopt_settings`, `geoopt_enabled`, `geoopt_{total,input,output}_tokens`, `geoopt_estimated_cost_usd`, `geoopt_generation_timing` (20 dernières durées pour estimer la barre de progression), `geoopt_kb_dirty`, `geoopt_last_ingestion_job`.
  * **Postmetas :** `geoopt_eval`, `_geoopt_hash`, `_geoopt_vector_hash`, `_geoopt_s3_key`, `_geoopt_vector_synced_at`, `geo_ai_disclosure_level` (posts & attachments), `_geo_custom_prompt`, `_geo_include_in_llmstxt`, `_geoopt_debug_prompts`.
  * **Transient :** `geo_opt_llmstxt_{blog_id}` (12h).
  * **AJAX :** `geo_opt_check_connection` & `geo_opt_vector_purge` (`manage_options`), `geo_opt_start_ingestion` & `geo_opt_ingestion_status` (`edit_others_posts`), `geo_opt_vector_batch` (`edit_others_posts` ou `edit_post` pour 1 seul post), `geo_opt_generate` / `geo_opt_validate` / `geo_opt_validate_exports` / `geo_opt_toggle_llmstxt` (`edit_post`).
* **Ergonomie (`src/Post.php`) :** rendu visuel direct du Markdown extrait (avec liens, compteur car./tokens, lien `.md`, accordéons source Markdown brute & HTML brut Gutenberg et bouton d'audit IA).
* **Tests CLI (`tests/`) :** suite autonome sans dépendance externe (`php tests/run.php` ou `composer test`) avec stubs WordPress en mémoire (`tests/wp-stubs.php`) et `Provider\TestProvider`, couvrant `ContentExtractor`, `VectorIndexer`, `Evaluation`, `TokenTracker`, `Helper`, `MarkdownNegotiation`, `Schema` et `Generation`.

---

## 6. Points d'Extension (Hooks & Filtres WordPress)

 Toujours privilégier ces filtres dans le code du thème/projet plutôt que de modifier le cœur du plugin :

* `geoopt_provider_instance` `(?ProviderInterface $provider, array $options)` : branche un autre provider LLM / Vector DB (Azure, OpenAI, Mistral, etc.).
* `geoopt_md_permalink` `(string $md_url, WP_Post $post, string $permalink)` : personnalise l'URL `.md` générée.
* `geoopt_is_markdown_eligible` `(bool $eligible, WP_Post $post)` : active/désactive l'exposition `.md` pour un contenu spécifique.
* `geoopt_clean_markdown` `(string $markdown, WP_Post $post, bool $include_reviewed_ai_blocks, bool $keep_links)` : enrichit ou modifie le Markdown extrait (ex. injection de champs ACF d'un CPT) pour **toutes** les sorties (Prompts, S3 et `.md`).
* `geoopt_markdown_frontmatter` `(array $meta, WP_Post $post)` : ajoute des clés YAML métier (`entity_type`, `price_range`, etc.) au frontmatter du `.md` public.
* `geoopt_markdown_document_body` `(string $body_md, WP_Post $post, array $meta)` : filtre uniquement le corps du fichier `.md` public sans impacter les prompts internes ni la Vector DB.
* `geoopt_markdown_document` `(string $document, WP_Post $post, array $meta)` : filtre le document `.md` complet assemblé.
* `geoopt_indexable_post_types` `(array $post_types)` : restreint ou étend la liste des `post_types` envoyés vers la Vector DB S3.
* `geoopt_tools_capability` `(string $capability)` : ajuste la permission requise pour accéder à `Outils -> Geo optimizer` (défaut : `edit_others_posts`).
