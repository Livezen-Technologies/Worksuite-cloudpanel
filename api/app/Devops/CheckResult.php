<?php

namespace App\Devops;

/**
 * DEVOPS: one check's verdict on one target. Plain data: the runner stores it, turns a warn/fail into an incident
 * and an ok into a resolution. `evidence` is what the check saw (numbers, lines, URLs), never secrets.
 */
final class CheckResult
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    /** The check could not decide (no data yet, an older release that does not report it). Never an incident. */
    public const UNKNOWN = 'unknown';

    public function __construct(
        public readonly string $targetType,
        public readonly string $targetId,
        public readonly ?string $targetName,
        public readonly string $status,
        public readonly string $summary,
        public readonly array $evidence = [],
        public readonly ?string $advice = null,
    ) {}

    public static function ok(string $type, string $id, ?string $name, string $summary, array $evidence = []): self
    {
        return new self($type, $id, $name, self::OK, $summary, $evidence);
    }

    public static function warn(string $type, string $id, ?string $name, string $summary, array $evidence = [], ?string $advice = null): self
    {
        return new self($type, $id, $name, self::WARN, $summary, $evidence, $advice);
    }

    public static function fail(string $type, string $id, ?string $name, string $summary, array $evidence = [], ?string $advice = null): self
    {
        return new self($type, $id, $name, self::FAIL, $summary, $evidence, $advice);
    }

    public static function unknown(string $type, string $id, ?string $name, string $summary, array $evidence = []): self
    {
        return new self($type, $id, $name, self::UNKNOWN, $summary, $evidence);
    }

    public function failing(): bool
    {
        return $this->status === self::WARN || $this->status === self::FAIL;
    }
}
