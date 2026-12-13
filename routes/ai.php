<?php

use App\Http\Middleware\EnsureMcpIsEnabled;
use App\Mcp\Servers\NewsletterMcpServer;
use App\Sanctum\TokenAbility;
use Laravel\Mcp\Facades\Mcp;

/*
| The MCP server for AI clients. A personal access token with the `mcp` permission does there what
| its owner may do; one with `mcp:read` only reads. Requests are counted per token, with the API's.
*/
Mcp::web('/mcp/newsletter', NewsletterMcpServer::class)
    ->middleware([EnsureMcpIsEnabled::class, 'auth:sanctum', 'ability:'.TokenAbility::Mcp.','.TokenAbility::McpRead, 'throttle:api'])
    ->name('mcp.newsletter');
