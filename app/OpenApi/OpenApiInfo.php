<?php

namespace App\OpenApi;

use OpenApi\Attributes as OA;

#[OA\OpenApi(
    openapi: '3.0.0',
    info: new OA\Info(
        title: 'Newsletter API',
        description: 'REST API for subscribers, tags, custom fields, segments, templates, campaigns, messages and reports. Authenticate with a Bearer token created in the application (API tokens with the `api` ability). Everything is under `/api/v1`; the same paths without `/v1` are what version 2 had and keep answering during 3.x with a `Deprecation` header. Errors are problem details (RFC 9457, `application/problem+json`); requests are limited per token and answers carry `X-RateLimit-*` headers.',
        version: '3.0.0'
    ),
    servers: [
        new OA\Server(url: '/', description: 'Application root'),
    ],
    security: [['sanctum' => []]],
    tags: [
        new OA\Tag(name: 'Auth', description: 'Authenticated user'),
        new OA\Tag(name: 'Reports', description: 'Newsletter analytics and statistics'),
        new OA\Tag(name: 'Tags', description: 'Subscriber tags'),
        new OA\Tag(name: 'Subscribers', description: 'Newsletter subscribers'),
        new OA\Tag(name: 'Templates', description: 'Email HTML templates'),
        new OA\Tag(name: 'Automations', description: 'Sequences of emails, waits and tags (v1)'),
        new OA\Tag(name: 'Campaigns', description: 'Newsletter campaigns'),
        new OA\Tag(name: 'Messages', description: 'Messages within a campaign'),
        new OA\Tag(name: 'Fields', description: 'Custom fields of subscribers'),
        new OA\Tag(name: 'Segments', description: 'Saved rules that pick subscribers'),
        new OA\Tag(name: 'Suppression', description: 'Addresses that must never be contacted again'),
    ]
)]
#[OA\SecurityScheme(
    securityScheme: 'sanctum',
    type: 'http',
    scheme: 'bearer',
    bearerFormat: 'Sanctum personal access token',
    description: 'Use `Authorization: Bearer {token}` with a token from the admin panel.'
)]
class OpenApiInfo {}
