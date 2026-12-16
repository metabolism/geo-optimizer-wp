<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Rag;

final class PromptLoader
{
    private string $defaultPromptsDir;
    private ?string $overridePromptsDir;

    public function __construct(?string $overridePromptsDir = null)
    {
        $this->defaultPromptsDir  = dirname(__DIR__, 2) . '/prompts';
        $this->overridePromptsDir = $overridePromptsDir !== null ? rtrim($overridePromptsDir, '/\\') : null;
    }

    /**
     * @param array<string, string|int|float> $variables
     */
    public function render(string $name, array $variables = []): string
    {
        $cleanName = (string) preg_replace('/[^a-z0-9_-]/i', '', $name);
        if ($cleanName === '') {
            return '';
        }

        $filePath = null;
        if ($this->overridePromptsDir !== null) {
            $candidate = $this->overridePromptsDir . '/' . $cleanName . '.txt';
            if (is_file($candidate)) {
                $filePath = $candidate;
            }
        }

        if ($filePath === null) {
            $defaultCandidate = $this->defaultPromptsDir . '/' . $cleanName . '.txt';
            if (is_file($defaultCandidate)) {
                $filePath = $defaultCandidate;
            }
        }

        if ($filePath === null) {
            return '';
        }

        $prompt = (string) file_get_contents($filePath);

        foreach ($variables as $key => $value) {
            $prompt = str_replace('{' . $key . '}', (string) $value, $prompt);
        }

        return $prompt;
    }
}
