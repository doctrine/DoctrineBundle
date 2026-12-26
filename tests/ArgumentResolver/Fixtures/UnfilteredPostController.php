<?php

declare(strict_types=1);

namespace Doctrine\Bundle\DoctrineBundle\Tests\ArgumentResolver\Fixtures;

use Symfony\Bridge\Doctrine\Attribute\WithoutDoctrineFilter;
use Symfony\Component\HttpFoundation\JsonResponse;

class UnfilteredPostController
{
    #[WithoutDoctrineFilter('hidden_post')]
    public function __invoke(Post $post): JsonResponse
    {
        return new JsonResponse(['id' => $post->id, 'title' => $post->title]);
    }
}
