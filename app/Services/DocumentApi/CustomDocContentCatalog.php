<?php

namespace App\Services\DocumentApi;

use App\Enums\ContentFormat;

class CustomDocContentCatalog
{
    /**
     * Content keys sent as { "mode": "override" | "empty" }. Custom docs have no content defaults.
     */
    public const FIELD_KEYS = [
        'content',
    ];

    public const MODES = ['override', 'empty'];

    /**
     * A plain string title is copied to every language; a locale map keeps each language.
     *
     * @return array<string, string>
     */
    public static function title(mixed $value): array
    {
        $title = [];

        foreach (self::locales() as $locale) {
            $localeValue = is_array($value) ? ($value[$locale] ?? '') : $value;
            $title[$locale] = trim(strip_tags(is_scalar($localeValue) ? (string) $localeValue : ''));
        }

        return $title;
    }

    /**
     * Resolve a content spec into stored translations. Markdown docs keep the Markdown source;
     * rich text docs accept Markdown or HTML and store HTML.
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, string>
     */
    public static function content(array $spec, ContentFormat $format): array
    {
        $value = ($spec['mode'] ?? 'empty') === 'override' ? ($spec['value'] ?? null) : null;
        $content = [];

        foreach (self::locales() as $locale) {
            $localeValue = is_array($value) ? ($value[$locale] ?? '') : $value;
            $localeValue = trim(is_string($localeValue) ? $localeValue : '');

            $content[$locale] = $format === ContentFormat::MARKDOWN
                ? $localeValue
                : MarkdownOrHtml::toHtml($localeValue);
        }

        return $content;
    }

    /**
     * @return array<int, string>
     */
    private static function locales(): array
    {
        return config('translatable.locales', ['en', 'id']);
    }
}
