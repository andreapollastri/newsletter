<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Template;
use App\Support\BrandKit;
use App\Support\EmailBlocks;
use App\Support\NewsletterHtml;
use App\Support\Organisation;
use App\Support\StarterTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class TemplateController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Template::class);

        $search = trim((string) $request->query('search'));

        return Inertia::render('templates/index', [
            'filters' => ['search' => $search],
            'templates' => Template::query()
                ->withCount('messages')
                ->when($search !== '', fn ($query) => $query->whereLike('name', "%{$search}%"))
                ->orderBy('name')
                ->paginate(24)
                ->withQueryString()
                ->through(fn (Template $template): array => [
                    'id' => $template->id,
                    'name' => $template->name,
                    'messages_count' => $template->messages_count,
                    'has_body' => str_contains($template->html_content, '{{body}}'),
                    'has_unsubscribe' => str_contains($template->html_content, '{{unsubscribe_url}}'),
                    'size' => strlen($template->html_content),
                    'updated_at' => $template->updated_at?->toIso8601String(),
                ]),
        ]);
    }

    public function create(): Response
    {
        $this->authorize('create', Template::class);

        return Inertia::render('templates/edit', [
            'template' => ['id' => null, 'name' => '', 'html_content' => self::starter()],
            'sampleBody' => NewsletterHtml::SAMPLE_BODY,
            'sample' => self::sample(),
            // "Powered by newsletter": added to every email when it is sent, so the preview shows it too.
            'badge' => NewsletterHtml::badge(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Template::class);

        $template = Template::create($this->validated($request));

        return redirect()->route('templates.edit', $template)->with('success', __('Template created.'));
    }

    public function edit(Template $template): Response
    {
        $this->authorize('update', $template);

        return Inertia::render('templates/edit', [
            'template' => ['id' => $template->id, 'name' => $template->name, 'html_content' => $template->html_content],
            'sampleBody' => NewsletterHtml::SAMPLE_BODY,
            'sample' => self::sample(),
            'badge' => NewsletterHtml::badge(),
        ]);
    }

    /**
     * What the editor's preview writes in place of the placeholders about the organisation.
     *
     * @return array{organisation_name: string, organisation_address: string}
     */
    private static function sample(): array
    {
        return ['organisation_name' => e(Organisation::name()), 'organisation_address' => e(Organisation::address())];
    }

    public function update(Request $request, Template $template): RedirectResponse
    {
        $this->authorize('update', $template);

        $template->update($this->validated($request, $template));

        return back()->with('success', __('Template saved.'));
    }

    public function destroy(Template $template): RedirectResponse
    {
        $this->authorize('delete', $template);

        $template->delete();

        return redirect()->route('templates.index')->with('success', __('Template deleted.'));
    }

    public function duplicate(Template $template): RedirectResponse
    {
        $this->authorize('create', Template::class);

        $base = $template->name.' ('.__('Copy').')';
        $name = $base;
        for ($n = 2; Template::query()->where('name', $name)->exists(); $n++) {
            $name = "{$base} {$n}";
        }

        $copy = Template::create(['name' => $name, 'html_content' => $template->html_content, 'placeholders' => $template->placeholders]);

        return redirect()->route('templates.edit', $copy)->with('success', __('Template duplicated.'));
    }

    /**
     * The gallery of templates to start from, drawn with the brand kit.
     */
    public function starters(): Response
    {
        $this->authorize('create', Template::class);

        return Inertia::render('templates/starters', [
            'starters' => collect(StarterTemplates::catalogue())->map(fn (array $starter, string $key): array => ['key' => $key, 'colours' => StarterTemplates::colours($key)] + $starter)->values(),
            'canEditBrand' => request()->user()->can('settings.manage'),
        ]);
    }

    /**
     * A starter with sample content, in the colours of the query string where it gives any.
     */
    public function starterPreview(Request $request, string $starter): HttpResponse
    {
        abort_unless($request->user()->can('templates.view') && StarterTemplates::exists($starter), 404);

        $brand = BrandKit::get();
        $colours = StarterTemplates::onlyColours($request->query()) + StarterTemplates::colours($starter, $brand);

        return $this->sandboxed(NewsletterHtml::fillPlaceholders(
            NewsletterHtml::withBadge(NewsletterHtml::mergeIntoTemplate(
                StarterTemplates::html($starter, $brand, $colours),
                // The sample is written in the colours of the template, as a message in blocks would be.
                EmailBlocks::render(EmailBlocks::sample(), ['accent' => $colours['primary'], 'text' => $colours['text'], 'surface' => $colours['surface']] + $brand),
            )),
            $request->user()->name,
            $request->user()->email,
            '#',
        ));
    }

    /**
     * Adds a starter to the templates, as HTML that can be edited like any other. Colours chosen in
     * the gallery replace those of the brand kit, for this template only.
     */
    public function useStarter(Request $request, string $starter): RedirectResponse
    {
        $this->authorize('create', Template::class);
        abort_unless(StarterTemplates::exists($starter), 404);

        $data = $request->validate([
            'colours' => ['sometimes', 'array:'.implode(',', StarterTemplates::COLOURS)],
            'colours.*' => ['string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $base = StarterTemplates::catalogue()[$starter]['name'];
        $name = $base;
        for ($n = 2; Template::query()->where('name', $name)->exists(); $n++) {
            $name = "{$base} {$n}";
        }

        $template = Template::create([
            'name' => $name,
            'html_content' => StarterTemplates::html($starter, null, $data['colours'] ?? []),
            'placeholders' => ['body', 'unsubscribe_url', 'preferences_url', 'view_in_browser_url', 'organisation_name', 'organisation_address'],
        ]);

        return redirect()->route('templates.edit', $template)->with('success', __('Template added. It is yours now: change whatever you like.'));
    }

    private function sandboxed(string $html): HttpResponse
    {
        return response($html)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Content-Security-Policy', "sandbox; default-src 'none'; img-src * data:; style-src 'unsafe-inline' *; font-src *")
            ->header('X-Robots-Tag', 'noindex');
    }

    /**
     * Renders unsaved HTML with sample content, sandboxed (see MessageController::preview).
     */
    public function preview(Request $request): HttpResponse
    {
        abort_unless($request->user()->can('templates.view'), 403);

        $data = $request->validate(['html_content' => ['nullable', 'string', 'max:2000000']]);
        $user = $request->user();

        $html = NewsletterHtml::fillPlaceholders(
            NewsletterHtml::withBadge(NewsletterHtml::absolutizeImageSources(NewsletterHtml::mergeIntoTemplate((string) ($data['html_content'] ?? ''), NewsletterHtml::SAMPLE_BODY))),
            $user->name,
            $user->email,
            '#',
        );

        return response($html)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Content-Security-Policy', "sandbox; default-src 'none'; img-src * data:; style-src 'unsafe-inline' *; font-src *");
    }

    /**
     * @return array{name: string, html_content: string, placeholders: list<string>}
     */
    private function validated(Request $request, ?Template $template = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('templates', 'name')->ignore($template)],
            'html_content' => ['required', 'string'],
        ]);

        preg_match_all('/\{\{\s*([a-z_]+)\s*\}\}/', $data['html_content'], $matches);

        return $data + ['placeholders' => array_values(array_unique($matches[1]))];
    }

    private static function starter(): string
    {
        return <<<'HTML'
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Newsletter</title>
</head>
<body style="margin:0;padding:0;background:#f5f5f5;font-family:Arial,Helvetica,sans-serif;color:#171717;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f5f5;">
    <tr>
      <td align="center" style="padding:32px 16px;">
        <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:8px;">
          <tr>
            <td style="padding:32px;font-size:16px;line-height:1.6;">
              {{body}}
            </td>
          </tr>
        </table>
        <p style="margin:24px 0 0;font-size:12px;line-height:1.5;color:#737373;">
          You receive this email at {{email}}.<br>
          <a href="{{unsubscribe_url}}" style="color:#737373;">Unsubscribe</a>
        </p>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }
}
