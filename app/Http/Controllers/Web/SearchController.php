<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\GlobalSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The records the search field (⌘K) suggests while somebody types: only kinds, and records, the
 * person may see. The pages and actions of the same field are filtered in the browser.
 */
class SearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return response()->json(['groups' => GlobalSearch::for($request->user(), (string) ($data['q'] ?? ''))]);
    }
}
