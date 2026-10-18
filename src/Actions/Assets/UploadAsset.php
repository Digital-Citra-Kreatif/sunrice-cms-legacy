<?php

declare(strict_types=1);

namespace Sunrice\Actions\Assets;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Sunrice\Events\ContentChanged;
use Sunrice\Jobs\GenerateImageSizes;
use Sunrice\Models\Asset;
use Sunrice\Security\SecurityLog;
use Sunrice\Support\SafeSvg;

/**
 * Validates size/mime, stores the file on the configured disk under
 * {directory}/{Y}/{m}/{unique-filename}, reads dimensions and
 * dispatches image-size generation.
 */
class UploadAsset
{
    /**
     * @param  array{folder_id?: int|null, title?: string|null, alt?: string|null, uploaded_by?: int|null}  $attributes
     *
     * @throws ValidationException
     */
    public function handle(UploadedFile $file, array $attributes = []): Asset
    {
        static::validate($file);

        $disk = (string) config('sunrice.assets.disk', 'public');
        $directory = trim((string) config('sunrice.assets.directory', 'sunrice'), '/');

        $filename = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $stored = Str::random(8).'-'.($filename !== '' ? $filename : 'file').'.'.$extension;
        $path = $directory.'/'.date('Y/m').'/'.$stored;

        // Streamed from the temporary upload, not read into memory.
        Storage::disk($disk)->putFileAs(dirname($path), $file, basename($path));

        [$width, $height] = $this->dimensions($file);

        $asset = Asset::query()->create([
            'folder_id' => $attributes['folder_id'] ?? null,
            'disk' => $disk,
            'path' => $path,
            'filename' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
            'size' => $file->getSize() ?: 0,
            'width' => $width,
            'height' => $height,
            'title' => $attributes['title'] ?? pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
            'alt' => $attributes['alt'] ?? null,
            'sizes' => [],
            'version' => 1,
            'uploaded_by' => $attributes['uploaded_by'] ?? null,
        ]);

        $this->dispatchSizes($asset);
        ContentChanged::dispatch('asset_uploaded');

        return $asset->refresh();
    }

    /** @return array{0: int|null, 1: int|null} */
    protected function dimensions(UploadedFile $file): array
    {
        $mime = (string) $file->getMimeType();
        if (! str_starts_with($mime, 'image/') || str_contains($mime, 'svg')) {
            return [null, null];
        }

        $info = @getimagesize($file->getRealPath());

        return $info === false ? [null, null] : [(int) $info[0], (int) $info[1]];
    }

    protected function dispatchSizes(Asset $asset): void
    {
        if ($asset->isImage() && ! str_contains((string) $asset->mime_type, 'svg')) {
            app(GenerateImageSizes::class)->handle($asset);
        }
    }

    /** Never stored, whatever the allowlist says: they could run on the server or in the browser. */
    public const BLOCKED_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps', 'shtml',
        'html', 'htm', 'xhtml', 'js', 'mjs', 'cgi', 'pl', 'py', 'sh', 'bash', 'exe', 'bat', 'cmd', 'com',
        'jsp', 'asp', 'aspx', 'htaccess', 'htpasswd',
    ];

    /** Used when the config has no allowed_extensions list. */
    public const DEFAULT_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'ico',
        'pdf', 'txt', 'csv', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf',
        'zip', 'mp4', 'webm', 'mov', 'm4v', 'mp3', 'wav', 'ogg', 'm4a', 'woff', 'woff2', 'json',
    ];

    /**
     * Size, type and extension checks shared by upload and replace.
     *
     * @throws ValidationException
     */
    public static function validate(UploadedFile $file): void
    {
        Validator::make(['file' => $file], ['file' => ['required', 'file', 'max:'.static::maxKilobytes()]], [
            'file.max' => 'The file is larger than the '.static::formatKilobytes(static::maxKilobytes()).' limit.',
            'file.uploaded' => 'The file is larger than this server accepts ('.static::formatKilobytes(static::maxKilobytes()).') or did not finish uploading.',
        ])->validate();

        $extension = strtolower($file->getClientOriginalExtension());
        if (in_array($extension, static::BLOCKED_EXTENSIONS, true) || ! in_array($extension, static::allowedExtensions(), true)) {
            // Only the dangerous kinds (scripts, executables) are a security
            // event; a .docx where only images are allowed is a mistake.
            if (in_array($extension, static::BLOCKED_EXTENSIONS, true)) {
                static::recordBlocked($file, ".{$extension} files are never accepted");
            }

            throw ValidationException::withMessages([
                'file' => ".{$extension} files can't be uploaded. Allowed: ".implode(', ', static::allowedExtensions()).'.',
            ]);
        }

        // Served from the site's own domain: an SVG must not be able to run script.
        if (($extension === 'svg' || str_contains((string) $file->getMimeType(), 'svg')) && ! SafeSvg::isSafe((string) $file->getContent())) {
            static::recordBlocked($file, 'SVG with scripts or links that run code');

            throw ValidationException::withMessages([
                'file' => 'This SVG contains scripts or links that could run code, so it can\'t be uploaded. Export it again without scripts, or upload a PNG.',
            ]);
        }
    }

    protected static function recordBlocked(UploadedFile $file, string $reason): void
    {
        $name = Str::limit($file->getClientOriginalName(), 120, '');
        app(SecurityLog::class)->record('upload blocked', null, $name, ['note' => "{$name}: {$reason}"]);
    }

    /**
     * @return array<int, string>
     */
    public static function allowedExtensions(): array
    {
        $allowed = array_map('strtolower', (array) config('sunrice.assets.allowed_extensions', []));
        // An empty list would refuse every file: treat it as "use the defaults".
        if ($allowed === []) {
            $allowed = static::DEFAULT_EXTENSIONS;
        }

        return array_values(array_diff($allowed, static::BLOCKED_EXTENSIONS));
    }

    /**
     * Assets on the "public" disk are served from public/storage, a link
     * made by `php artisan storage:link`. True when that link is missing.
     */
    public static function needsStorageLink(): bool
    {
        return config('sunrice.assets.disk', 'public') === 'public'
            && config('filesystems.disks.public.driver') === 'local'
            && ! file_exists(public_path('storage'));
    }

    /**
     * The real upload limit: Sunrice's setting, capped by PHP's
     * upload_max_filesize / post_max_size.
     */
    public static function maxKilobytes(): int
    {
        $config = (int) config('sunrice.assets.max_upload_kb', 20480);
        $php = (int) floor(UploadedFile::getMaxFilesize() / 1024);

        return $php > 0 ? min($config, $php) : $config;
    }

    public static function formatKilobytes(int $kb): string
    {
        return $kb >= 1024 ? round($kb / 1024, 1).' MB' : $kb.' KB';
    }
}
