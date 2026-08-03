<?php

declare(strict_types=1);

namespace ElasticSender;

use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

/**
 * Turns raw HTML templates into ready-to-send bodies.
 *
 *  - inlineCss():  runs ONCE at campaign-creation time. Moves <style> rules to
 *    inline style="" attributes so email clients (which strip <head>/<style>)
 *    render correctly.
 *  - render():     runs per recipient at send time. Substitutes {tags} and is
 *    intentionally cheap (no DOM parsing).
 *
 * Tag syntax is {tag_name}. Values come from the recipient's merge fields plus
 * the always-available {email}, {name}, {unsubscribe_url} and {unsubscribe_email}.
 */
final class TemplateRenderer
{
    /**
     * Inline CSS declared in <style> blocks into element style attributes.
     * Falls back to the untouched HTML if the optional library is unavailable,
     * so the pipeline degrades gracefully rather than fataling.
     */
    public static function inlineCss(string $html): string
    {
        if (!class_exists(CssToInlineStyles::class)) {
            return $html;
        }
        return (new CssToInlineStyles())->convert($html);
    }

    /**
     * Replace {tags} in a template with per-recipient values.
     *
     * @param array<string,scalar|null> $fields Merge fields for this recipient.
     */
    public static function render(string $template, array $fields): string
    {
        $replacements = [];
        foreach ($fields as $key => $value) {
            $replacements['{' . $key . '}'] = self::stringifyValue($value);
        }

        $rendered = strtr($template, $replacements);

        // Neutralise any tags the caller did not supply a value for, so raw
        // "{something}" placeholders never leak into a delivered email.
        return preg_replace('/\{[a-zA-Z0-9_]+\}/', '', $rendered) ?? $rendered;
    }

    /**
     * Derive a reasonable plaintext alternative from an HTML body. Only used
     * when a campaign has no explicit text template.
     */
    public static function htmlToText(string $html): string
    {
        // Drop invisible content, convert breaks/paragraphs to newlines, strip tags.
        $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        $text = preg_replace('#<br\s*/?>#i', "\n", $text) ?? $text;
        $text = preg_replace('#</(p|div|tr|h[1-6]|li)>#i', "\n", $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Collapse runs of blank lines / trailing whitespace.
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        return trim($text);
    }

    /** @param scalar|null $value */
    private static function stringifyValue($value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return (string) $value;
    }
}
