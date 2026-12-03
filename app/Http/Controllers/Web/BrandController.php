<?php

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Support\BrandKit;
use App\Support\EmailBlocks;
use App\Support\NewsletterHtml;
use App\Support\Settings;
use App\Support\StarterTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Content → Brand kit: the colours, font, corners and logo that blocks and starter templates use.
 */
class BrandController extends Controller
{
    public function edit(Request $request): Response
    {
        abort_unless($request->user()->can('settings.manage'), 403);

        return Inertia::render('brand/edit', [
            'brand' => BrandKit::get(),
            'defaults' => BrandKit::DEFAULTS,
            'fonts' => collect(BrandKit::FONTS)->map(fn (string $stack, string $key): array => ['key' => $key, 'stack' => $stack])->values(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403);

        $brand = BrandKit::validate($request->all());
        $before = BrandKit::get();

        if ($brand != $before) {
            Settings::set('brand', $brand);
            Audit::action('settings.updated', null, ['old' => ['brand' => $before], 'new' => ['brand' => $brand]]);
        }

        return back()->with('success', __('Brand kit saved. Messages written in blocks take it the next time they are saved.'));
    }

    /**
     * A sample message drawn with a brand kit that is not saved yet.
     */
    public function preview(Request $request): HttpResponse
    {
        abort_unless($request->user()->can('settings.manage'), 403);

        $brand = BrandKit::validate($request->all());

        return response(NewsletterHtml::fillPlaceholders(
            NewsletterHtml::mergeIntoTemplate(StarterTemplates::html('banner', $brand), EmailBlocks::render(EmailBlocks::sample(), $brand)),
            $request->user()->name,
            $request->user()->email,
            '#',
        ))
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Content-Security-Policy', "sandbox; default-src 'none'; img-src * data:; style-src 'unsafe-inline' *; font-src *")
            ->header('X-Robots-Tag', 'noindex');
    }
}
