<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Portfolio;

trait PresentsPortfolios
{
    /**
     * @return array<string, mixed>
     */
    protected function present(Portfolio $portfolio): array
    {
        return [
            'id' => $portfolio->id,
            'name' => $portfolio->name,
            'url_link' => $portfolio->url_link,
            'image_source' => $portfolio->image_media_id ? 'media_library' : ($portfolio->image_url_external ? 'external_url' : null),
            'image_url' => $portfolio->portfolio_image_url,
            'created_at' => $portfolio->created_at?->toIso8601String(),
        ];
    }
}
