# Contexte Technique — GEO Optimizer

Document de référence pour la maintenance et l'évolution du plugin **GEO Optimizer**.

## 1. Périmètre des réglages `post_types` vs Exposition globale

* **Cocher un type de contenu dans `Réglages -> Geo optimizer`** active uniquement l'assistant éditorial dans la barre latérale (`GEOOPT_Metabox`), la colonne de score (`GEOOPT_Listing`) et le panneau de debug des prompts (`GEOOPT_Post`).
* **Tous les types de contenus publics visibles (`GEOOPT_Helper::get_viewable_post_types()`)** bénéficient automatiquement de :
  * L'exposition Markdown publique (`.md` + `Accept: text/markdown` + `<link rel="alternate" type="text/markdown">`) ;
  * La metabox d'aperçu et d'audit IA des exports (`Aperçu des exports IA`) ;
  * L'éligibilité à l'indexation Vector DB S3 (`GEOOPT_Vector_Indexer::is_indexable()`).

## 2. Pipeline unifié de nettoyage (`GEOOPT_Helper`)

`GEOOPT_Helper::get_rendered_html()` rend les blocs Gutenberg sous garde `is_rendering_export() === true` (empêchant l'injection de bannières éditeur ou d'attributs front pendant l'extraction), puis `to_markdown($html, $keep_links)` applique une source unique de règles XPath (`XPATH_EXCLUDED_NODES`) :
1. **Prompts LLM (`$include_reviewed_ai_blocks = false, $keep_links = false`) :** Blocs IA toujours exclus, liens dépliés sans URLs, médias retirés (hors `<img class="text-to-image" alt="...">` remplacés par leur texte).
2. **Vector DB S3 (`build_kb_flat_txt()` -> `$include_reviewed_ai_blocks = true, $keep_links = false`) :** Blocs IA inclus uniquement après validation humaine (`needs_review = false`), conversion en texte plat sur une seule ligne avec ponctuation de fin de bloc intelligente.
3. **Document `.md` public (`GEOOPT_Markdown_Negotiation::render_post_markdown()` -> `$include_reviewed_ai_blocks = true, $keep_links = true`) :** Frontmatter YAML normalisé + H1 (ajouté uniquement si absent du corps) + liens éditoriaux absolus conservés (`[Texte](URL)`).
