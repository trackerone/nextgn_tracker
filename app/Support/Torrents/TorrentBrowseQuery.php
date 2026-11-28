<?php

declare(strict_types=1);

namespace App\Support\Torrents;

use App\Support\Languages\SubtitleLanguageMatcher;
use Illuminate\Database\Eloquent\Builder;

final class TorrentBrowseQuery
{
    public function apply(Builder $query, TorrentBrowseFilters $filters): Builder
    {
        if ($filters->q !== '') {
            $searchExpression = TorrentSearchExpression::fromQuery($filters->q);

            $searchText = $searchExpression->hasMetadataDirectives()
                ? $searchExpression->text
                : $filters->q;

            if ($searchText !== '') {
                $search = mb_strtolower($searchText);
                $normalized = trim(preg_replace('/[ ._-]+/u', ' ', $search) ?? $search);
                $escape = static fn (string $text): string => '%'.strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

                $query->where(function (Builder $inner) use ($search, $normalized, $escape): void {
                    $inner->whereRaw("LOWER(torrents.name) LIKE ? ESCAPE '!'", [$escape($search)]);

                    if (str_contains($normalized, ' ')) {
                        $inner->orWhereRaw(
                            "REPLACE(REPLACE(REPLACE(LOWER(torrents.name), '.', ' '), '_', ' '), '-', ' ') LIKE ? ESCAPE '!'",
                            [$escape($normalized)],
                        );
                    }
                });
            }

            $this->applySearchMetadataDirectives($query, $searchExpression);
        }

        if ($filters->type !== '') {
            $this->applyMetadataFilter($query, 'type', $filters->type);
        }

        if ($filters->releaseGroup !== '') {
            $this->applyMetadataWhereHas($query, 'release_group', $filters->releaseGroup);
        }

        if ($filters->language !== '') {
            $this->applyMetadataWhereHas($query, 'language', $filters->language);
        }

        if ($filters->audioLanguage !== '') {
            $this->applyMetadataWhereHas($query, 'audio_language', $filters->audioLanguage);
        }

        if ($filters->subtitleLanguage !== '') {
            $this->applyMetadataAnyHas($query, 'subtitle_language', $filters->subtitleLanguage);
        }

        if ($filters->resolution !== '') {
            $this->applyMetadataFilter($query, 'resolution', $filters->resolution);
        }

        if ($filters->source !== '') {
            $this->applyMetadataFilter($query, 'source', $filters->source);
        }

        if ($filters->year !== null) {
            $query->whereHas('metadata', function (Builder $metadataQuery) use ($filters): void {
                $metadataQuery->where('year', $filters->year);
            });
        }

        if ($filters->categoryId !== null) {
            $query->where('category_id', $filters->categoryId);
        }

        $orderMap = [
            'id' => 'id',
            'name' => 'name',
            'created' => 'uploaded_at',
            'uploaded' => 'uploaded_at',
            'uploaded_at' => 'uploaded_at',
            'size' => 'size_bytes',
            'size_bytes' => 'size_bytes',
            'seeders' => 'seeders',
            'leechers' => 'leechers',
            'completed' => 'completed',
        ];

        $orderColumn = $orderMap[$filters->order] ?? 'uploaded_at';

        return $query
            ->orderBy($orderColumn, $filters->direction)
            ->orderByDesc('id');
    }

    private function applySearchMetadataDirectives(Builder $query, TorrentSearchExpression $searchExpression): void
    {
        if ($searchExpression->releaseGroup !== null) {
            $this->applyMetadataWhereHas($query, 'release_group', $searchExpression->releaseGroup);
        }

        if ($searchExpression->source !== null) {
            $this->applyMetadataFilter($query, 'source', $searchExpression->source);
        }

        if ($searchExpression->resolution !== null) {
            $this->applyMetadataFilter($query, 'resolution', $searchExpression->resolution);
        }

        if ($searchExpression->language !== null) {
            $this->applyMetadataWhereHas($query, 'language', $searchExpression->language);
        }

        if ($searchExpression->audioLanguage !== null) {
            $this->applyMetadataWhereHas($query, 'audio_language', $searchExpression->audioLanguage);
        }

        if ($searchExpression->subtitleLanguage !== null) {
            $this->applyMetadataAnyHas($query, 'subtitle_language', $searchExpression->subtitleLanguage);
        }

        if ($searchExpression->year !== null) {
            $query->whereHas('metadata', function (Builder $metadataQuery) use ($searchExpression): void {
                $metadataQuery->where('year', $searchExpression->year);
            });
        }
    }

