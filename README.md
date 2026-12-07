# GEO Optimizer (WordPress Plugin)

Plugin WordPress autonome d'optimisation **GEO (Generative Engine Optimization)** et d'indexation **RAG (Retrieval-Augmented Generation)**.

## Fonctionnalités principales

* **Génération éditoriale assistée par IA (RAG) :** Génération d'un bloc *Résumé* synthétique, d'une *FAQ* contextualisée, des métadonnées SEO (Yoast SEO) et détection des incohérences factuelles entre la page éditée et les contenus proches de la base vectorielle.
* **Synchronisation Vector DB & Stockage objet :** Export automatique au fil de l'eau (`save_post`, `wp_trash_post`, `before_delete_post`) des contenus publiés/indexables vers le stockage objet du provider (`pages/<idWP>-<libelle>.txt` + `.metadata.json`) et déclenchement regroupé de l'ingestion asynchrone via WP-Cron.
* **Outil d'initialisation & supervision (`Outils -> Geo optimizer`) :** Synchronisation initiale par lots AJAX sans timeout, déclenchement/suivi des jobs d'ingestion, compteur de documents indexés et commandes WP-CLI (`wp geoopt sync-s3`, `wp geoopt ingest`).
* **Suivi budgétaire en temps réel (Admin Bar) :** Affichage dans la barre d'administration WordPress (pour les éditeurs et administrateurs) du volume cumulé de tokens consommés (entrée/sortie) et du budget estimé en USD (`$`).
* **Validation humaine & conformité EU AI Act :** Mise en quarantaine automatique (`needs_review`) des blocs générés tant qu'un éditeur ne les a pas validés, et exposition des métadonnées `ai-disclosure` (balise `<meta>`, attributs HTML et graphe Schema.org / JSON-LD Yoast).
* **Route virtuelle `/llms.txt` :** Génération dynamique (mise en cache via transient 12h) listant les pages marquées `_geo_include_in_llmstxt = 1`.

## Prérequis & Installation

* PHP 8.1+ (avec extensions `dom`, `openssl`, `json`)
* WordPress 6.4+
* Composer (`composer install --no-dev`)
* Optionnel : ACF Pro (blocs Gutenberg Résumé / FAQ), Yoast SEO, WPML ou Polylang

## Configuration

1. Activez le plugin puis rendez-vous dans **Réglages -> Geo optimizer**.
2. Sélectionnez les types de publications (`post_types`) ciblés.
3. Renseignez les identifiants API du provider (région, clés chiffrées en base via AES-256-CBC, `Knowledge Base ID`, `Data Source ID`, bucket de transit et modèle LLM).
4. Mappez vos blocs ACF Résumé et FAQ ainsi que leurs positions d'insertion.

## Commandes WP-CLI

```bash
# Synchroniser les pages modifiées ou nouvelles vers le stockage objet
wp geoopt sync-s3

# Forcer la ré-écriture complète du corpus
wp geoopt sync-s3 --force

# Déclencher immédiatement un job d'ingestion de la Knowledge Base
wp geoopt ingest
```

## Licence

GPLv3 or later
