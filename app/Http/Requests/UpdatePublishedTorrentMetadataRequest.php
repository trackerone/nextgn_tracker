<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\User;
use App\Services\PermissionService;
use App\Support\Torrents\TorrentMediaTypes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdatePublishedTorrentMetadataRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User
            && $user->isStaff()
            && PermissionService::allow($user, 'torrent.edit');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:8', 'max:500'],
            'metadata_revision' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'year' => ['sometimes', 'nullable', 'integer', 'between:1900,'.(now()->year + 2)],
            'type' => ['sometimes', 'nullable', 'string', Rule::in(TorrentMediaTypes::VALUES)],
            'resolution' => ['sometimes', 'nullable', 'string', 'max:20'],
            'source' => ['sometimes', 'nullable', 'string', 'max:50'],
            'release_group' => ['sometimes', 'nullable', 'string', 'max:64'],
            'language' => ['sometimes', 'nullable', 'string', 'max:32'],
            'audio_language' => ['sometimes', 'nullable', 'string', 'max:32'],
            'subtitle_language' => ['sometimes', 'nullable', 'string', 'max:32'],
            'subtitles' => ['sometimes', 'nullable', 'string', 'max:255'],
            'imdb_id' => ['sometimes', 'nullable', 'string', 'regex:/^tt[0-9]{7,8}$/i'],
            'tmdb_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }
}
