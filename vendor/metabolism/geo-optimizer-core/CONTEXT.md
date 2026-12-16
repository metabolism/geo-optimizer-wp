# CONTEXT.md — Architecture Decision Record (GEO Optimizer Core)

Document de référence (*System Context*) de **`metabolism/geo-optimizer-core`**, moteur métier partagé entre les adaptateurs **WordPress** (`metabolism/geo-optimizer`) et **Drupal 10/11** (`metabolism/geo-optimizer-drupal`).

---

## 1. Double Agnosticisme : Zéro Couplage CMS & Zéro Couplage Provider LLM

1. **Agnosticisme CMS absolu :**
   * Aucune fonction, constante ou classe issue de WordPress (`ABSPATH`, `get_option`, `WP_Post`, `apply_filters`) ou de Drupal (`Drupal::*`, `NodeInterface`) ne doit exister dans ce dépôt.
   * Les échanges passent exclusivement par `Config\GeoConfig`, `Contract\ProviderInterface` et des callbacks explicites (`$onTokenUsage`, `$freshDocumentResolver`).

2. **Agnosticisme Provider LLM / Vector DB (AWS, Azure, OpenAI, Mistral...) :**
   * **RÈGLE STRICTE :** Aucune classe hors `src/Provider/<Vendor>Provider.php` ne doit contenir de nommage, constante ou logique propre à un cloud particulier (pas de `S3`, `Bedrock`, `kbId`, `AzureSearch` dans `GeoConfig`, `FlatTextFormatter`, `RagGenerator` ou les adaptateurs CMS).
   * `Config\GeoConfig` ne porte que les réglages universels (`providerId`, `providerName`, `model`, `style`, `globalGuidelines`, `faqCount`, `siteNamespace`, `isRootLegacySite`, `prodHost`) et un tableau libre `providerSettings` lu uniquement par le provider concerné.
   * Chaque provider implémente ses propres contraintes de clés/identifiants via `ProviderInterface::buildDocumentLabel(string $rawTitle)` (ex: slug ASCII 60 car. dans `AwsProvider` pour les clés S3 ; clé safe/base64 dans un futur `AzureProvider` pour Azure AI Search) et expose `isVectorConfigured(): bool`.
   * `Provider\ProviderFactory::create(GeoConfig $config, ?Closure $onTokenUsage)` instancie le connecteur actif à partir de `providerId` (`aws`, `test`, puis `azure`, etc.) sans que les plugins CMS n'aient à importer `AwsProvider` directement.

3. **Clé d'entité générique (`$entityKey` + `siteNamespace`) pour Multisite & Multilingue :**
   * **WordPress :** `siteNamespace = "b{blog_id}-"` (ou `""` en monosite) et `entityKey = "{post_id}"`.
   * **Drupal 10/11 :** deux traductions partagent le même `nid`, l'adaptateur passe `entityKey = "{nid}-{langcode}"` (ex. `"42-fr"`, `"42-en"`).

4. **HTML sémantique & WAI-ARIA à la source (Zéro rustine CSS thème) :**
   * Interdiction d'ajouter des classes CSS propres à un thème dans `HtmlToMarkdownCleaner::XPATH_EXCLUDED_NODES`.
   * Les classes d'accessibilité (`sr-only`, `visually-hidden`, `screen-reader-text`) sont **conservées** pour enrichir le contexte textuel des agents IA et du RAG. Pour exclure un texte technique, poser `data-llm-ignore`, `data-nosnippet`, `.llm-ignore` ou `.no-index` dans le HTML.
   * `<img class="text-to-image" alt="Mot">` est remplacée par son `alt` avant suppression des médias `//img` ; les cartes cliquables `<a>` contenant des blocs sont dépliées sans lien et signalées par `Rag\HtmlAuditor`.

---

## 2. Triple Pipeline de Sortie

| Sortie | Appel Core | Blocs IA (Résumé/FAQ) | Liens `<a href>` | Raison d'être |
| :--- | :--- | :--- | :--- | :--- |
| **1. Prompts LLM internes** | `HtmlToMarkdownCleaner::clean($html, keepLinks: false)` | Exclus par le CMS | Dépliés (texte seul) | Évite l'auto-alimentation de l'IA, économise les tokens et empêche toute fuite d'URL locale. |
| **2. Document Vector DB** | `$provider->buildDocumentLabel(...)` + `FlatTextFormatter::computePayload(...)` | Inclus si validés humainement | Dépliés (texte seul) | Texte plat mono-ligne avec ponctuation finale garantie + métadonnées agnostiques (`language`, `url`, `title`, `entity_key`, `site_namespace`). |
| **3. Document `.md` public** | `HtmlToMarkdownCleaner::clean($html, keepLinks: true, baseUrl)` + `MarkdownDocumentBuilder::assemble(...)` | Inclus si validés humainement | Conservés en URLs absolues | Destiné aux agents IA externes et exports statiques (SSG) : Frontmatter YAML sobre (sans JSON-LD) + `# Titre` conditionnel. |

---

## 3. Cartographie des Modules (`src/`)

* **`Config\GeoConfig`** : Configuration universelle immuable + `providerSetting($key, $default)`.
* **`Contract\ProviderInterface`** : Contrat unique multi-cloud (`isVectorConfigured`, `buildDocumentLabel`, `upsertDocument`, `deleteDocument`, `purgeDocuments`, `retrieve`, `converse`, `triggerSync`, `getSyncStatus`, `countIndexedDocuments`, `checkConnection`, `getName`).
* **`Provider\ProviderFactory`** : Résolution centralisée du provider par `providerId`.
* **`Provider\AwsProvider` & `lib/aws/`** : Connecteur AWS Bedrock/S3 ; charge en lazy-loading `lib/aws/vendor/autoload.php` uniquement au premier appel réseau si `Aws\Sdk` n'est pas déjà présent.
* **`Provider\TestProvider`** : Connecteur simulé en mémoire pour les tests CLI.
* **`Content\*`** : `HtmlToMarkdownCleaner`, `FlatTextFormatter` (`stripHtmlPlain`, `slugifyAscii`, `buildFlatDocument`, `computePayload`), `MarkdownDocumentBuilder`, `LlmsTxtBuilder`, `SchemaBuilder`.
* **`Rag\*`** : `PromptLoader` (`prompts/{summary,main,audit}.txt`), `RagGenerator`, `HtmlAuditor`.
* **`Support\*`** : `Crypto` (AES-256-CBC), `EvaluationCalculator`, `HttpAcceptNegotiator`, `TokenPricing` (Claude, Nova, GPT-4o / GPT-4.1), `UrlNormalizer`.
