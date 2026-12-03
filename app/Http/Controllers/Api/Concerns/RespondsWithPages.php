<?php

namespace App\Http\Controllers\Api\Concerns;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

/**
 * The page shape every list in the API shares: data, meta (page, per_page, total, last_page) and links.
 */
trait RespondsWithPages
{
    protected function page(LengthAwarePaginator $page, callable $present): JsonResponse
    {
        return response()->json([
            'data' => collect($page->items())->map($present)->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
            'links' => [
                'next' => $page->nextPageUrl(),
                'prev' => $page->previousPageUrl(),
            ],
        ]);
    }
}
