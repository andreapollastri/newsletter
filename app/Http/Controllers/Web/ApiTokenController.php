<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Sanctum\TokenAbility;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;

class ApiTokenController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()->canManageApiTokens(), 403);

        return Inertia::render('api-tokens/index', [
            'tokens' => $request->user()->tokens()->latest()->get()->map(fn (PersonalAccessToken $token): array => [
                'id' => $token->id,
                'name' => $token->name,
                'abilities' => $token->abilities,
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(),
                'created_at' => $token->created_at?->toIso8601String(),
            ]),
            'newToken' => $request->session()->get('newToken'),
            'docsUrl' => url('/api/documentation'),
            // Null while the MCP server is switched off: the page then says nothing of it.
            'mcpUrl' => config('newsletter.mcp.enabled', true) ? route('mcp.newsletter') : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canManageApiTokens(), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', 'in:'.implode(',', TokenAbility::all())],
        ], [
            'abilities.required' => __('Select at least one permission'),
        ]);

        $token = $request->user()->createToken($data['name'], array_values(array_unique($data['abilities'])));

        Audit::access('auth.token-created', $request->user(), ['token' => $data['name'], 'abilities' => $data['abilities']]);

        // Shown once, on the next page load only.
        return back()->with('newToken', $token->plainTextToken)->with('success', __('Token created'));
    }

    public function destroy(Request $request, int $token): RedirectResponse
    {
        abort_unless($request->user()->canManageApiTokens(), 403);

        $record = $request->user()->tokens()->whereKey($token)->firstOrFail();

        Audit::access('auth.token-revoked', $request->user(), ['token' => $record->name]);

        $record->delete();

        return back()->with('success', __('Token revoked.'));
    }
}
