<?php

declare(strict_types=1);

namespace App\Support\Uploads;

use App\Services\Settings\UploadLimits;
use App\Support\Torrents\TorrentMediaTypes;
use Illuminate\Validation\Rule;

final class TorrentUploadRules
{
    public static function descriptionLimit(): int
    {
        $inputLimit = (int) config('security.max_input_length', 12000);

        return $inputLimit > 0 ? min(12000, $inputLimit) : 12000;
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        $limits = app(UploadLimits::class)->values();
        $torrentMimeRule = 'mimetypes:'.implode(',', self::configList('upload.torrents.allowed_mimes'));
        $torrentExtensionRule = 'extensions:'.implode(',', self::configList('upload.torrents.allowed_extensions'));
        $nfoMimeRule = 'mimetypes:'.implode(',', self::configList('upload.nfo.allowed_mimes'));
        $nfoExtensionRule = 'extensions:'.implode(',', self::configList('upload.nfo.allowed_extensions'));

        $safeMetadataText = [
            'nullable',
            'string',
            'max:255',
            static function (string $attribute, mixed $value, \Closure $fail): void {
                if ($value === null || $value === '') {
                    return;
                }

                if (! is_string($value)) {
                    return;
                }

                if (str_contains($value, '<') || str_contains($value, '>')) {
                    $fail('The '.$attribute.' field contains invalid characters.');

                    return;
                }

                if (preg_match('#^[A-Za-z0-9 .,_/;-]+$#', $value) !== 1) {
                    $fail('The '.$attribute.' field contains invalid characters.');
                }
            },
        ];

        return [
            'metadata_reviewed' => ['sometimes', 'boolean'],
            'name' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('is_active', true)],
            'type' => ['required', 'string', Rule::in(TorrentMediaTypes::VALUES)],
            'title' => ['nullable', 'string', 'max:255'],
            'year' => ['nullable', 'integer', 'between:1900,'.(((int) date('Y')) + 2)],
            'release_group' => ['nullable', 'string', 'max:120'],
            'language' => $safeMetadataText,
            'audio_language' => $safeMetadataText,
            'subtitle_language' => $safeMetadataText,
            'subtitles' => $safeMetadataText,
            'description' => ['nullable', 'string', 'max:'.self::descriptionLimit()],
            'tags_input' => ['nullable', 'string', 'max:512'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:50'],
            'source' => ['nullable', 'string', 'max:50'],
            'resolution' => ['nullable', 'string', 'max:20'],
            'codecs' => ['nullable', 'array'],
            'codecs.*' => ['nullable', 'string', 'max:50'],
            'imdb_id' => ['nullable', 'string', 'max:32'],
            'tmdb_id' => ['nullable', 'string', 'max:32'],
            'torrent_file' => [
                'required',
                'file',
                $torrentMimeRule,
                $torrentExtensionRule,
                'max:'.$limits['torrent_max_kb'],
            ],
            'nfo_file' => [
                'nullable',
                'file',
                $nfoMimeRule,
                $nfoExtensionRule,
                'max:'.$limits['nfo_max_kb'],
            ],
            'nfo_text' => ['nullable', 'string', 'max:'.$limits['nfo_max_characters']],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'name.required' => 'A name is required for the torrent.',
            'type.in' => 'The selected torrent type is invalid.',
            'torrent_file.required' => 'A .torrent file is required.',
            'torrent_file.mimetypes' => 'The uploaded file must be a valid .torrent file.',
            'torrent_file.extensions' => 'The uploaded file must use the .torrent extension.',
            'nfo_file.mimetypes' => 'The uploaded NFO must be a plain text file.',
            'nfo_file.extensions' => 'The uploaded NFO must use the .nfo or .txt extension.',
        ];
    }

    /**
     * @return list<string>
     */
    private static function configList(string $key): array
    {
        $value = config($key);

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn (mixed $item): bool => is_string($item) && $item !== ''));
    }
}
