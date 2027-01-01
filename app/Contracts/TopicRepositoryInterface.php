<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Topic;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface TopicRepositoryInterface
{
    public function paginate(User $viewer, int $perPage = 50, ?int $forumId = null): LengthAwarePaginator;

    public function findById(int $id): ?Topic;

    public function create(array $attributes): Topic;

    public function update(Topic $topic, array $attributes): Topic;
}
