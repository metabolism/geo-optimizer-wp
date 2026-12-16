<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Provider;

use Aws\BedrockAgent\BedrockAgentClient;
use Aws\BedrockAgentRuntime\BedrockAgentRuntimeClient;
use Aws\BedrockRuntime\BedrockRuntimeClient;
use Aws\CommandPool;
use Aws\S3\S3Client;
use Aws\Sdk;
use GeoOptimizer\Core\Config\GeoConfig;
use GeoOptimizer\Core\Content\FlatTextFormatter;
use GeoOptimizer\Core\Contract\ProviderInterface;

/**
 * Implémentation AWS (S3 + Bedrock Agent + Bedrock Agent Runtime + Bedrock Runtime Converse).
 * Contient toute la logique spécifique à S3/Bedrock (nommage des clés S3, préfixes, SDK AWS en lazy-load).
 */
class AwsProvider implements ProviderInterface
{
    private ?BedrockAgentRuntimeClient $bedrockAgentRuntimeClient = null;
    private ?BedrockRuntimeClient $bedrockRuntimeClient = null;
    private ?BedrockAgentClient $bedrockAgentClient = null;
    private ?S3Client $s3Client = null;

    public function __construct(
        private readonly GeoConfig $config,
        private readonly ?\Closure $onTokenUsage = null
    ) {

        $this->ensureAwsSdkLoaded();
    }

    public function isVectorConfigured(): bool
    {
        return $this->getBucket() !== ''
            && $this->getKbId() !== ''
            && $this->getDsId() !== '';
    }

    /**
     * Génère le libellé ASCII normalisé (max 60 car., fallback `page`) exigé par le format de clé S3 `pages/[ns-]<id>-<label>.txt`.
     */
    public function buildDocumentLabel(string $rawTitle): string
    {
        return FlatTextFormatter::slugifyAscii($rawTitle, 60, 'page');
    }

    public function purgeDocuments(?string $nextToken = null, string $scope = 'site'): array
    {
        $bucket = $this->getBucket();
        if ($bucket === '') {
            throw new \RuntimeException('Nom du bucket S3 manquant dans la configuration.');
        }

        $basePrefix = $this->normalizedBasePrefix();
        $sitePrefix = $this->siteObjectPrefix();
        $hasSiteNs  = ($sitePrefix !== $basePrefix);
        $isRootSite = $this->config->isRootLegacySite;

        $scanBase = ($scope === 'all') || !$hasSiteNs || $isRootSite;
        $prefix   = $scanBase ? $basePrefix : $sitePrefix;

        $shouldDelete = static function (string $key) use ($scope, $basePrefix, $sitePrefix, $hasSiteNs, $isRootSite): bool {
            if ($key === '' || $key === $basePrefix || $key === $sitePrefix) {
                return false;
            }
            if ($scope === 'all' || !$hasSiteNs) {
                return true;
            }
            if (str_starts_with($key, $sitePrefix)) {
                return true;
            }
            if ($isRootSite) {
                $relative = substr($key, strlen($basePrefix));
                return !preg_match('/^[a-z]+\d+-/i', $relative);
            }
            return false;
        };

        $s3       = $this->getS3Client();
        $commands = [];
        $token    = ($nextToken !== null && $nextToken !== '' && $nextToken !== 'continue') ? $nextToken : null;
        $hasMore  = false;

        do {
            $params = [
                'Bucket'  => $bucket,
                'Prefix'  => $prefix,
                'MaxKeys' => 250,
            ];
            if ($token !== null) {
                $params['ContinuationToken'] = $token;
            }

            $list = $s3->listObjectsV2($params);
            foreach ($list['Contents'] ?? [] as $obj) {
                $key = (string) ($obj['Key'] ?? '');
                if ($shouldDelete($key)) {
                    $commands[] = $s3->getCommand('DeleteObject', [
                        'Bucket' => $bucket,
                        'Key'    => $key,
                    ]);
                    if (count($commands) >= 200) {
                        $hasMore = true;
                        break 2;
                    }
                }
            }

            $isTruncated = !empty($list['IsTruncated']);
            $token       = $isTruncated ? ($list['NextContinuationToken'] ?? null) : null;
        } while ($token !== null);

        if (empty($commands)) {
            return ['deleted' => 0, 'next_token' => null];
        }

        $errors  = [];
        $deleted = 0;

        $pool = new CommandPool($s3, $commands, [
            'concurrency' => 25,
            'fulfilled'   => static function () use (&$deleted): void {
                $deleted++;
            },
            'rejected'    => static function (mixed $reason) use (&$errors): void {
                $errors[] = $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason;
            },
        ]);
        $pool->promise()->wait();

        if (!empty($errors)) {
            throw new \RuntimeException('Erreur suppression S3 : ' . $errors[0]);
        }

        $next = ($hasMore || $token !== null) ? ($token ?: 'continue') : null;

        return [
            'deleted'    => $deleted,
            'next_token' => $next,
        ];
    }

