<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\DocumentApiBridge;
use App\Mcp\Tools\Concerns\PresentsPortfolios;
use App\Models\Portfolio;
use Awcodes\Curator\CuratorUtils;
use Awcodes\Curator\Facades\Glide;
use Awcodes\Curator\Models\Media;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Exceptions\DecoderException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('create_portfolio')]
#[Description('Add a portfolio item (a past project shown in proposals): project name, live link, and an image. Send the image either as image_base64 (file contents, uploaded to the media library) or as image_url (a direct link to an image hosted elsewhere). Call search_portfolios first to avoid duplicates, and dry-run first.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
class CreatePortfolioTool extends Tool
{
    use PresentsPortfolios;

    private const MAX_IMAGE_BYTES = 10 * 1024 * 1024;

    /**
     * @var array<string, string>
     */
    private const IMAGE_TYPES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
    ];

    public function handle(Request $request): Response|ResponseFactory
    {
        return DocumentApiBridge::run($request, function () use ($request): array {
            DocumentApiBridge::authorize($request, 'create', Portfolio::class);

            $validated = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'url_link' => ['nullable', 'url:http,https', 'max:255'],
                'image_url' => ['nullable', 'url:http,https', 'max:2048', 'prohibits:image_base64'],
                'image_base64' => ['nullable', 'string'],
                'image_filename' => ['nullable', 'string', 'max:200'],
                'dry_run' => ['nullable', 'boolean'],
            ]);

            $image = filled($validated['image_base64'] ?? null)
                ? $this->decodeImage($validated['image_base64'])
                : null;

            if ($image !== null) {
                DocumentApiBridge::authorize($request, 'create', Media::class);
            }

            $duplicate = filled($validated['url_link'] ?? null)
                ? Portfolio::query()->where('url_link', $validated['url_link'])->first()
                : null;

            if ($request->boolean('dry_run')) {
                return [
                    'valid' => true,
                    'dry_run' => true,
                    'image' => $image === null
                        ? (filled($validated['image_url'] ?? null) ? 'external_url' : 'none')
                        : ['type' => $image['mime'], 'width' => $image['width'], 'height' => $image['height'], 'bytes' => strlen($image['bytes'])],
                    'existing_portfolio_with_same_link' => $duplicate ? $this->present($duplicate) : null,
                ];
            }

            $portfolio = DB::transaction(function () use ($validated, $image): Portfolio {
                $media = $image === null ? null : $this->storeImage($image, $validated);

                return Portfolio::query()->create([
                    'name' => $validated['name'],
                    'url_link' => $validated['url_link'] ?? null,
                    'image_url_external' => $media ? null : ($validated['image_url'] ?? null),
                    'image_media_id' => $media?->id,
                ]);
            });

            return ['created' => true, 'portfolio' => $this->present($portfolio->load('image'))];
        });
    }

    /**
     * @return array{bytes: string, mime: string, ext: string, width: int, height: int}
     */
    private function decodeImage(string $encoded): array
    {
        $encoded = preg_replace('/^data:[^;,]+;base64,/', '', trim($encoded));
        $bytes = base64_decode(preg_replace('/\s+/', '', (string) $encoded), true);

        if ($bytes === false || $bytes === '') {
            throw ValidationException::withMessages(['image_base64' => 'image_base64 is not valid base64.']);
        }

        if (strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw ValidationException::withMessages(['image_base64' => 'The image is larger than 10 MB.']);
        }

        $info = @getimagesizefromstring($bytes);
        $mime = $info['mime'] ?? null;

        if (! is_array($info) || ! isset(self::IMAGE_TYPES[$mime])) {
            throw ValidationException::withMessages(['image_base64' => 'The image must be a PNG, JPEG, GIF, WebP or AVIF file.']);
        }

        // getimagesizefromstring() reads only the header, so a cut-off upload passes it. Curator decodes the
        // whole file on import, so decode it here with the same image manager: the dry run then fails the way
        // the save would, and nothing is written to the media disk.
        try {
            Glide::getServer()->getApi()->getImageManager()->read($bytes);
        } catch (DecoderException) {
            throw ValidationException::withMessages(['image_base64' => sprintf(
                'The image could not be decoded (%s bytes received). The file is incomplete or corrupt, or its format cannot be read on this server. Send the complete file again, or use image_url.',
                number_format(strlen($bytes)),
            )]);
        }

        return ['bytes' => $bytes, 'mime' => $mime, 'ext' => self::IMAGE_TYPES[$mime], 'width' => $info[0], 'height' => $info[1]];
    }

    /**
     * @param  array{bytes: string, mime: string, ext: string, width: int, height: int}  $image
     * @param  array<string, mixed>  $validated
     */
    private function storeImage(array $image, array $validated): Media
    {
        $basename = Str::slug(pathinfo((string) ($validated['image_filename'] ?? ''), PATHINFO_FILENAME)) ?: Str::slug($validated['name']) ?: 'portfolio';
        $directory = storage_path('app/mcp-uploads/'.Str::uuid());
        $path = $directory.'/'.$basename.'.'.$image['ext'];

        @mkdir($directory, 0775, true);
        file_put_contents($path, $image['bytes']);

        try {
            $attributes = CuratorUtils::importMedia($path, alt: $validated['name'], title: $validated['name']);
        } finally {
            @unlink($path);
            @rmdir($directory);
        }

        return Media::query()->create($attributes);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Project name shown in proposals, e.g. "PT Bima Sakti Bahari".')->required(),
            'url_link' => $schema->string()->description('Link to the live project, e.g. https://bimasaktibahari.co.id.'),
            'image_base64' => $schema->string()->description('Image file contents, base64 encoded (a data: URI prefix is fine). PNG, JPEG, GIF, WebP or AVIF, max 10 MB. Stored in the media library.'),
            'image_filename' => $schema->string()->description('Original file name of image_base64, used to name the stored file.'),
            'image_url' => $schema->string()->description('Alternative to image_base64: a direct public image URL, stored as an external link.'),
            'dry_run' => $schema->boolean()->description('Validate and decode the image without saving anything. Also reports an existing portfolio with the same url_link.'),
        ];
    }
}
