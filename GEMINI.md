# Instructions Système — GEO Optimizer (WordPress Plugin)

## Contexte obligatoire
Avant toute analyse, modification ou proposition de code sur ce dépôt, **lis impérativement `CONTEXT.md` à la racine**, qui fait office d'Architecture Decision Record (ADR) officiel du projet.

## Standards d'architecture (Non négociables)
- **PHP 8.1+ / PSR-1 & PSR-4 stricts :** Toutes les classes résident dans `src/` sous le namespace `GeoOptimizer\`. Aucune exécution ni instanciation (`new`) en bas des fichiers de classe ; l'orchestration passe exclusivement par `GeoOptimizer\Plugin::boot()`.
- **Modularité & Taille des fichiers (SRP) :** Pas de fichiers ou de classes monolithiques. Dès qu'une classe ou un module grossit ou cumule plusieurs responsabilités, extrais la logique dans un `Service\*` ou une nouvelle classe dédiée. Respecte le découpage établi (`Service\ContentExtractor`, `Service\Evaluation`, `Service\TokenTracker`, `Service\VectorIndexer`, `Provider\ProviderInterface`) sans transformer `GeoOptimizer\Helper` en classe fourre-tout.
- **Zéro CSS ou JS inline :** Il est strictement interdit d'écrire des attributs `style="..."`, `onclick="..."` ou d'utiliser `.style.*` directement (hors variables CSS `--geo-*`). Tous les styles vont dans `public/style.css` (classes d'état `.is-*`, variables CSS `--geo-*`) et les événements dans `public/script.js` + `public/js/*.js` (ES Modules Vanilla JS). **Seule exception admise :** les conteneurs `.geo-unreviewed-*` injectés dans les blocs Gutenberg par `Review::admin_filter_unreviewed_block()`, car l'éditeur Gutenberg rend les blocs dans une `<iframe>` où `public/style.css` n'est pas chargé.

## Style de code & Patterns du projet
- **Lisibilité avant la concision artificielle :** Écris du code clair et lisible par un humain. Interdiction des raccourcis illisibles (ternaires imbriqués, one-liners denses, expressions cryptiques). Privilégie les *early returns*, des fonctions courtes et des noms explicites.
- **DRY & Réutilisation :** Vérifie toujours si une fonction/méthode existe déjà avant d'écrire du code. Préfère faire évoluer proprement une fonction existante plutôt que dupliquer une logique métier.
- **Convention JS (ES Modules Vanilla, sans jQuery) :** `public/script.js` (`type="module"`) orchestre les modules `public/js/*.js` via `fetch`/`async-await` et `postAjax()` (`public/js/api.js`). Préfixe systématiquement par `$` toute variable contenant un nœud DOM (`$btn`, `$box`, `$checkbox`). Échappe toute chaîne dynamique insérée en HTML via `escapeHtml()`, utilise les classes d'état (`.is-visible`, `.is-valid`...) et désactive les boutons pendant les appels AJAX.
- **Patterns WordPress / PHP du dépôt :**
  - Garde `if (!defined('ABSPATH')) { exit; }` en tête de chaque fichier PHP et typage strict PHP 8.1+ (`: void`, `: array`, `: string`, `: bool`, `match`).
  - Hooks enregistrés par méthodes nommées (`[$this, 'method']`), jamais de grosses closures anonymes dans les hooks.
  - Endpoints AJAX : `check_ajax_referer('geo-opt', 'nonce')` + `current_user_can(...)` + `wp_send_json_success()` / `wp_send_json_error(['message' => ...], $status)`.
  - Sécurité & résilience : sanitization en entrée / escaping en sortie systématiques, `$wpdb->prepare()` pour le SQL, `try / finally` pour restaurer les états globaux (`$GLOBALS['post']`, `$rendering_export`), et `try / catch (\Throwable)` + `error_log('[GEOOPT ...]')` sur les hooks `save_post` / synchros distantes pour ne jamais bloquer l'édition WordPress.

## Règles Métier GEO, Markdown & Sémantique HTML
- **Ne jamais masquer un défaut HTML du thème dans le plugin :** N'ajoute aucun sélecteur métier ou rustine DOM dans `ContentExtractor::XPATH_EXCLUDED_NODES` pour rattraper un composant mal intégré (ex: faux lien `<a role="button" href="#">`, carte entière englobée dans un `<a>`, métadonnées placées avant leur `<hX>`). Ces anomalies doivent remonter dans l'audit IA pour être corrigées dans le HTML/CSS du thème (*Stretched Link*, ordre DOM + `order: -1`, vraies balises `<button>`, `data-llm-ignore` ou rôles WAI-ARIA standards).
- **Sobriété en tokens des exports `.md` :** Pas de JSON-LD Schema.org dans les fichiers `.md` publics (le JSON-LD reste dans le HTML). Frontmatter YAML sobre et factuel.
- **Compatibilité Sites Statiques (SSG) :** Conserve toujours des URLs physiques en `.md` (`/page.md`, `/index.md`, `/fr/index.md`) sans query strings (hors fallback permaliens désactivés).
- **Extensibilité par Hooks :** Tout besoin spécifique à un projet client (champs ACF hors `post_content`, métadonnées métier custom, pages d'options) doit passer par les filtres WordPress `geoopt_*` documentés dans `CONTEXT.md` plutôt que par une modification en dur du cœur du plugin.

## Maintenance de la documentation (Obligatoire)
- **Synchronisation continue :** Dès qu'une décision d'architecture, un hook `geoopt_*`, une option/meta, un endpoint AJAX ou une dépendance change, mets immédiatement à jour `CONTEXT.md` (et `GEMINI.md` si une règle évolue).
- **Sobriété du contexte :** Garde `CONTEXT.md` concis et structuré (tableaux, listes denses, zéro redondance). Si une section grossit, résume-la plutôt que d'empiler du texte afin d'éviter la saturation de contexte.

## Vérification avant validation d'une tâche
1. Vérifie qu'aucun `style=` ou `onclick=` n'a été introduit dans `src/` (hors exception `.geo-unreviewed-*` dans `Review.php`) ou `public/script.js` / `public/js/`.
2. Lance `php -l` sur les fichiers PHP modifiés et exécute la suite CLI (`php tests/run.php` ou `composer test`).
3. Si une classe a été ajoutée ou déplacée dans `src/`, rappelle ou exécute `composer dump-autoload -o`.
4. Assure-toi que les 3 sorties de `ContentExtractor` conservent leur contrat (Prompts LLM = sans blocs IA ni liens ; S3 `.txt` = blocs IA validés, sans liens, mono-ligne ; `.md` public = blocs IA validés + liens absolus conservés).
