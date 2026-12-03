<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\SavedBlock;
use App\Support\EmailBlocks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Blocks of the editor kept with a name, to reuse in other messages.
 */
class SavedBlockController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $this->authorizeUse($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('saved_blocks', 'name')],
            'block' => ['required', 'array'],
        ]);

        $saved = SavedBlock::query()->create(['name' => $data['name'], 'block' => EmailBlocks::block($data['block']), 'created_by' => $request->user()->id]);

        return response()->json(['id' => $saved->id, 'name' => $saved->name, 'block' => $saved->block], 201);
    }

    public function destroy(Request $request, SavedBlock $savedBlock): JsonResponse
    {
        $this->authorizeUse($request);

        $savedBlock->delete();

        return response()->json(null, 204);
    }

    private function authorizeUse(Request $request): void
    {
        abort_unless($request->user()->can('messages.create') || $request->user()->can('messages.update'), 403);
    }
}
