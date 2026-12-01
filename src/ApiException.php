<?php
declare(strict_types=1);

namespace StartMe;

/** Erreur « métier » renvoyée au client sous forme de message JSON lisible. */
final class ApiException extends \RuntimeException
{
    public function __construct(string $message, private int $status = 400)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }
}
