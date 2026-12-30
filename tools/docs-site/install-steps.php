<?php

/**
 * The installation, step by step, for the terminal player of the home page:
 * what you type and what it prints. Steps: ['c' => command] typed, ['o' => line | [[text, class], …]] printed,
 * ['bar' => label, 'ms' => …] a progress bar, ['wait' => ms].
 */

return [
    [
        'label' => 'Clone',
        'text' => 'Get the code, on a server with PHP 8.4 or newer, Composer and Node 22.',
        'title' => 'newsletter — clone',
        'script' => [
            ['c' => 'git clone https://github.com/andreapollastri/newsletter.git && cd newsletter'],
            ['o' => "Cloning into 'newsletter'…", 'd' => 300],
            ['o' => [['Receiving objects: 100%', 'dim'], [' done.', 'ok']], 'd' => 500],
            ['c' => 'composer install'],
            ['bar' => 'Installing dependencies from lock file', 'ms' => 1400],
        ],
    ],
    [
        'label' => 'Set up',
        'text' => 'The <code>.env</code>, the key, the database, the link to the pictures.',
        'title' => 'newsletter — set up',
        'script' => [
            ['c' => 'cp .env.example .env && php artisan key:generate'],
            ['o' => [['INFO', 'ok'], ' Application key set successfully.'], 'd' => 300],
            ['c' => 'php artisan migrate'],
            ['bar' => 'Running migrations', 'ms' => 1100],
            ['c' => 'php artisan storage:link'],
            ['o' => [['INFO', 'ok'], ' The [public/storage] link has been connected to [storage/app/public].'], 'd' => 300],
        ],
    ],
    [
        'label' => 'Build',
        'text' => 'The interface: React, built once with Vite.',
        'title' => 'newsletter — build',
        'script' => [
            ['c' => 'npm install && npm run build'],
            ['bar' => 'vite build', 'ms' => 1500],
            ['o' => [['✓', 'ok'], ' built in 2.4s'], 'd' => 200],
        ],
    ],
    [
        'label' => 'Try the demo',
        'text' => 'Four hundred subscribers, sent messages with opens and clicks, a welcome series. Optional.',
        'title' => 'newsletter — demo data',
        'script' => [
            ['c' => 'php artisan newsletter:seed-data'],
            ['o' => 'Seeding newsletter demo data...', 'd' => 300],
            ['bar' => 'Subscribers, messages, sends and engagement', 'ms' => 1500],
            ['o' => [['  Welcome series ready, with people at every step', 'dim']], 'd' => 200],
            ['o' => [['Login: ', 'dim'], ['admin@newsletter.test', 'key'], [' / ', 'dim'], ['password', 'key']], 'd' => 300],
        ],
    ],
    [
        'label' => 'Run it',
        'text' => 'A worker for the queue, one cron entry for the scheduler. Then sign in.',
        'title' => 'newsletter — run',
        'script' => [
            ['c' => 'php artisan queue:work --tries=3 --timeout=90'],
            ['o' => [['INFO', 'ok'], ' Processing jobs from the [default] queue.'], 'd' => 400],
            ['c' => 'crontab -e', 'p' => '~$'],
            ['o' => [['* * * * * cd /path-to-newsletter && php artisan schedule:run >> /dev/null 2>&1', 'key']], 'd' => 300],
            ['o' => [['✓', 'ok'], ' Scheduled messages, automations, reports and nightly updates run from here.'], 'd' => 300],
        ],
    ],
];
