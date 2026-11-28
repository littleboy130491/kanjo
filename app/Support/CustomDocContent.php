<?php

namespace App\Support;

use App\Enums\ContentFormat;
use Illuminate\Support\Str;
use League\HTMLToMarkdown\HtmlConverter;

/**
 * Converts and renders custom document content, which is stored either as rich text HTML
 * (edited with the Tiptap-based rich editor) or as Markdown source.
 */
class CustomDocContent
{
    public static function toHtml(?string $value, ContentFormat $format): string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return '';
        }

        $html = $format === ContentFormat::MARKDOWN
            ? self::markdownToHtml($value)
            : $value;

        return RichTextHtmlNormalizer::normalize($html);
    }

    public static function markdownToHtml(?string $markdown): string
    {
        $markdown = trim((string) $markdown);

        return $markdown === '' ? '' : trim(Str::markdown($markdown));
    }

    public static function htmlToMarkdown(?string $html): string
    {
        $html = trim((string) $html);

        if (RichTextHtmlNormalizer::isBlankHtml($html)) {
            return '';
        }

        $converter = new HtmlConverter([
            'header_style' => 'atx',
            'strip_tags' => false,
            'hard_break' => true,
        ]);
        $converter->getEnvironment()->addConverter(new \League\HTMLToMarkdown\Converter\TableConverter);

        return trim($converter->convert($html));
    }

    /**
     * Convert every locale of a translatable value between formats.
     *
     * @param  array<string, mixed>|null  $translations
     * @return array<string, string>
     */
    public static function convertTranslations(?array $translations, ContentFormat $from, ContentFormat $to): array
    {
        $converted = [];

        foreach ($translations ?? [] as $locale => $value) {
            $value = is_string($value) ? $value : '';

            $converted[$locale] = match (true) {
                $from === $to => $value,
                $to === ContentFormat::MARKDOWN => self::htmlToMarkdown($value),
                default => self::markdownToHtml($value),
            };
        }

        return $converted;
    }
}
