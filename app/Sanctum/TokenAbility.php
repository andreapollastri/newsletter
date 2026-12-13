<?php

namespace App\Sanctum;

/**
 * Personal access token abilities (Sanctum scopes).
 */
final class TokenAbility
{
    public const Api = 'api';

    /** The MCP server, with everything its owner may do there. */
    public const Mcp = 'mcp';

    /** The MCP server to read only: reports, messages, segments — nothing is created or changed. */
    public const McpRead = 'mcp:read';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [self::Api, self::Mcp, self::McpRead];
    }
}
