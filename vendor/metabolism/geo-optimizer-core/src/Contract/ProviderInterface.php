<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Contract;

/**
 * Contrat générique de fournisseur LLM & Vector DB (compatible AWS Bedrock/S3, Azure AI Search/OpenAI, etc.).
 *
 * `$entityKey` désigne l'identifiant unique du document au sein du site courant :
 * - WordPress : `"142"`
 * - Drupal    : `"42-fr"` ou `"42-en"` (nid + langcode)
 */
interface ProviderInterface
{
    /**
     * Indique si le stockage / index vectoriel du provider est suffisamment configuré pour synchroniser des documents.
     */
    public function isVectorConfigured(): bool;

    /**
     * Génère l'identifiant / slug de document adapté aux contraintes du provider
     * (ex: slug ASCII 60 car. pour une clé S3 AWS, clé base64/safe-key pour Azure AI Search, etc.).
     */
    public function buildDocumentLabel(string $rawTitle): string;

    /**
     * Vide le stockage vectoriel par lots paginés (`$scope = 'site'` ou `'all'`).
     *
     * @return array{deleted: int, next_token: string|null}
     */
    public function purgeDocuments(?string $nextToken = null, string $scope = 'site'): array;

    /**
     * Recherche sémantique dans la Vector DB filtrée par langue et excluant l'URL cible.
     *
     * @return array<int, array{
     *     entity_key: string,
     *     site_namespace: string,
     *     title: string,
     *     url: string,
     *     language: string,
     *     metadata: array<string, mixed>,
     *     text: string
     * }>
     */
    public function retrieve(string $filterUrl, string $language, string $summary, int $numberOfResults = 3): array;

    /**
     * Génère une réponse LLM à partir d'un prompt texte.
     */
    public function converse(
        string $prompt,
        array $inferenceConfig = [],
        string $systemPrompt = '',
        bool $decodeJson = false
    ): string|array;

    /**
     * Dépose ou met à jour un document et ses métadonnées dans l'index vectoriel du provider.
     * Retourne la clé/URI technique du document stocké.
     */
    public function upsertDocument(string $entityKey, string $label, string $content, array $metadata): string;

    /**
     * Supprime un document de l'index vectoriel du provider.
     */
    public function deleteDocument(string $entityKey): int;

    /**
     * Déclenche une synchronisation/ingestion asynchrone de l'index vectoriel (ou no-op si temps réel comme Azure AI Search).
     */
    public function triggerSync(): array;

    /**
     * Retourne l'état détaillé du dernier job d'ingestion (ou null si non applicable).
     */
    public function getSyncStatus(): ?array;

    /**
     * Retourne le nombre total de documents actuellement indexés dans la base vectorielle.
     */
    public function countIndexedDocuments(): ?int;

    /**
     * Vérifie la validité de la connexion API et du modèle configuré.
     */
    public function checkConnection(): bool;

    /**
     * Nom lisible du provider (ex: `AWS Bedrock`, `Azure OpenAI`).
     */
    public function getName(): string;
}
