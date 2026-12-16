<?php

declare(strict_types=1);

use GeoOptimizer\Core\Config\GeoConfig;
use GeoOptimizer\Core\Provider\ProviderFactory;
use GeoOptimizer\Core\Support\Crypto;
use GeoOptimizer\Core\Support\EvaluationCalculator;
use GeoOptimizer\Core\Support\HttpAcceptNegotiator;
use GeoOptimizer\Core\Support\TokenPricing;
use GeoOptimizer\Core\Support\UrlNormalizer;

CoreTestRunner::run('Support & ProviderFactory: Crypto, EvaluationCalculator, TokenPricing (Claude & GPT), ProviderFactory', function (): void {
    $cipher = Crypto::encrypt('SECRET_API_KEY', 'cms-salt-key');
    CoreTestRunner::assertTrue($cipher !== '' && $cipher !== 'SECRET_API_KEY');
    CoreTestRunner::assertSame('SECRET_API_KEY', Crypto::decrypt($cipher, 'cms-salt-key'));
    CoreTestRunner::assertSame('', Crypto::decrypt($cipher, 'wrong-salt'));

    $fullEval = EvaluationCalculator::normalize([
        'has_summary'      => true,
        'has_faq'          => true,
        'has_discrepancy'  => false,
        'is_outdated'      => false,
        'needs_review'     => false,
        'has_seo_title'    => true,
        'has_seo_metadesc' => true,
    ]);
    CoreTestRunner::assertSame('green', EvaluationCalculator::getColorCode($fullEval['score']));
    CoreTestRunner::assertSame([], EvaluationCalculator::getIssues($fullEval));

    CoreTestRunner::assertSame(3.5, TokenPricing::calculateCallCost(1_000_000, 500_000, 'claude-haiku'));
    CoreTestRunner::assertSame(6.0, TokenPricing::calculateCallCost(1_000_000, 500_000, 'gpt-4.1'));
    CoreTestRunner::assertSame('1.50M', TokenPricing::formatCompact(1_500_000));

    CoreTestRunner::assertTrue(HttpAcceptNegotiator::prefersMarkdown('text/markdown;q=0.9, text/html;q=0.8'));
    CoreTestRunner::assertFalse(HttpAcceptNegotiator::prefersMarkdown('text/html,application/xhtml+xml,text/markdown;q=0.5'));

    CoreTestRunner::assertSame(
        'https://www.prod.com/en/contact/',
        UrlNormalizer::normalizeProdUrl('https://local.test/en/contact/', 'https://local.test/en/', 'www.prod.com')
    );

    $provider = ProviderFactory::create(new GeoConfig(providerId: 'test'));
    $label    = $provider->buildDocumentLabel('Contact Équipe');
    $frKey    = $provider->upsertDocument('42-fr', $label, 'Bonjour', ['language' => 'fr']);
    $enKey    = $provider->upsertDocument('42-en', $label, 'Hello', ['language' => 'en']);
    CoreTestRunner::assertSame('docs/42-fr-contact-equipe.txt', $frKey);
    CoreTestRunner::assertSame('docs/42-en-contact-equipe.txt', $enKey);
    CoreTestRunner::assertSame(2, $provider->countIndexedDocuments());
});