    public function retrieve(string $filterUrl, string $language, string $summary, int $numberOfResults = 3): array
    {
        $relatedContext = [];
        $agentRuntime   = $this->getBedrockAgentRuntimeClient();
        $queryText      = mb_substr($summary, 0, 900);

        $retrieveResponse = $agentRuntime->retrieve([
            'knowledgeBaseId'        => $this->getKbId(),
            'retrievalQuery'         => ['text' => $queryText],
            'retrievalConfiguration' => [
                'managedSearchConfiguration' => [
                    'numberOfResults'    => $numberOfResults,
                    'rerankingModelType' => 'NONE',
                    'filter'             => [
                        'andAll' => [
                            ['equals'    => ['key' => 'language', 'value' => $language]],
                            ['notEquals' => ['key' => 'url', 'value' => $filterUrl]],
                        ],
                    ],
                ],
            ],
        ]);

        foreach ($retrieveResponse['retrievalResults'] ?? [] as $res) {
            $meta          = (array) ($res['metadata'] ?? []);
            $s3Uri         = (string) ($res['location']['s3Location']['uri'] ?? '');
            $entityKey     = (string) ($meta['entity_key'] ?? '');
            $siteNamespace = (string) ($meta['site_namespace'] ?? '');

            if ($entityKey === '' && !empty($meta['blog_id'])) {
                $siteNamespace = 'b' . (int) $meta['blog_id'] . '-';
            }

            if ($entityKey === '' && $s3Uri !== '') {
                if (preg_match('#/(?:([a-z]+\d+-))?(\d+(?:-[a-z]{2})?)-[^/]+\.txt$#i', $s3Uri, $matches)) {
                    if ($matches[1] !== '' && $siteNamespace === '') {
                        $siteNamespace = $matches[1];
                    }
                    $entityKey = $matches[2];
                }
            }

            $relatedContext[] = [
                'entity_key'     => $entityKey,
                'site_namespace' => $siteNamespace,
                'title'          => (string) ($meta['title'] ?? 'Source liée'),
                'url'            => (string) ($meta['url'] ?? ''),
                'language'       => (string) ($meta['language'] ?? $language),
                'metadata'       => $meta,
                'text'           => (string) ($res['content']['text'] ?? ''),
            ];
        }

        return $relatedContext;
    }

