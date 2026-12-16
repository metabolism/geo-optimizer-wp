<?php

declare(strict_types=1);

namespace GeoOptimizer\Core\Content;

use GeoOptimizer\Core\Support\UrlNormalizer;
use League\HTMLToMarkdown\HtmlConverter;

/**
 * Pipeline unique de nettoyage sémantique DOM/XPath (WAI-ARIA) et conversion HTML vers Markdown.
 * Les classes d'accessibilité (`sr-only`, `visually-hidden`, `screen-reader-text`) sont conservées.
 */
final class HtmlToMarkdownCleaner
{
    public const XPATH_EXCLUDED_NODES =
        // 1. Balises HTML techniques, médias et formulaires
        '//script | //style | //svg | //canvas | //img | //video | //audio | //source | //track | ' .
        '//form | //button | //select | //datalist | //output | //dialog | //nav | //picture | //iframe | //object | //embed | //noscript | ' .
        // 2. Rôles WAI-ARIA purement UI / navigation / messages système
        '//*[@role="tablist"] | //*[@role="toolbar"] | //*[@role="menubar"] | //*[@role="menu"] | ' .
        '//*[@role="navigation"] | //*[@role="search"] | //*[@role="dialog"] | //*[@role="alertdialog"] | ' .
        '//*[@role="status"] | //*[@role="alert"] | //*[@role="tooltip"] | //*[@role="progressbar"] | //*[@role="scrollbar"] | //*[@role="timer"] | ' .
        // 3. Attributs de masquage & exclusion SEO / IA
        '//*[@aria-hidden="true"] | //*[@hidden] | //*[@inert] | //*[@data-llm-ignore] | //*[@data-nosnippet] | ' .
        // 4. Classes utilitaires d'exclusion explicite SEO / IA
        '//*[contains(concat(" ", normalize-space(@class), " "), " llm-ignore ")] | ' .
        '//*[contains(concat(" ", normalize-space(@class), " "), " no-index ")]';

    public static function clean(
        string $html,
        bool $keepLinks = false,
        string $baseUrl = '',
        bool $isSsl = true
    ): string {
        if (trim($html) === '') {
            return '';
        }

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        $xpath = new \DOMXPath($dom);

        // 0. Préserver le texte alternatif des images typographiques inline (class="text-to-image") avant suppression des <img>
        $inlineTextImages = $xpath->query('//img[contains(concat(" ", normalize-space(@class), " "), " text-to-image ") and normalize-space(@alt) != ""]');
        if ($inlineTextImages !== false) {
            foreach (iterator_to_array($inlineTextImages) as $img) {
                if ($img instanceof \DOMElement) {
                    $altText = trim($img->getAttribute('alt'));
                    $img->parentNode?->replaceChild($dom->createTextNode($altText), $img);
                }
            }
        }

        // 1. Suppression de tous les nœuds non éditoriaux, médias et contrôles ARIA
        $excludedNodes = $xpath->query(self::XPATH_EXCLUDED_NODES);
        if ($excludedNodes !== false) {
            foreach (iterator_to_array($excludedNodes) as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        // 2. Gestion des liens <a> selon la cible (Prompts/VectorDB vs .md public)
        $links = $xpath->query('//a');
        if ($links !== false) {
            foreach (iterator_to_array($links) as $anchor) {
                if (!($anchor instanceof \DOMElement)) {
                    continue;
                }

                $linkText = trim((string) preg_replace('/\s+/u', ' ', $anchor->textContent));
                if ($linkText === '') {
                    $anchor->parentNode?->removeChild($anchor);
                    continue;
                }

                $href      = trim($anchor->getAttribute('href'));
                $isUseless = ($href === '' || str_starts_with($href, '#') || (bool) preg_match('/^(javascript|vbscript|data):/i', $href));

                $blockChildren = $xpath->query('.//h1 | .//h2 | .//h3 | .//h4 | .//h5 | .//h6 | .//div | .//p | .//ul | .//ol | .//table | .//article | .//section', $anchor);
                $isBlockCard   = ($blockChildren !== false && $blockChildren->length > 0);

                if (!$keepLinks || $isUseless || $isBlockCard) {
                    while ($anchor->firstChild) {
                        $anchor->parentNode?->insertBefore($anchor->firstChild, $anchor);
                    }
                    $anchor->parentNode?->removeChild($anchor);
                    continue;
                }

                $anchor->setAttribute('href', UrlNormalizer::toAbsoluteUrl($href, $baseUrl, $isSsl));
            }
        }

        // 3. Séparation propre des balises <time>
        $timeNodes = $xpath->query('//time');
        if ($timeNodes !== false) {
            foreach (iterator_to_array($timeNodes) as $time) {
                $time->parentNode?->insertBefore($dom->createElement('br'), $time->nextSibling);
            }
        }

        $converter = new HtmlConverter([
            'suppress_errors' => true,
            'header_style'    => 'atx',
            'strip_tags'      => true,
            'hard_break'      => false,
            'list_item_style' => '-',
        ]);

        $savedHtml = (string) $dom->saveHTML();
        $markdown  = $converter->convert($savedHtml);
        $markdown  = str_replace('<?xml encoding="utf-8" ?>', '', $markdown);
        $markdown  = html_entity_decode($markdown, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $markdown  = (string) preg_replace('/[\x{00A0}\x{200B}-\x{200D}\x{FEFF}]/u', ' ', $markdown);
        $markdown  = (string) preg_replace('/[ \t]{2,}/', ' ', $markdown);
        $markdown  = (string) preg_replace('/^[ \t]+|[ \t]+$/m', '', $markdown);
        $markdown  = (string) preg_replace("/\n{3,}/", "\n\n", $markdown);

        return trim($markdown);
    }
}
