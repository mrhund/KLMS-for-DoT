<?php

namespace App\Mcp;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;

final class PingTool
{
    #[McpTool(name: 'ping', description: 'Check whether DoT-LAN Website (KLMS) is responding.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function ping(): string
    {
        return 'pong';
    }
}