    public function upsertDocument(string $entityKey, string $label, string $content, array $metadata): string
    {
        $bucket     = $this->getBucket();
        $sitePrefix = $this->siteObjectPrefix();
        $basePrefix = $this->normalizedBasePrefix();

        if ($bucket === '') {
            throw new \RuntimeException('Nom du bucket S3 manquant dans la configuration.');
        }

        $safeLabel    = $label !== '' ? $label : $this->buildDocumentLabel((string) ($metadata['title'] ?? ''));
        $s3           = $this->getS3Client();
        $txtKey       = "{$sitePrefix}{$entityKey}-{$safeLabel}.txt";
        $metaKey      = "{$txtKey}.metadata.json";
        $entityPrefix = "{$sitePrefix}{$entityKey}-";

        $existing = $s3->listObjectsV2([
            'Bucket' => $bucket,
            'Prefix' => $entityPrefix,
        ]);

        foreach ($existing['Contents'] ?? [] as $obj) {
            $objKey = (string) ($obj['Key'] ?? '');
            if ($objKey !== '' && !in_array($objKey, [$txtKey, $metaKey], true)) {
                $s3->deleteObject([
                    'Bucket' => $bucket,
                    'Key'    => $objKey,
                ]);
            }
        }

        if ($this->config->isRootLegacySite && $sitePrefix !== $basePrefix) {
            $legacyPrefix = "{$basePrefix}{$entityKey}-";
            $legacyList   = $s3->listObjectsV2([
                'Bucket' => $bucket,
                'Prefix' => $legacyPrefix,
            ]);
            foreach ($legacyList['Contents'] ?? [] as $obj) {
                $objKey = (string) ($obj['Key'] ?? '');
                if ($objKey !== '') {
                    $s3->deleteObject([
                        'Bucket' => $bucket,
                        'Key'    => $objKey,
                    ]);
                }
            }
        }

        $s3->putObject([
            'Bucket'      => $bucket,
            'Key'         => $txtKey,
            'Body'        => $content,
            'ContentType' => 'text/plain; charset=utf-8',
        ]);

        $attributes = [
            'language'   => (string) ($metadata['language'] ?? 'fr'),
            'url'        => (string) ($metadata['url'] ?? ''),
            'title'      => (string) ($metadata['title'] ?? ''),
            'entity_key' => $entityKey,
        ];

        if ($this->config->siteNamespace !== '') {
            $attributes['site_namespace'] = $this->config->siteNamespace;
        }

        foreach ($metadata as $metaName => $metaVal) {
            if (!isset($attributes[$metaName]) && is_scalar($metaVal) && (string) $metaVal !== '') {
                $attributes[(string) $metaName] = (string) $metaVal;
            }
        }

        $metaPayload = (string) json_encode(
            ['metadataAttributes' => $attributes],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );

        $s3->putObject([
            'Bucket'      => $bucket,
            'Key'         => $metaKey,
            'Body'        => $metaPayload,
            'ContentType' => 'application/json; charset=utf-8',
        ]);

        return $txtKey;
    }

    public function deleteDocument(string $entityKey): int
    {
        $bucket     = $this->getBucket();
        $sitePrefix = $this->siteObjectPrefix();
        $basePrefix = $this->normalizedBasePrefix();

        if ($bucket === '' || $entityKey === '') {
            return 0;
        }

        $s3       = $this->getS3Client();
        $prefixes = ["{$sitePrefix}{$entityKey}-"];

        if ($this->config->isRootLegacySite && $sitePrefix !== $basePrefix) {
            $prefixes[] = "{$basePrefix}{$entityKey}-";
        }

        $deleted = 0;
        foreach ($prefixes as $entityPrefix) {
            $existing = $s3->listObjectsV2([
                'Bucket' => $bucket,
                'Prefix' => $entityPrefix,
            ]);

            foreach ($existing['Contents'] ?? [] as $obj) {
                $objKey = (string) ($obj['Key'] ?? '');
                if ($objKey !== '') {
                    $s3->deleteObject([
                        'Bucket' => $bucket,
                        'Key'    => $objKey,
                    ]);
                    $deleted++;
                }
            }
        }

        return $deleted;
    }

    public function triggerSync(): array
    {
        $kbId = $this->getKbId();
        $dsId = $this->getDsId();

        if ($kbId === '' || $dsId === '') {
            throw new \RuntimeException('Knowledge Base ID ou Data Source ID manquant.');
        }

        $latest = $this->getSyncStatus();
        if ($latest !== null && in_array($latest['status'], ['STARTING', 'IN_PROGRESS'], true)) {
            return [
                'started' => false,
                'reason'  => 'already_running',
                'job'     => $latest,
            ];
        }

        $client = $this->getBedrockAgentClient();
        $res    = $client->startIngestionJob([
            'knowledgeBaseId' => $kbId,
            'dataSourceId'    => $dsId,
            'description'     => 'GEO Optimizer sync',
        ]);

        return [
            'started' => true,
            'job'     => $this->formatIngestionJob((array) ($res['ingestionJob'] ?? [])),
        ];
    }

