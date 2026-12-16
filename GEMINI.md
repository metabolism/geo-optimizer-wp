# Instructions Système — GEO Optimizer (Adaptateur WordPress)

## Contexte obligatoire
Avant toute analyse ou modification sur ce dépôt, **lis impérativement `CONTEXT.md` à la racine**. Ce plugin est un adaptateur WordPress léger branché sur **`metabolism/geo-optimizer-core`**.

## Garde-fous d'architecture (Non négociables)
- **Zéro duplication du Core :** Ne réécris jamais dans ce plugin une logique métier agnostique (XPath/Markdown, formatage texte plat, Frontmatter YAML, `llms.txt`, JSON-LD Schema.org, templates de prompts, orchestration RAG, tarification tokens, calcul de score, appels SDK cloud).
- **Agnosticisme Provider LLM / Vector DB :** N'importe aucun provider concret (`AwsProvider`, `AzureProvider`...) dans les services WordPress et n'utilise pas de nommage lié à un cloud spécifique (`s3`, `bedrock`, `azure`) dans les méthodes ou nouvelles clés de métadonnées. Passe systématiquement par `Plugin::get_provider()` (`ProviderInterface`), `Plugin::is_vector_configured()` et `ProviderFactory`.
- **PHP 8.2+ / PSR-1 & PSR-4 stricts :** Namespace `GeoOptimizer\` sous `src/`. Aucune exécution ni `new` hors `Plugin::boot()`. Code lisible, *early returns* et méthodes courtes.
- **Zéro CSS ou JS inline :** Interdiction des attributs `style="..."` et `onclick="..."` (seule exception : `.geo-unreviewed-*` dans `Review::admin_filter_unreviewed_block()` pour l'`<iframe>` Gutenberg). Styles dans `public/style.css` et JS en ES Modules Vanilla (`public/js/*.js`).

## Maintenance & Vérification
1. Mets immédiatement à jour `CONTEXT.md` (de façon concise) si un hook `geoopt_*`, une option/postmeta ou un endpoint AJAX évolue.
2. Vérifie `php -l` sur les fichiers modifiés et lance `php tests/run.php` (`composer test`).
