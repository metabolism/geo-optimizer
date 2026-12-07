# Contexte Technique — GEO Optimizer

Document de référence pour la maintenance et l'évolution du plugin **GEO Optimizer**.

## 1. Architecture générale

* **Autonomie WordPress :** Le plugin n'a aucune dépendance externe (ni Symfony, ni scraper tiers). WordPress est l'unique source de vérité (*Single Source of Truth*).
* **Abstraction Provider (`GEOOPT_Provider`) :**
  * `includes/provider/provider.php` définit le contrat générique (`retrieve`, `converse`, `upsert_page`, `delete_page`, `trigger_sync`, `get_sync_status`, `count_indexed_documents`, `check_connection_handler`).
  * `includes/provider/aws.php` implémente ce contrat pour AWS (S3 + Bedrock Agent Runtime + Bedrock Runtime).
  * `GEOOPT::get_provider()` instancie le provider actif et expose le filtre `geoopt_provider_instance` pour brancher un autre backend (ex: Azure AI Search + Azure OpenAI) sans modifier la logique métier.

## 2. Double pipeline de contenu (Markdown LLM vs Texte brut Vector DB)

* **Pour les prompts LLM (`GEOOPT_Helper::get_clean_markdown($post)`) :**
  * Rend les blocs Gutenberg en excluant les blocs Résumé et FAQ du plugin, supprime les éléments non éditoriaux (`<script>`, `<style>`, `<nav>`, `sr-only`, `data-llm-ignore`, etc.) via `DOMDocument` + `XPath`, puis convertit en Markdown structuré via `League\HTMLToMarkdown\HtmlConverter`.
  * Lors du `retrieve()`, le provider renvoie le `post_id` WordPress associé à chaque passage trouvé ; `GEOOPT_Generation` reconstruit alors le Markdown propre directement depuis WordPress pour les pages proches.
* **Pour l'indexation Vector DB (`GEOOPT_Helper::build_kb_flat_txt($post)`) :**
  * Génère un fichier `.txt` UTF-8 à plat (titre en ligne 1, ligne vide, `Excerpt: ...` optionnel, puis texte brut décodé sur une seule ligne) accompagné d'un fichier `.txt.metadata.json` contenant strictement `{ "metadataAttributes": { "language", "url", "title" } }`.
  * Nommage des objets : `pages/<idWP>-<libelle>.txt` où `<libelle>` est dérivé du titre (ASCII sans accents, minuscules, non-alphanumérique remplacé par `-`, tronqué à 60 caractères). Si le titre change, les anciens fichiers `pages/<idWP>-*` sont supprimés avant écriture.

## 3. Cycle de vie, quotas et WP-Cron

* `GEOOPT_Vector_Indexer` écoute `save_post` (priorité 30, après sauvegarde de la metabox en priorité 20), `wp_trash_post` et `before_delete_post`.
* Un hash MD5 (`_geoopt_vector_hash`) évite toute ré-écriture S3 si le contenu et les métadonnées sont identiques.
* Les déclenchements d'ingestion (`trigger_sync()`) sont regroupés via WP-Cron (`geoopt_run_kb_ingestion_cron`, délai de 5 min) et vérifient qu'aucun job n'est déjà `STARTING` ou `IN_PROGRESS` afin de préserver les quotas du modèle d'embedding.

## 4. Permissions & Suivi budgétaire

* **Éditeurs (`edit_posts` / `edit_others_posts`) :** Accès à la metabox d'édition, à la validation de relecture, à la synchro unitaire/par lots dans `Outils -> Geo optimizer` et à l'indicateur de consommation tokens + budget estimé (`$`) dans la barre d'administration WordPress (`admin_bar_menu`).
* **Administrateurs (`manage_options`) :** Accès exclusif à `Réglages -> Geo optimizer` (identifiants IAM chiffrés en AES-256-CBC via `LOGGED_IN_KEY` / `LOGGED_IN_SALT`).