    public function getSyncStatus(): ?array
    {
        $kbId = $this->getKbId();
        $dsId = $this->getDsId();

        if ($kbId === '' || $dsId === '') {
            return null;
        }

        $client = $this->getBedrockAgentClient();
        $list   = $client->listIngestionJobs([
            'knowledgeBaseId' => $kbId,
            'dataSourceId'    => $dsId,
            'maxResults'      => 1,
            'sortBy'          => [
                'attribute' => 'STARTED_AT',
                'order'     => 'DESCENDING',
            ],
        ]);

        $summary = $list['ingestionJobSummaries'][0] ?? null;
        if (!$summary) {
            return null;
        }

        $detail = $client->getIngestionJob([
            'knowledgeBaseId' => $kbId,
            'dataSourceId'    => $dsId,
            'ingestionJobId'  => $summary['ingestionJobId'],
        ]);

        return $this->formatIngestionJob((array) ($detail['ingestionJob'] ?? $summary));
    }

    public function countIndexedDocuments(): ?int
    {
        $kbId = $this->getKbId();
        $dsId = $this->getDsId();

        if ($kbId === '' || $dsId === '') {
            return null;
        }

        $client    = $this->getBedrockAgentClient();
        $count     = 0;
        $nextToken = null;

        do {
            $args = [
                'knowledgeBaseId' => $kbId,
                'dataSourceId'    => $dsId,
                'maxResults'      => 100,
            ];
            if ($nextToken !== null) {
                $args['nextToken'] = $nextToken;
            }

            $res       = $client->listKnowledgeBaseDocuments($args);
            $count    += count($res['documentDetails'] ?? []);
            $nextToken = $res['nextToken'] ?? null;
        } while ($nextToken !== null);

        return $count;
    }

    public function converse(
        string $prompt,
        array $inferenceConfig = [],
        string $systemPrompt = '',
        bool $decodeJson = false
    ): array|string {
        if (empty($inferenceConfig)) {
            $inferenceConfig = ['maxTokens' => 1, 'temperature' => 0.0];
        }

        $runtime = $this->getBedrockRuntimeClient();
        $modelId = $this->config->model !== '' ? $this->config->model : 'eu.anthropic.claude-sonnet-4-6';

        $args = [
            'modelId'         => $modelId,
            'messages'        => [['role' => 'user', 'content' => [['text' => $prompt]]]],
            'inferenceConfig' => $inferenceConfig,
        ];

        if ($systemPrompt !== '') {
            $args['system'] = [['text' => $systemPrompt]];
        }

        $output = $runtime->converse($args);

        $inputTokens  = (int) ($output['usage']['inputTokens'] ?? 0);
        $outputTokens = (int) ($output['usage']['outputTokens'] ?? 0);
        $totalTokens  = (int) ($output['usage']['totalTokens'] ?? ($inputTokens + $outputTokens));

        if ($this->onTokenUsage !== null) {
            ($this->onTokenUsage)($inputTokens, $outputTokens, $totalTokens, $modelId);
        }

        $text = (string) ($output['output']['message']['content'][0]['text'] ?? '');

        if ($decodeJson) {
            $cleanJson = (string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($text));
            $decoded   = json_decode($cleanJson, true);
            return is_array($decoded) ? $decoded : [];
        }

        return $text;
    }

    public function checkConnection(): bool
    {
        return (bool) $this->converse('ping');
    }

    public function getName(): string
    {
        return 'AWS Bedrock';
    }

    private function getBucket(): string
    {
        return trim((string) $this->config->providerSetting('s3_bucket', ''));
    }

    private function getKbId(): string
    {
        return trim((string) $this->config->providerSetting('kb_id', ''));
    }

    private function getDsId(): string
    {
        return trim((string) $this->config->providerSetting('ds_id', ''));
    }

    private function normalizedBasePrefix(): string
    {
        $raw     = (string) $this->config->providerSetting('s3_prefix', 'pages/');
        $trimmed = trim($raw, '/');
        return $trimmed !== '' ? $trimmed . '/' : 'pages/';
    }

