<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Rag;

use GeoOptimizer\Core\Contract\ProviderInterface;

final class HtmlAuditor
{
    private PromptLoader $promptLoader;

    public function __construct(
        private readonly ProviderInterface $provider,
        ?PromptLoader $promptLoader = null
    ) {
        $this->promptLoader = $promptLoader ?? new PromptLoader();
    }

    public function audit(string $rawHtml, string $markdownWithLinks): string
    {
        $prompt = $this->promptLoader->render('audit', [
            'raw_html' => mb_substr($rawHtml, 0, 40000),
            'markdown' => mb_substr($markdownWithLinks, 0, 25000),
        ]);

        $report = $this->provider->converse($prompt, [
            'maxTokens'   => 1500,
            'temperature' => 0.0,
        ]);

        return trim((string) $report);
    }
}
