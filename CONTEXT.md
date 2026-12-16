# CONTEXT.md — Architecture Decision Record (GEO Optimizer — Adaptateur WordPress)

Ce dépôt contient **exclusivement la couche d'adaptation WordPress** (`GeoOptimizer\`) branchée sur le moteur métier agnostique **`metabolism/geo-optimizer-core`** (`GeoOptimizer\Core\`), partagé avec l'adaptateur Drupal 10/11.

---

## 1. Frontière Core vs Adaptateur WordPress & Agnosticisme Provider

1. **Agnosticisme du fournisseur LLM / Vector DB (prêt pour AWS, Azure, OpenAI...) :**
   * L'adaptateur WordPress n'importe **aucun** provider concret (`AwsProvider`, futur `AzureProvider`...) : il passe par `Core\Provider\ProviderFactory::create()` et le contrat `Core\Contract\ProviderInterface` (`isVectorConfigured()`, `buildDocumentLabel()`, `upsertDocument()`, `deleteDocument()`, `purgeDocuments()`, `retrieve()`, `converse()`).
   * `Service\VectorIndexer` utilise exclusivement des méthodes et métadonnées agnostiques (`build_flat_document()`, `build_document_label()`, `sync_post()`, `remove_post()`, `_geoopt_vector_key`, `wp geoopt sync`).
   * L'écran `Settings.php` conserve provisoirement les champs de configuration AWS Bedrock actuels sans changement d'UI ; `Plugin::get_core_config()` les transmet dans `GeoConfig::$providerSettings` (filtrable via `geoopt_provider_settings`) afin que l'ajout futur d'un sélecteur de provider (ex: Azure) ne nécessite aucune refonte des services du plugin.

2. **Logique déléguée à `metabolism/geo-optimizer-core` (ne jamais dupliquer ici) :**
   * Nettoyage DOM/XPath -> Markdown (`Core\Content\HtmlToMarkdownCleaner`, conservant `.sr-only`, `.visually-hidden`, `.screen-reader-text` et `.text-to-image`).
   * Formatage texte plat mono-ligne et hash MD5 (`Core\Content\FlatTextFormatter`).
   * URLs `.md`, Frontmatter YAML sobre (sans JSON-LD) et assemblage (`Core\Content\MarkdownDocumentBuilder`), index `/llms.txt` v2.1 (`Core\Content\LlmsTxtBuilder`) et négociation HTTP `Accept` (`Core\Support\HttpAcceptNegotiator`).
   * Schémas JSON-LD `FAQPage`, enrichissement `WebPage`/`Article` EU AI Act et listes HTML `<ul>` (`Core\Content\SchemaBuilder`).
   * Templates `prompts/*.txt` (`Core\Rag\PromptLoader`), workflow RAG en 2 appels (`Core\Rag\RagGenerator`) et audit sémantique HTML/Markdown (`Core\Rag\HtmlAuditor`).
   * Providers cloud (`ProviderFactory`, `AwsProvider` + `lib/aws/`, `TestProvider`), chiffrement AES-256-CBC (`Crypto`), score GEO (`EvaluationCalculator`), tarification multi-modèles (`TokenPricing`) et URLs (`UrlNormalizer`).

3. **Responsabilités propres à ce plugin WordPress (`src/`) :**
   * `geo-optimizer.php`, `Plugin.php` & `src/functions.php` (`get_md_permalink`, `get_the_md_content`, `get_geo_evaluation`).
   * `Service\ContentExtractor` : rendu Gutenberg (`has_blocks()` / `render_block()` / `the_content`) sous garde `is_rendering_export()`.
   * `Service\Evaluation` & `Service\TokenTracker` : persistance WordPress (`geoopt_eval`, `_geoopt_hash` ; `geoopt_*_tokens`).
   * `Service\VectorIndexer` : éligibilité Vector DB (`is_indexable` sur les `post_types` cochés) vs `.md` public (`is_publicly_indexable` sur tous les types visibles), hooks `save_post` / `delete_post`, WP-Cron, AJAX et WP-CLI (`wp geoopt sync`, `wp geoopt ingest`).
   * `Generation`, `Review`, `MarkdownNegotiation`, `LlmsTxt`, `Schema`, `Media`, `Settings`, `Tools`, `Metabox`, `Post`, `Listing`.

---

## 2. Isolation Composer (Symfony) & Multisite

* **Zéro conflit Symfony en front :** `composer.json` ne requiert que `metabolism/geo-optimizer-core`. Les SDK cloud (comme `lib/aws/` dans le Core) sont chargés en lazy-loading par le provider actif uniquement en back-office, cron ou CLI.
* **Multisite :** `Plugin::get_core_config()` définit `siteNamespace = "b{blog_id}-"` (et `isRootLegacySite = true` sur le blog #1), isolant les documents et les purges par sous-site (`scope = 'site'`) tout en permettant au Super-Admin (`manage_network`) une purge globale (`scope = 'all'`).

---

## 3. Filtres d'Extension WordPress (`geoopt_*`)

* `geoopt_provider_instance` `(?ProviderInterface $provider, array $options)`
* `geoopt_provider_settings` `(array $provider_settings, mixed $options)`
* `geoopt_md_permalink` `(string $md_url, WP_Post $post, string $permalink)`
* `geoopt_is_markdown_eligible` `(bool $eligible, WP_Post $post)`
* `geoopt_clean_markdown` `(string $markdown, WP_Post $post, bool $include_reviewed_ai_blocks, bool $keep_links)`
* `geoopt_markdown_frontmatter` `(array $meta, WP_Post $post)`
* `geoopt_markdown_document_body` `(string $body_md, WP_Post $post, array $meta)`
* `geoopt_markdown_document` `(string $document, WP_Post $post, array $meta)`
* `geoopt_indexable_post_types` `(array $post_types)`
* `geoopt_tools_capability` `(string $capability)`
