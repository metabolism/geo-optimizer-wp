<?php

declare(strict_types=1);

use GeoOptimizer\Core\Config\GeoConfig;
use GeoOptimizer\Core\Content\FlatTextFormatter;
use GeoOptimizer\Core\Content\HtmlToMarkdownCleaner;
use GeoOptimizer\Core\Content\LlmsTxtBuilder;
use GeoOptimizer\Core\Content\MarkdownDocumentBuilder;
use GeoOptimizer\Core\Provider\AwsProvider;

CoreTestRunner::run('HtmlToMarkdownCleaner: exclut UI/ARIA/llm-ignore, préserve sr-only et img.text-to-image', function (): void {
    $html = <<<'HTML'
<section>
  <h2>Présentation</h2>
  <p>La société <img class="text-to-image" src="/logo.png" alt="Transdev"> opère 50 réseaux.</p>
  <a href="/rapport.pdf"><svg></svg><span class="sr-only">Télécharger le rapport 2026</span></a>
  <button type="button">Envoyer un message</button>
  <nav role="navigation"><a href="/menu">Menu</a></nav>
  <div data-llm-ignore="true">Texte ignoré</div>
  <span class="llm-ignore">Note interne ignorée</span>
  <script>alert("xss");</script>
</section>
HTML;

    $md = HtmlToMarkdownCleaner::clean($html, true, 'https://example.com');

    CoreTestRunner::assertContains('## Présentation', $md);
    CoreTestRunner::assertContains('La société Transdev opère 50 réseaux.', $md);
    CoreTestRunner::assertContains('[Télécharger le rapport 2026](https://example.com/rapport.pdf)', $md);
    CoreTestRunner::assertNotContains('Envoyer un message', $md);
    CoreTestRunner::assertNotContains('Menu', $md);
    CoreTestRunner::assertNotContains('Texte ignoré', $md);
    CoreTestRunner::assertNotContains('Note interne ignorée', $md);
    CoreTestRunner::assertNotContains('alert', $md);
});

CoreTestRunner::run('HtmlToMarkdownCleaner: déplie les cartes <a> englobantes et absolutise les liens', function (): void {
    $html = <<<'HTML'
<p>Consultez <a href="/nos-offres/">nos offres</a> et <a href="#ancre">haut de page</a>.</p>
<a href="/actualite/1"><article><h3>Titre carte</h3><p>Extrait carte</p></article></a>
HTML;

    $mdNoLinks = HtmlToMarkdownCleaner::clean($html, false, 'https://example.com');
    CoreTestRunner::assertContains('Consultez nos offres et haut de page.', $mdNoLinks);
    CoreTestRunner::assertNotContains('https://example.com/nos-offres/', $mdNoLinks);

    $mdWithLinks = HtmlToMarkdownCleaner::clean($html, true, 'https://example.com/en');
    CoreTestRunner::assertContains('[nos offres](https://example.com/en/nos-offres/)', $mdWithLinks);
    CoreTestRunner::assertNotContains('(#ancre)', $mdWithLinks);
    CoreTestRunner::assertContains('### Titre carte', $mdWithLinks);
    CoreTestRunner::assertNotContains('[### Titre carte]', $mdWithLinks);
});

CoreTestRunner::run('FlatTextFormatter & Provider::buildDocumentLabel: formatage agnostique et label délégué au provider', function (): void {
    $awsProvider = new AwsProvider(new GeoConfig(providerId: 'aws'));
    CoreTestRunner::assertSame('a-propos-de-l-ile-de-france', $awsProvider->buildDocumentLabel("À propos de l'Île-de-France !"));
    CoreTestRunner::assertSame('page', $awsProvider->buildDocumentLabel('***'));

    $built = FlatTextFormatter::buildFlatDocument(
        'Mobilité <strong>urbaine</strong>',
        "## Chiffres clés\n\nPlus de 120 lignes actives",
        'Résumé court'
    );

    CoreTestRunner::assertSame('Mobilité urbaine', $built['title']);
    CoreTestRunner::assertContains("Mobilité urbaine\n\nExcerpt: Résumé court\nChiffres clés. Plus de 120 lignes actives.", $built['content']);
});

CoreTestRunner::run('MarkdownDocumentBuilder & LlmsTxtBuilder: résolvent les URLs .md et assemblent YAML + llms.txt', function (): void {
    CoreTestRunner::assertSame('https://example.com/index.md', MarkdownDocumentBuilder::resolveMarkdownUrl('https://example.com/', true));
    CoreTestRunner::assertSame('https://example.com/en/index.md', MarkdownDocumentBuilder::resolveMarkdownUrl('https://example.com/en/', true));
    CoreTestRunner::assertSame('https://example.com/rh.md', MarkdownDocumentBuilder::resolveMarkdownUrl('https://example.com/rh/', false));
    CoreTestRunner::assertSame('https://example.com/contact.md', MarkdownDocumentBuilder::resolveMarkdownUrl('https://example.com/contact.html', false));

    $meta = MarkdownDocumentBuilder::buildFrontmatterMeta(
        'Rapport annuel',
        'https://example.com/rapport/',
        'Transdev',
        'fr',
        '2026-01-10T10:00:00+00:00',
        '2026-02-15T12:00:00+00:00',
        'Synthèse annuelle',
        '2026-03-01T09:00:00+00:00',
        false,
        'ai-assisted'
    );
    $doc = MarkdownDocumentBuilder::assemble('Rapport annuel', 'Contenu vérifié.', $meta);
    CoreTestRunner::assertContains('last_verified: "2026-03-01T09:00:00+00:00"', $doc);
    CoreTestRunner::assertContains('ai_disclosure: "ai-assisted"', $doc);
    CoreTestRunner::assertContains("# Rapport annuel\n\nContenu vérifié.", $doc);

    $llms = LlmsTxtBuilder::build('Site Démo', 'Mobilité durable', 'https://example.com', [
        'Pages' => [
            ['title' => 'Accueil', 'url' => 'https://example.com/index.md', 'description' => 'Portail groupe'],
        ],
    ]);
    CoreTestRunner::assertContains("# Site Démo\n\n> Mobilité durable\n\nBase URL: https://example.com", $llms);
    CoreTestRunner::assertContains('- [Accueil](https://example.com/index.md): Portail groupe', $llms);
});
