<?php

namespace App\Mcp\Tools;

use App\Mcp\McpScope;
use App\Mcp\Tools\Concerns\AnswersForTheTokenOwner;
use App\Models\CustomField;
use App\Support\BrandKit;
use App\Support\MessageChecklist;
use App\Support\Organisation;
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

#[Name('content-guide')]
#[Title('How to write a message here')]
#[Description('What to know before writing an email for this installation: the merge tags that are filled for each subscriber (name, unsubscribe link, custom fields…), the brand kit (colours, font, logo), the organisation with its postal address, and what the pre-send checklist looks at. Call it once before drafting or rewriting a message, so that the HTML uses the right tags and the brand.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ContentGuideTool extends Tool
{
    use AnswersForTheTokenOwner;

    public function handle(Request $request, McpScope $scope): Response|ResponseFactory
    {
        if (! $scope->can('messages.view')) {
            return $this->refuse('This token belongs to someone who cannot see messages.');
        }

        $brand = BrandKit::get();

        return $this->answer([
            'merge_tags' => [
                ['tag' => '{{name}}', 'what' => 'The name of the subscriber. Give a fallback for who has none: {{name|there}}.'],
                ['tag' => '{{email}}', 'what' => 'The address of the subscriber.'],
                ['tag' => '{{unsubscribe_url}}', 'what' => 'The link to unsubscribe. Every message needs one, in the message or in its template.'],
                ['tag' => '{{preferences_url}}', 'what' => 'The page where the subscriber chooses what to receive.'],
                ['tag' => '{{view_in_browser_url}}', 'what' => 'The message as a web page.'],
                ['tag' => '{{organisation_name}}', 'what' => 'The name of the organisation.'],
                ['tag' => '{{organisation_address}}', 'what' => 'Its postal address: the law of many countries wants it in every commercial email.'],
                ['tag' => '{{body}}', 'what' => 'Only in a template: where the content of the message goes.'],
            ],
            'custom_fields' => CustomField::query()->orderBy('key')->get(['key', 'label'])->map(fn (CustomField $field): array => ['tag' => '{{field.'.$field->key.'}}', 'what' => (string) ($field->label ?? $field->key)])->all(),
            'fallbacks' => 'Any tag can carry what to write when the value is empty, after a bar: {{field.city|your city}}.',
            'brand' => [
                'accent' => $brand['accent'],
                'secondary' => $brand['secondary'],
                'text' => $brand['text'],
                'background' => $brand['background'],
                'surface' => $brand['surface'],
                'font' => $brand['font'],
                'radius' => $brand['radius'],
                'logo_url' => $brand['logo_url'] === '' ? null : $brand['logo_url'],
            ],
            'organisation' => ['name' => Organisation::name(), 'address' => Organisation::address()],
            'checklist' => [
                'what' => 'Before a message is sent the application checks: subject, preheader, sender, audience, unsubscribe link, postal address, links, images, merge tags, size. message-report returns the result for a message that is not sent yet.',
                'gmail_clip_bytes' => MessageChecklist::GMAIL_CLIP_BYTES,
            ],
            'writing' => [
                'A message is HTML that takes the place of {{body}} in its template: write the content, not a whole page, when the template already has header and footer (list-templates shows which do).',
                'Use tables and inline styles: mail programs ignore most style sheets.',
                'Images need absolute https addresses and an alt text.',
                'One clear call to action reads better than several.',
            ],
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
