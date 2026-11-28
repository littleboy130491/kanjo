<?php

namespace App\Enums;

enum ContentFormat: string
{
    case RICH_TEXT = 'rich_text';
    case MARKDOWN = 'markdown';

    public function getLabel(): string
    {
        return match ($this) {
            self::RICH_TEXT => 'Rich text',
            self::MARKDOWN => 'Markdown',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $format): array => [$format->value => $format->getLabel()])
            ->all();
    }
}
