# Instructions Système — GEO Optimizer Core (`metabolism/geo-optimizer-core`)

## Contexte obligatoire
Avant toute analyse ou modification sur ce dépôt, **lis impérativement `CONTEXT.md` à la racine**, qui constitue l'Architecture Decision Record (ADR) officiel du moteur partagé entre WordPress et Drupal.

## Garde-fous d'architecture (Non négociables)
- **Zéro couplage CMS :** N'introduis jamais d'appels, constantes ou classes propres à WordPress ou Drupal dans `GeoOptimizer\Core\`.
- **Zéro couplage Provider hors `src/Provider/` :** Les classes de `Config\`, `Contract\`, `Content\`, `Rag\` et `Support\` doivent rester **100 % agnostiques du fournisseur LLM / Vector DB** (pas de méthodes ou propriétés nommées `s3`, `aws`, `bedrock`, `azure` en dehors de l'implémentation `Provider\<Vendor>Provider`). Toute contrainte propre à un cloud (format de label/clé document, SDK tiers en lazy-load, options de stockage) va dans sa classe `Provider\*` derrière `ProviderInterface`.
- **PHP 8.2+ / `declare(strict_types=1)` / PSR-1 & PSR-4 stricts :** Une seule classe/interface par fichier sous `src/` (`GeoOptimizer\Core\`), code lisible pour un humain, *early returns*, méthodes courtes (SRP) et zéro duplication (DRY).
- **Sémantique HTML & Sobriété Markdown :** Aucune classe CSS métier dans `XPATH_EXCLUDED_NODES`, conservation de `.sr-only` / `.visually-hidden` / `.screen-reader-text`, et aucun JSON-LD dans les fichiers `.md`.
- **Lazy-loading des SDK Cloud :** Tout connecteur cloud (`AwsProvider`, futur `AzureProvider`...) ne doit charger son SDK qu'au premier appel réseau effectif, jamais à l'instanciation.

## Maintenance & Vérification
1. Mets systématiquement à jour `CONTEXT.md` (de façon concise) si un contrat, un provider ou une règle métier évolue.
2. Vérifie la syntaxe (`php -l`) et exécute `php tests/run.php` (`composer test`) après chaque modification.
