<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Provider;

use GeoOptimizer\Core\Config\GeoConfig;
use GeoOptimizer\Core\Contract\ProviderInterface;

/**
 * Fabrique agnostique de providers LLM / Vector DB à partir de `GeoConfig::$providerId`.
 * Facilite l'ajout futur de `AzureProvider`, `OpenAiProvider`, `MistralProvider`, etc.
 */
final class ProviderFactory
{
    /**
     * @param (\Closure(int $inputTokens, int $outputTokens, int $totalTokens, string $modelId): void)|null $onTokenUsage
     */
    public static function create(GeoConfig $config, ?\Closure $onTokenUsage = null): ProviderInterface
    {
        return match (strtolower(trim($config->providerId))) {
            'test'  => self::createTestProvider($config),
            'aws', 'bedrock', 'aws_bedrock', '' => new AwsProvider($config, $onTokenUsage),
            default => throw new \InvalidArgumentException(sprintf(
                'Provider GEO Optimizer inconnu : "%s".',
                $config->providerId
            )),
        };
    }

    private static function createTestProvider(GeoConfig $config): TestProvider
    {
        $provider                = new TestProvider();
        $provider->siteNamespace = $config->siteNamespace;

        return $provider;
    }
}
