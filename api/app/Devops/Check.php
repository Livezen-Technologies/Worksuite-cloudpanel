<?php

namespace App\Devops;

/**
 * DEVOPS phase 1a: a deterministic, read-only check. It reads what the panel already knows (heartbeats, inventory,
 * deployments, domains, backups) or asks the network read-only questions, and returns one result per target.
 * It never changes anything, never dispatches an agent command and never calls a model.
 */
interface Check
{
    /** Stable key, e.g. `node.disk`. Stored on results and incidents. */
    public function key(): string;

    /** What a person reads in the list. */
    public function label(): string;

    /** When it runs: `fast` (every 2 minutes) or `slow` (every 15 minutes). */
    public function group(): string;

    /** @return iterable<CheckResult> */
    public function run(): iterable;
}
