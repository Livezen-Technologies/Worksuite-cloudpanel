<?php

namespace App\Services\Finance;

/** One answer from WorkSuite Finance: status, decoded body ({"error": {code, message, fields?}} on failure). */
final class FinanceResponse
{
    public function __construct(public readonly int $status, public readonly array $body, public readonly bool $replayed = false) {}

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function errorCode(): ?string
    {
        $c = $this->body['error']['code'] ?? null;

        return is_string($c) ? $c : null;
    }

    public function errorMessage(): string
    {
        return (string) ($this->body['error']['message'] ?? ('HTTP '.$this->status));
    }

    /** A short line for logs and the cut-over page: never the body itself (it may name a customer). */
    public function summary(): string
    {
        return mb_substr($this->status.' '.($this->errorCode() ?? '').' '.$this->errorMessage(), 0, 290);
    }

    /** Throws FinanceRefused unless 2xx. */
    public function orFail(string $what): self
    {
        if (! $this->ok()) {
            throw new FinanceRefused($what.': '.$this->summary(), $this);
        }

        return $this;
    }
}
