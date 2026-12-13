<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\AnswersForTheTokenOwner;
use App\Support\BrandKit;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('generate-email-template-html')]
#[Title('Starter HTML for an email')]
#[Description('A responsive, table-based HTML layout to start an email from: a title, an introduction, the body, a button, and a footer that already carries the organisation, its postal address and the unsubscribe link as merge tags. The accent is the colour of the brand kit unless you give one. Replace the placeholders it lists with your content and leave the merge tags as they are. Nothing is saved: pass the result to create-newsletter-message or update-message.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class GenerateEmailTemplateHtmlTool extends Tool
{
    use AnswersForTheTokenOwner;

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'brand_color' => ['nullable', 'string', 'regex:/^#?[0-9a-fA-F]{6}$/'],
            'theme' => ['nullable', 'in:light,dark,minimal'],
        ], ['brand_color.regex' => 'brand_color must be a hex colour of six digits, such as #2563eb.']);

        // The title ends up inside the HTML: written as text, never as markup.
        $title = e($validated['title'] ?? 'Newsletter');
        $safeBrand = isset($validated['brand_color']) ? '#'.strtolower(ltrim($validated['brand_color'], '#')) : BrandKit::get()['accent'];
        $theme = $validated['theme'] ?? 'light';

        $bg = match ($theme) {
            'dark' => '#0f172a',
            'minimal' => '#fafafa',
            default => '#f8fafc',
        };

        $text = match ($theme) {
            'dark' => '#f1f5f9',
            'minimal' => '#111827',
            default => '#0f172a',
        };

        $muted = match ($theme) {
            'dark' => '#94a3b8',
            'minimal' => '#6b7280',
            default => '#64748b',
        };

        $html = <<<HTML
<!DOCTYPE html>
<html lang="und">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width">
  <title>{$title}</title>
</head>
<body style="margin:0;padding:0;background:{$bg};font-family:system-ui,-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:{$text};">
  <span style="display:none !important;visibility:hidden;opacity:0;color:transparent;height:0;width:0">{{preview_text}}</span>
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:{$bg};padding:24px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" width="600" cellspacing="0" cellpadding="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:12px;overflow:hidden;box-shadow:0 10px 30px rgba(15,23,42,0.08);">
          <tr>
            <td style="padding:28px 28px 8px 28px;font-size:22px;font-weight:700;line-height:1.3;color:{$text};">
              {{title}}
            </td>
          </tr>
          <tr>
            <td style="padding:0 28px 16px 28px;font-size:14px;line-height:1.6;color:{$muted};">
              {{intro}}
            </td>
          </tr>
          <tr>
            <td style="padding:0 28px 24px 28px;font-size:16px;line-height:1.7;color:{$text};">
              {{body}}
            </td>
          </tr>
          <tr>
            <td style="padding:0 28px 32px 28px;" align="left">
              <a href="{{cta_url}}" style="display:inline-block;background:{$safeBrand};color:#ffffff;text-decoration:none;font-weight:600;font-size:15px;padding:12px 22px;border-radius:999px;">
                {{cta_label}}
              </a>
            </td>
          </tr>
          <tr>
            <td style="padding:16px 28px 28px 28px;font-size:12px;line-height:1.5;color:{$muted};border-top:1px solid #e2e8f0;">
              {{organisation_name}} · {{organisation_address}}<br>
              <a href="{{unsubscribe_url}}" style="color:{$muted};">Unsubscribe</a>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;

        return $this->answer([
            'html' => $html,
            'placeholders' => [
                'preview_text',
                'title',
                'intro',
                'body',
                'cta_url',
                'cta_label',
            ],
            'merge_tags' => ['organisation_name', 'organisation_address', 'unsubscribe_url'],
            'notes' => 'Replace the placeholders with your content before saving the message. Leave the merge tags as they are: the application fills them for each subscriber when the message is sent. Keep the table layout for the mail programs that need it.',
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->description('Optional document / template title.'),
            'brand_color' => $schema->string()->description('Accent colour as hex, e.g. #2563eb. Default: the accent of the brand kit.'),
            'theme' => $schema->string()->enum(['light', 'dark', 'minimal'])->description('Visual preset for background and text.'),
        ];
    }
}
