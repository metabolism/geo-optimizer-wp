<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Provider;

use GeoOptimizer\Core\Content\FlatTextFormatter;
use GeoOptimizer\Core\Contract\ProviderInterface;

class TestProvider implements ProviderInterface
{
    public array|string $summaryResponse = 'Résumé dense simulé pour RAG.';
    public array $mainResponse = [];
    public array $retrieveResults = [];
    public bool $connectionOk = true;
    public bool $vectorConfigured = true;
    public string $siteNamespace = '';

    /** @var array<string, array{content: string, metadata: array<string, mixed>}> */
    public array $documents = [];

    public function isVectorConfigured(): bool
    {
        return $this->vectorConfigured;
    }

    public function buildDocumentLabel(string $rawTitle): string
    {
        return FlatTextFormatter::slugifyAscii($rawTitle, 60, 'page');
    }

    public function purgeDocuments(?string $nextToken = null, string $scope = 'site'): array
    {
        if ($scope === 'all' || $this->siteNamespace === '') {
            $deleted         = count($this->documents);
            $this->documents = [];
            return ['deleted' => $deleted, 'next_token' => null];
        }

        $ns      = str_ends_with($this->siteNamespace, '-') ? $this->siteNamespace : $this->siteNamespace . '-';
        $prefix  = 'docs/' . $ns;
        $deleted = 0;

        foreach (array_keys($this->documents) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->documents[$key]);
                $deleted++;
            }
        }

        return ['deleted' => $deleted, 'next_token' => null];
    }

    public function retrieve(string $filterUrl, string $language, string $summary, int $numberOfResults = 3): array
    {
        return array_slice($this->retrieveResults, 0, $numberOfResults);
    }

    public function converse(
        string $prompt,
        array $inferenceConfig = [],
        string $systemPrompt = '',
        bool $decodeJson = false
    ): string|array {
        if ($decodeJson) {
            return $this->mainResponse;
        }

        return is_string($this->summaryResponse)
            ? $this->summaryResponse
            : (string) json_encode($this->summaryResponse);
    }

    public function upsertDocument(string $entityKey, string $label, string $content, array $metadata): string
    {
        $ns        = $this->siteNamespace !== '' && !str_ends_with($this->siteNamespace, '-')
            ? $this->siteNamespace . '-'
            : $this->siteNamespace;
        $safeLabel = $label !== '' ? $label : $this->buildDocumentLabel((string) ($metadata['title'] ?? ''));
        $key       = "docs/{$ns}{$entityKey}-{$safeLabel}.txt";

        $this->documents[$key] = [
            'content'  => $content,
            'metadata' => $metadata,
        ];

        return $key;
    }

    public function deleteDocument(string $entityKey): int
    {
        $ns      = $this->siteNamespace !== '' && !str_ends_with($this->siteNamespace, '-')
            ? $this->siteNamespace . '-'
            : $this->siteNamespace;
        $prefix  = 'docs/' . $ns . $entityKey . '-';
        $deleted = 0;

        foreach (array_keys($this->documents) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->documents[$key]);
                $deleted++;
            }
        }

        return $deleted;
    }

    public function triggerSync(): array
    {
        return ['started' => false];
    }

    public function getSyncStatus(): ?array
    {
        return null;
    }

    public function countIndexedDocuments(): ?int
    {
        return count($this->documents);
    }

    public function checkConnection(): bool
    {
        return $this->connectionOk;
    }

    public function getName(): string
    {
        return 'TestProvider';
    }
}
