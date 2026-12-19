<?php

namespace Jtargosz\Wrapped\Support;

/**
 * Something the reader should know about the data, for example a shallow
 * clone or a skipped section. Notes may contain local paths, so they are
 * private and never appear on cards.
 */
final class Note
{
    public const INFO = 'info';

    public const WARNING = 'warning';

    public function __construct(
        public readonly string $code,
        public readonly string $level,
        public readonly string $message,
        public readonly ?string $hint = null,
    ) {}

    public static function info(string $code, string $message, ?string $hint = null): self
    {
        return new self($code, self::INFO, $message, $hint);
    }

    public static function warning(string $code, string $message, ?string $hint = null): self
    {
        return new self($code, self::WARNING, $message, $hint);
    }

    /**
     * @return array{code: string, level: string, message: string, hint: string|null}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'level' => $this->level,
            'message' => $this->message,
            'hint' => $this->hint,
        ];
    }
}