    private function applyMetadataWhereHas(Builder $query, string $column, string $value): void
    {
        if (! in_array($column, ['release_group', 'language', 'audio_language'], true)) {
            throw new \InvalidArgumentException('Unsupported metadata column.');
        }

        $query->whereHas('metadata', function (Builder $metadataQuery) use ($column, $value): void {
            $metadataQuery->where($column, $value);
        });
    }

    private function applyMetadataAnyHas(Builder $query, string $column, string $values): void
    {
        if ($column !== 'subtitle_language') {
            throw new \InvalidArgumentException('Unsupported metadata column.');
        }

        $candidates = SubtitleLanguageMatcher::codes($values);

        if ($candidates === []) {
            return;
        }

        $query->where(function (Builder $innerQuery) use ($candidates): void {
            foreach ($candidates as $index => $code) {
                $method = $index === 0 ? 'whereHas' : 'orWhereHas';

                $innerQuery->{$method}('metadata', function (Builder $metadataQuery) use ($code): void {
                    $metadataQuery->where(function (Builder $languages) use ($code): void {
                        foreach (SubtitleLanguageMatcher::variants($code) as $variant) {
                            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $variant);

                            foreach (['subtitle_language', 'subtitles'] as $field) {
                                // Match exact tokens in either metadata field, with
                                // synonyms such as Danish/da and Swedish/se/sv.
                                $list = "LOWER(REPLACE(REPLACE(TRIM($field), ', ', ','), ' ,', ','))";
                                $languages->orWhereRaw("$list = ?", [$variant])
                                    ->orWhereRaw("$list LIKE ? ESCAPE '!'", [$escaped.',%'])
                                    ->orWhereRaw("$list LIKE ? ESCAPE '!'", ['%,'.$escaped.',%'])
                                    ->orWhereRaw("$list LIKE ? ESCAPE '!'", ['%,'.$escaped]);
                            }
                        }
                    });
                });

                if ($code === 'da') {
                    // Keep Browse consistent with the canonical read view and
                    // RSS for releases explicitly marked DKSUBS without
                    // authoritative subtitle metadata.
                    $name = "LOWER(REPLACE(REPLACE(REPLACE(torrents.name, '.', ' '), '-', ' '), '_', ' '))";

                    $innerQuery->orWhere(function (Builder $fallback) use ($name): void {
                        $fallback->where(function (Builder $release) use ($name): void {
                            $release->whereRaw("$name = ?", ['dksubs'])
                                ->orWhereRaw("$name LIKE ?", ['dksubs %'])
                                ->orWhereRaw("$name LIKE ?", ['% dksubs'])
                                ->orWhereRaw("$name LIKE ?", ['% dksubs %']);
                        })->where(function (Builder $missing): void {
                            $missing->whereDoesntHave('metadata')
                                ->orWhereHas('metadata', function (Builder $metadata): void {
                                    $metadata->where(function (Builder $primary): void {
                                        $primary->whereNull('subtitle_language')->orWhere('subtitle_language', '');
                                    })->where(function (Builder $subtitles): void {
                                        $subtitles->whereNull('subtitles')->orWhere('subtitles', '');
                                    });
                                });
                        });
                    });
                }
            }
        });
    }

    private function applyMetadataFilter(Builder $query, string $column, string $value): void
    {
        if ($column === 'type') {
            $query->where(function (Builder $innerQuery) use ($value): void {
                $innerQuery
                    ->whereHas('metadata', function (Builder $metadataQuery) use ($value): void {
                        $metadataQuery->where('type', $value);
                    })
                    ->orWhere(function (Builder $fallbackQuery) use ($value): void {
                        $fallbackQuery
                            ->whereDoesntHave('metadata')
                            ->where('torrents.type', $value);
                    });
            });

            return;
        }

        if ($column === 'source') {
            $query->where(function (Builder $innerQuery) use ($value): void {
                $innerQuery
                    ->whereHas('metadata', function (Builder $metadataQuery) use ($value): void {
                        $metadataQuery->where('source', $value);
                    })
                    ->orWhere(function (Builder $fallbackQuery) use ($value): void {
                        $fallbackQuery
                            ->whereDoesntHave('metadata')
                            ->where('torrents.source', $value);
                    });
            });

            return;
        }

        if ($column === 'resolution') {
            $query->where(function (Builder $innerQuery) use ($value): void {
                $innerQuery
                    ->whereHas('metadata', function (Builder $metadataQuery) use ($value): void {
                        $metadataQuery->where('resolution', $value);
                    })
                    ->orWhere(function (Builder $fallbackQuery) use ($value): void {
                        $fallbackQuery
                            ->whereDoesntHave('metadata')
                            ->where('torrents.resolution', $value);
                    });
            });

            return;
        }

        throw new \InvalidArgumentException('Unsupported metadata column.');
    }
}
