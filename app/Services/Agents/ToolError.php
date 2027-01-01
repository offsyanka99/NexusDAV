<?php

namespace App\Services\Agents;

use RuntimeException;

/**
 * A refusal an agent can act on: its message goes back to the agent as the
 * tool's error text. Never put a secret in it.
 */
final class ToolError extends RuntimeException {}
