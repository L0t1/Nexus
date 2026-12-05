<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A business-rule failure while creating or changing an order. The message
 * is written for the merchant (or the customer, on order forms) and is safe
 * to show. `field` names the input it relates to, for validation errors.
 */
class OrderException extends RuntimeException
{
    public function __construct(string $message, public readonly string $field = 'order')
    {
        parent::__construct($message);
    }

    public static function insufficientStock(string $name, int $available, string $field = 'items'): self
    {
        return new self($available > 0
            ? "Only {$available} of \"{$name}\" left in stock."
            : "\"{$name}\" is out of stock.", $field);
    }
}
