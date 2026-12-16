# GEO Optimizer Core (`metabolism/geo-optimizer-core`)

Moteur PHP 8.2+ **100 % agnostique du CMS (WordPress / Drupal) et du fournisseur LLM / Vector DB** (AWS Bedrock/S3, Azure OpenAI / Azure AI Search, OpenAI, Mistral...), dédié au **GEO (*Generative Engine Optimization*)**, au nettoyage **HTML / WAI-ARIA vers Markdown**, au standard **`llms.txt` (v2.1)** et à la conformité **EU AI Act**.

## Modules PSR-4 (`GeoOptimizer\Core\`)

* `Config\GeoConfig` : DTO immuable et agnostique (`providerId`, `providerName`, `model`, `style`, `siteNamespace`, `providerSettings`).
* `Contract\ProviderInterface` : Contrat générique multi-providers (`isVectorConfigured()`, `buildDocumentLabel()`, `upsertDocument()`, `deleteDocument()`, `purgeDocuments()`, `retrieve()`, `converse()`, `triggerSync()`, etc.).
* `Provider\ProviderFactory` : Instanciation découplée par identifiant (`aws`, `test`, et futurs `azure`, `openai`...).
* `Provider\AwsProvider` & `lib/aws/` : Connecteur AWS Bedrock & S3 encapsulant toutes les spécificités S3 (slugs 60 car., préfixes `pages/`, lazy-loading du SDK AWS isolé).
* `Provider\TestProvider` : Doublure en mémoire sans dépendance réseau.
* `Content\HtmlToMarkdownCleaner` : Pipeline unique DOM/XPath -> Markdown (`XPATH_EXCLUDED_NODES`, préservation des classes d'accessibilité `.sr-only` et images `.text-to-image`, dépliage des cartes `<a>`).
* `Content\FlatTextFormatter` : Formatage texte plat mono-ligne ponctué pour embeddings RAG (`buildFlatDocument`, `slugifyAscii`, `computePayload`).
* `Content\MarkdownDocumentBuilder` : Résolution des URLs `.md` statiques et assemblage Frontmatter YAML + corps Markdown.
* `Content\LlmsTxtBuilder` : Assembleur conforme à la spécification `llms.txt` v2.1.
* `Content\SchemaBuilder` : Construction du nœud JSON-LD `FAQPage`, enrichissement `WebPage`/`Article` (EU AI Act) et listes HTML `<ul>`.
* `Rag\PromptLoader`, `Rag\RagGenerator`, `Rag\HtmlAuditor` : Templates `prompts/*.txt`, workflow RAG en 2 étapes et audit sémantique HTML/Markdown.
* `Support\*` : `Crypto` (AES-256-CBC), `EvaluationCalculator`, `HttpAcceptNegotiator`, `TokenPricing` (Claude, Nova, GPT-4o / GPT-4.1), `UrlNormalizer`.

## Installation & Tests

```bash
composer install
composer install-aws   # Uniquement si le provider AWS est utilisé hors SDK global
composer test
```
