<?php

declare(strict_types=1);

/**
 * Исключение прикладного слоя административного API.
 * Содержит HTTP-статус и, при необходимости, подробности для клиента.
 */
final class AdminException extends RuntimeException
{
    public function __construct(
        string $message,
        private int $status = 400,
        private array $details = []
    ) {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function details(): array
    {
        return $this->details;
    }
}