    private function siteObjectPrefix(): string
    {
        $base = $this->normalizedBasePrefix();
        $ns   = trim($this->config->siteNamespace);

        if ($ns === '') {
            return $base;
        }

        if (!str_ends_with($ns, '-')) {
            $ns .= '-';
        }

        return $base . $ns;
    }

    /**
     * Charge en lazy-loading l'autoloader AWS isolé dans `lib/aws/vendor/autoload.php` du Core
     * (uniquement si `Aws\Sdk` n'est pas déjà fourni par le `vendor/` global du projet hôte).
     */
    private function ensureAwsSdkLoaded(): void
    {
        if (class_exists(Sdk::class)) {
            return;
        }

        $isolatedAutoload = dirname(__DIR__, 2) . '/lib/aws/vendor/autoload.php';
        if (is_file($isolatedAutoload)) {
            require_once $isolatedAutoload;
        }

        if (!class_exists(Sdk::class)) {
            throw new \RuntimeException('SDK AWS manquant (exécutez `composer install-aws` dans geo-optimizer-core ou installez aws/aws-sdk-php).');
        }
    }

    private function getClientArguments(): array
    {
        $accessKey = trim((string) $this->config->providerSetting('aws_access_key_id', ''));
        $secretKey = trim((string) $this->config->providerSetting('aws_secret_access_key', ''));
        $region    = trim((string) $this->config->providerSetting('aws_region', 'eu-west-1')) ?: 'eu-west-1';

        if ($accessKey === '' || $secretKey === '') {
            throw new \RuntimeException('Identifiants AWS non renseignés.');
        }

        return [
            'region'      => $region,
            'version'     => 'latest',
            'http'        => ['timeout' => 60, 'connect_timeout' => 10],
            'retries'     => ['mode' => 'adaptive', 'max_attempts' => 4],
            'credentials' => [
                'key'    => $accessKey,
                'secret' => $secretKey,
            ],
        ];
    }

    private function getBedrockRuntimeClient(): BedrockRuntimeClient
    {
        if ($this->bedrockRuntimeClient === null) {
            $this->bedrockRuntimeClient = new BedrockRuntimeClient($this->getClientArguments());
        }
        return $this->bedrockRuntimeClient;
    }

    private function getBedrockAgentRuntimeClient(): BedrockAgentRuntimeClient
    {
        if ($this->bedrockAgentRuntimeClient === null) {
            $this->bedrockAgentRuntimeClient = new BedrockAgentRuntimeClient($this->getClientArguments());
        }
        return $this->bedrockAgentRuntimeClient;
    }

    private function getBedrockAgentClient(): BedrockAgentClient
    {
        if ($this->bedrockAgentClient === null) {
            $this->bedrockAgentClient = new BedrockAgentClient($this->getClientArguments());
        }
        return $this->bedrockAgentClient;
    }

    private function getS3Client(): S3Client
    {
        if ($this->s3Client === null) {
            $this->s3Client = new S3Client($this->getClientArguments());
        }
        return $this->s3Client;
    }

    private function formatIngestionJob(array $job): array
    {
        $stats = (array) ($job['statistics'] ?? []);

        return [
            'id'               => (string) ($job['ingestionJobId'] ?? ''),
            'status'           => (string) ($job['status'] ?? 'UNKNOWN'),
            'started_at'       => isset($job['startedAt']) ? (string) $job['startedAt'] : '',
            'updated_at'       => isset($job['updatedAt']) ? (string) $job['updatedAt'] : '',
            'scanned'          => (int) ($stats['numberOfDocumentsScanned'] ?? 0),
            'indexed_new'      => (int) ($stats['numberOfNewDocumentsIndexed'] ?? 0),
            'indexed_modified' => (int) ($stats['numberOfModifiedDocumentsIndexed'] ?? 0),
            'deleted'          => (int) ($stats['numberOfDocumentsDeleted'] ?? 0),
            'failed'           => (int) ($stats['numberOfDocumentsFailed'] ?? 0),
            'failure_reasons'  => (array) ($job['failureReasons'] ?? []),
        ];
    }
}
