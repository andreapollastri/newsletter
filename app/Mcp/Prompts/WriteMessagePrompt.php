<?php

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Name('write-message')]
#[Title('Write a message')]
#[Description('Drafts a message from a brief — what it is about and who it is for — in the brand and with the merge tags of this installation, saves it as a draft and runs the pre-send checklist. A person sends it.')]
class WriteMessagePrompt extends Prompt
{
    public function handle(Request $request): Response
    {
        $brief = trim((string) $request->get('brief')) ?: 'Ask the user what the message is about and who it is for.';
        $campaign = trim((string) $request->get('campaign'));
        $where = $campaign === '' ? 'Ask which campaign it belongs to if it is not clear (`list-campaigns`).' : "It belongs to the campaign \"{$campaign}\" (find its id with `list-campaigns`).";

        return Response::text(<<<MARKDOWN
        Write a message for this newsletter and save it as a draft.

        **Brief:** {$brief}

        1. `content-guide`: the merge tags, the brand kit, the organisation and what the checklist wants.
        2. {$where} Pick a template with `list-templates` (prefer one with a body placeholder and an unsubscribe link) and the audience with `list-tags` or `segments`. If the audience is not clear, ask — do not default to everybody.
        3. Look at two or three recent messages of the campaign (`list-messages`, `get-message`) for the tone and the length people here are used to, and at `overview-report` for what works.
        4. Write the subject (short, specific, no shouting), a preheader that adds to it, and the HTML: the content that takes the place of the body placeholder in the template, with tables and inline styles, one clear call to action, and the name of the subscriber with a fallback where it reads naturally.
        5. Save it with `create-newsletter-message` as a **draft**. Then `message-report` on its id: fix what the checklist marks as a problem or a warning with `update-message`.
        6. Tell the user what you wrote, who it goes to and what is left for them to check. **Do not say it was sent: nothing is sent from here.** They review it and send or schedule it from the application.

        Offer two alternative subject lines at the end: they can become an A/B test in the application.
        MARKDOWN);
    }

    /**
     * @return array<int, Argument>
     */
    public function arguments(): array
    {
        return [
            new Argument(name: 'brief', description: 'What the message is about and who it is for.', required: false),
            new Argument(name: 'campaign', description: 'The campaign it belongs to, by name.', required: false),
        ];
    }
}
