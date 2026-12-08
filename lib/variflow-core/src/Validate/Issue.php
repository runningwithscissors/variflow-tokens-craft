<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Validate;

use BisonDigital\Variflow\Core\Model\Origin;

final class Issue
{
    /**
     * @param array<string, mixed> $params values used in the message, for translation by adapters
     */
    public function __construct(
        public readonly Severity $severity,
        public readonly string $code,
        public readonly string $message,
        public readonly array $params = [],
        public readonly ?string $token = null,
        public readonly ?string $scheme = null,
        public readonly ?Origin $file = null,
        public readonly string $pointer = '',
        public readonly ?int $line = null,
    ) {
    }

    /** @param array<string, mixed> $params */
    public static function error(string $code, string $message, array $params = [], ?string $token = null, ?string $scheme = null, ?Origin $file = null, string $pointer = '', ?int $line = null): self
    {
        return new self(Severity::Error, $code, $message, $params, $token, $scheme, $file, $pointer, $line);
    }

    /** @param array<string, mixed> $params */
    public static function warning(string $code, string $message, array $params = [], ?string $token = null, ?string $scheme = null, ?Origin $file = null, string $pointer = '', ?int $line = null): self
    {
        return new self(Severity::Warning, $code, $message, $params, $token, $scheme, $file, $pointer, $line);
    }

    public function isError(): bool
    {
        return $this->severity === Severity::Error;
    }

    /** @return array{severity: string, code: string, message: string, params: array<string, mixed>, token: ?string, scheme: ?string, file: ?string, pointer: string, line: ?int} */
    public function toArray(): array
    {
        return [
            'severity' => $this->severity->value,
            'code' => $this->code,
            'message' => $this->message,
            'params' => $this->params,
            'token' => $this->token,
            'scheme' => $this->scheme,
            'file' => $this->file?->value,
            'pointer' => $this->pointer,
            'line' => $this->line,
        ];
    }
}
