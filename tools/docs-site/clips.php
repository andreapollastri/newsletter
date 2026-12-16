<?php

/**
 * The clips of the site: short scenes played over the real screenshots of docs/img/shots/ (assets/site.js).
 *
 * A shot: img (the screenshot), cam [scale, focus x, focus y] (the camera: 1 shows the whole width, the focus is
 * a fraction of the picture that the stage centres on), cur [x, y] (where the cursor goes, fractions of the
 * picture, or null), click (the cursor clicks), cap (the caption), ms (how long it lasts).
 *
 * The positions come from boxes.json, which shots.mjs writes when it takes the screenshots: when a screen moves,
 * take the shots again and check the clips that use it.
 */

return [
    'write' => [
        'title' => 'Write in blocks',
        'sub' => 'The blocks on the left, the email on the right',
        'shots' => [
            ['img' => 'composer-blocks', 'cam' => [1, .5, 0], 'cur' => [.3, .5], 'cap' => 'A message is a list of blocks, next to the email the server draws from them.', 'ms' => 2800],
            ['img' => 'composer-blocks', 'cam' => [1.5, .38, .4], 'cur' => [.45, .39], 'click' => true, 'cap' => 'Open a block to change it: a hero in the colours of the template, with the reader’s name as a merge tag.', 'ms' => 3000],
            ['img' => 'composer-blocks-menu', 'cam' => [1.35, .4, .42], 'cur' => [.545, .162], 'click' => true, 'cap' => 'Add block: text, pictures, a hero, a card, figures, a coupon, columns, your own HTML — or one you saved.', 'ms' => 3000],
            ['img' => 'composer-blocks-sections', 'cam' => [1.5, .36, .35], 'cur' => [.219, .219], 'click' => true, 'cap' => 'Or a whole section at once: an opening, a launch, figures, an invitation, an offer.', 'ms' => 2800],
            ['img' => 'composer-blocks-html', 'cam' => [1.4, .42, .38], 'cur' => [.4, .4], 'cap' => 'The HTML block: code written by hand, in an editor, sent exactly as it is.', 'ms' => 2800],
            ['img' => 'composer-blocks-phone', 'cam' => [1.5, .76, .5], 'cur' => [.952, .162], 'click' => true, 'cap' => 'The same message at the width of a phone.', 'ms' => 2600],
            ['img' => 'brand', 'cam' => [1, .5, 0], 'cur' => [.3, .34], 'cap' => 'Colours, font, corners and logo come from the brand kit: set once.', 'ms' => 2800],
        ],
    ],
    'design' => [
        'title' => 'Design a template',
        'sub' => 'Ten layouts, light, dark or automatic',
        'shots' => [
            ['img' => 'starters', 'cam' => [1, .5, 0], 'cur' => [.556, .767], 'click' => true, 'cap' => 'Ten layouts drawn with your brand kit, each light, dark or automatic.', 'ms' => 2800],
            ['img' => 'starters-customise', 'cam' => [1, .5, 0], 'cur' => [.226, .417], 'click' => true, 'cap' => 'Make it yours before adding it: appearance, a palette, every colour, fonts, header and footer.', 'ms' => 3200],
            ['img' => 'template-design', 'cam' => [1.3, .36, .5], 'cur' => [.48, .637], 'click' => true, 'cap' => 'Later, from its Design tab: another layout, other colours — the drafts written in blocks follow.', 'ms' => 3000],
            ['img' => 'template-design-dark', 'cam' => [1.2, .62, .45], 'cur' => [.912, .311], 'click' => true, 'cap' => 'Automatic: light, and dark where the reader’s mail program allows it. See both before saving.', 'ms' => 3000],
        ],
    ],
    'check' => [
        'title' => 'Check and send',
        'sub' => 'A checklist, the audience, what arrives',
        'shots' => [
            ['img' => 'composer', 'cam' => [1, .5, 0], 'cur' => [.4, .7], 'cap' => 'Or write it as plain rich text, inside one of your templates.', 'ms' => 2600],
            ['img' => 'composer', 'cam' => [1.7, .84, .32], 'cur' => [.8, .3], 'cap' => 'Before sending: what would stop the message, and what is worth a look.', 'ms' => 3000],
            ['img' => 'composer', 'cam' => [1.7, .84, .8], 'cur' => [.8, .7], 'cap' => 'Who receives it: tags, a segment, exclusions — counted as you choose.', 'ms' => 2800],
            ['img' => 'email', 'cam' => [1, .5, 0], 'cur' => null, 'cap' => 'What arrives: your brand, the reader’s name, the footer every newsletter needs.', 'ms' => 3000],
        ],
    ],
    'automate' => [
        'title' => 'Automate the follow-up',
        'sub' => 'Emails, waits and tags, on each person’s clock',
        'shots' => [
            ['img' => 'automation', 'cam' => [1, .5, 0], 'cur' => [.42, .47], 'cap' => 'A welcome series: it starts when somebody confirms their subscription.', 'ms' => 2800],
            ['img' => 'automation', 'cam' => [1.6, .46, .66], 'cur' => [.33, .64], 'cap' => 'Each email is an ordinary message, with its own numbers.', 'ms' => 2800],
            ['img' => 'automation', 'cam' => [1.6, .46, .86], 'cur' => [.45, .79], 'cap' => 'A wait of two days — and how many people are waiting right there.', 'ms' => 2800],
            ['img' => 'automation', 'cam' => [1.8, .86, .32], 'cur' => [.9, .3], 'cap' => 'Entered, inside, finished, left: where everybody is.', 'ms' => 2800],
        ],
    ],
    'read' => [
        'title' => 'Read the numbers',
        'sub' => 'Reports to download, share and schedule',
        'shots' => [
            ['img' => 'reports', 'cam' => [1, .5, 0], 'cur' => [.5, .45], 'cap' => 'The period against the one before: delivery, opens, clicks, bounces, unsubscribes.', 'ms' => 3000],
            ['img' => 'reports', 'cam' => [1.6, .66, .2], 'cur' => [.71, .18], 'click' => true, 'cap' => 'Download it as PDF, Excel, CSV or JSON — or share a link that expires.', 'ms' => 2800],
            ['img' => 'message-report', 'cam' => [1, .5, 0], 'cur' => [.45, .3], 'cap' => 'One message: who received it, who opened, who clicked.', 'ms' => 2800],
            ['img' => 'message-report', 'cam' => [1.6, .42, .62], 'cur' => [.35, .58], 'cap' => 'From sent to clicked, step by step. Opens made by machines are counted apart.', 'ms' => 3000],
        ],
    ],
    'audience' => [
        'title' => 'Know your audience',
        'sub' => 'Segments, fields, a timeline per person',
        'shots' => [
            ['img' => 'segment', 'cam' => [1, .5, 0], 'cur' => [.4, .5], 'cap' => 'A segment is a set of rules: tags, custom fields, what people did.', 'ms' => 2800],
            ['img' => 'segment', 'cam' => [1.5, .68, .42], 'cur' => [.82, .32], 'cap' => 'The count follows the rules as you write them.', 'ms' => 2600],
            ['img' => 'subscriber', 'cam' => [1, .5, 0], 'cur' => [.6, .3], 'cap' => 'Everything that happened between one person and your newsletter.', 'ms' => 2800],
            ['img' => 'subscriber', 'cam' => [1.6, .7, .5], 'cur' => [.6, .5], 'cap' => 'Sent, opened, clicked, consent: newest first.', 'ms' => 2600],
            ['img' => 'import', 'cam' => [1, .5, 0], 'cur' => [.5, .5], 'cap' => 'An import is tried first: what would be added, updated, left out — and why.', 'ms' => 3000],
        ],
    ],
    'team' => [
        'title' => 'Work as a team',
        'sub' => 'Roles, an audit log, tokens for API and MCP',
        'shots' => [
            ['img' => 'roles', 'cam' => [1, .5, 0], 'cur' => [.5, .4], 'cap' => 'Four roles and your own, from a permission matrix.', 'ms' => 2600],
            ['img' => 'audit', 'cam' => [1, .5, 0], 'cur' => [.5, .4], 'cap' => 'Who signed in, and who did what.', 'ms' => 2400],
            ['img' => 'api-tokens', 'cam' => [1, .5, 0], 'cur' => [.5, .35], 'cap' => 'Tokens for the REST API, and for the MCP server your AI client talks to.', 'ms' => 2800],
            ['img' => 'dashboard-dark', 'cam' => [1, .5, 0], 'cur' => null, 'cap' => 'Light or dark, in six languages.', 'ms' => 2400],
        ],
    ],
    'access' => [
        'title' => 'One account, every door',
        'sub' => 'Single sign-on with roles, and the audit log',
        'shots' => [
            ['img' => 'login', 'cam' => [1.6, .25, .4], 'cur' => [.244, .402], 'click' => true, 'cap' => 'Continue with Checkin — or Entra ID, Google, Okta, Keycloak, any OpenID Connect provider.', 'ms' => 2800],
            ['img' => 'sso-provider', 'cam' => [1.5, .8, .3], 'cur' => [.78, .35], 'cap' => 'The roles claim of the provider chooses the role: admin → Administrator, editor → Editor.', 'ms' => 3200],
            ['img' => 'sso-provider', 'cam' => [1.5, .8, .5], 'cur' => [.977, .497], 'click' => true, 'cap' => 'Follow the provider at every sign-in, or only when the account is created.', 'ms' => 2800],
            ['img' => 'audit', 'cam' => [1.25, .5, .55], 'cur' => [.39, .767], 'cap' => 'The audit log: who signed in, who tried, who changed what — kept the way the GDPR asks.', 'ms' => 3000],
        ],
    ],
];
