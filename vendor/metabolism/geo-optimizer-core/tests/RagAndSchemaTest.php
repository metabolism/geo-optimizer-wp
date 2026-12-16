<?php

declare(strict_types=1);

use GeoOptimizer\Core\Config\GeoConfig;
use GeoOptimizer\Core\Content\SchemaBuilder;
use GeoOptimizer\Core\Provider\TestProvider;
use GeoOptimizer\Core\Rag\RagGenerator;

CoreTestRunner::run('RagGenerator: exécute le pipeline RAG en 2 étapes avec résolution fraîche multi-CMS', function (): void {
    $provider                  = new TestProvider();
    $provider->siteNamespace   = 'b1-';
    $provider->retrieveResults = [
        [
            'entity_key'     => '99',
            'site_namespace' => 'b1-',
            'title'          => 'Titre indexé Vector DB',
            'url'            => 'https://example.com/flotte/',
            'language'       => 'fr',
            'metadata'       => [],
            'text'           => 'Extrait Vector DB fallback',
        ],
    ];
    $provider->mainResponse = [
        'summary'         => ['Flotte de <strong>1 200 bus</strong> zéro émission.'],
        'faq'             => [['question' => 'Quelle part électrique ?', 'answer' => 'Plus de 60 % de la flotte.']],
        'choices'         => 'Synthèse axée sur le parc.',
        'discrepancies'   => '',
        'seo_title'       => 'Mobilité Zéro Émission',
        'seo_description' => 'Découvrez notre flotte décarbonée.',
    ];

    $config    = new GeoConfig(providerId: 'test', model: 'gpt-4.1', siteNamespace: 'b1-');
    $generator = new RagGenerator($provider);

    $result = $generator->generate(
        [
            'entity_key' => '10',
            'title'      => 'Engagements climat',
            'url'        => 'https://example.com/climat/',
            'language'   => 'fr',
            'brand'      => 'Transdev',
            'markdown'   => 'Nos engagements pour décarboner les transports publics.',
        ],
        $config,
        static fn (array $passage): ?array => $passage['entity_key'] === '99'
            ? [
                'entity_key' => '99',
                'title'      => 'Flotte fraîche CMS',
                'url'        => 'https://example.com/flotte/',
                'markdown'   => 'Markdown complet reconstruit depuis le CMS hôte.',
            ]
            : null
    );

    CoreTestRunner::assertSame(1, $result['debug']['passages_count']);
    CoreTestRunner::assertContains('Markdown complet reconstruit depuis le CMS hôte.', $result['debug']['main_prompt']);
    CoreTestRunner::assertSame('Mobilité Zéro Émission', $result['response']['seo_title']);
});

CoreTestRunner::run('SchemaBuilder: construit FAQPage JSON-LD et enrichit WebPage (EU AI Act)', function (): void {
    $faqNode = SchemaBuilder::buildFaqNode(
        'https://example.com/faq/',
        [['question' => 'Quel réseau ?', 'answer' => 'Plus de 50 réseaux urbains.']],
        'Azure OpenAI',
        'gpt-4.1'
    );

    CoreTestRunner::assertSame('FAQPage', $faqNode['@type'] ?? '');
    CoreTestRunner::assertSame('Azure OpenAI', $faqNode['contributor']['name'] ?? '');

    $enriched = SchemaBuilder::enrichWebPageSchema(
        ['@type' => 'WebPage'],
        'ai-assisted',
        ['has_summary' => true, 'needs_review' => false, 'provider' => 'Azure OpenAI', 'model' => 'gpt-4.1']
    );

    CoreTestRunner::assertSame('Human Supervised and Verified', $enriched['creativeWorkStatus']);
    CoreTestRunner::assertSame('ai-assisted', $enriched['additionalProperty'][0]['value']);
});
