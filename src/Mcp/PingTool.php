<?php

namespace App\Mcp;

use Mcp\Capability\Attribute\McpTool;

final class PingTool
{
    #[McpTool(name: 'ping', description: 'Check whether DoT-LAN Website (KLMS) is responding.')]
    public function ping(): string
    {
        return 'pong';
    }
}
