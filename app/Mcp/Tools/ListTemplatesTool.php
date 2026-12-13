<?php

namespace App\Mcp\Tools;

use App\Mcp\McpScope;
use App\Mcp\Tools\Concerns\AnswersForTheTokenOwner;
use App\Models\Template;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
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

#[Name('list-templates')]
#[Title('List templates')]
#[Description('The templates a message can be written in: the frame around its content (header, footer, unsubscribe link), with a {{body}} placeholder where the content of the message goes. Returns each template with its id and name; pass template_id to read the HTML of one. A message needs a template: take its id from here before create-newsletter-message.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ListTemplatesTool extends Tool
{
    use AnswersForTheTokenOwner;

    public function handle(Request $request, McpScope $scope): Response|ResponseFactory
    {
        if (! $scope->can('templates.view') && ! $scope->can('messages.create')) {
            return $this->refuse('This token belongs to someone who cannot see templates.');
        }

        $id = $request->get('template_id');

        if ($id !== null) {
            $template = is_string($id) && Str::isUuid($id) ? Template::query()->find($id) : null;

            if ($template === null) {
                return $this->refuse('There is no template with this id. Call list-templates without arguments to see them.');
            }

            $html = McpScope::cut($template->html_content);

            return $this->answer($this->row($template) + ['html_content' => $html['text'], 'html_truncated' => $html['truncated']]);
        }

        $templates = Template::query()->orderBy('name')->get();

        return $this->answer(['templates' => $templates->map(fn (Template $template): array => $this->row($template))->all(), 'count' => $templates->count()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Template $template): array
    {
        return [
            'id' => $template->id,
            'name' => $template->name,
            'has_body_placeholder' => str_contains((string) $template->html_content, '{{body}}'),
            'has_unsubscribe_link' => str_contains((string) $template->html_content, '{{unsubscribe_url}}'),
            'updated_at' => $template->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['template_id' => $schema->string()->description('Read the HTML of this template (UUID). Leave out to list them all.')->format('uuid')];
    }
}
