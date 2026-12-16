<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Config;

/**
 * Configuration générique et immuable du moteur GEO Optimizer (agnostique du provider LLM / Vector DB).
 * Les paramètres spécifiques à un cloud (AWS, Azure, OpenAI, Mistral...) sont passés au constructeur
 * du provider concerné ou dans `$providerSettings`.
 */
final class GeoConfig
{
    /**
     * @param array<string, mixed> $providerSettings Paramètres spécifiques au provider actif (ex: aws, azure...).
     */
    public function __construct(
        public readonly string $providerId = 'aws',
        public readonly string $providerName = 'AWS Bedrock',
        public readonly string $model = 'eu.anthropic.claude-sonnet-4-6',
        public readonly string $style = 'ton clair, professionnel et synthétique',
        public readonly string $globalGuidelines = '',
        public readonly int $faqCount = 4,
        public readonly string $siteNamespace = '',
        public readonly bool $isRootLegacySite = false,
        public readonly string $prodHost = '',
        public readonly array $providerSettings = [],
    ) {
    }

    /**
     * Récupère une option spécifique au provider actif avec valeur par défaut.
     */
    public function providerSetting(string $key, mixed $default = null): mixed
    {
        return $this->providerSettings[$key] ?? $default;
    }
}
