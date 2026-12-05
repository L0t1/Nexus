<?php

namespace App\Enums;

enum OrderStatus: string
{
    /** Not yet confirmed (AI suggestion, or saved for later). Holds no stock. */
    case Draft = 'draft';
    /** Accepted. Stock is reserved. */
    case Confirmed = 'confirmed';
    /** Handed to a courier. Stock is deducted. */
    case Dispatched = 'dispatched';
    case InTransit = 'in_transit';
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';
    /** Came back after dispatch (refused, not reachable, or returned later). */
    case Returned = 'returned';
    /** Stopped before dispatch. Reserved stock is released. */
    case Cancelled = 'cancelled';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Confirmed, self::Cancelled],
            self::Confirmed => [self::Dispatched, self::Cancelled],
            self::Dispatched => [self::InTransit, self::OutForDelivery, self::Delivered, self::Returned],
            self::InTransit => [self::OutForDelivery, self::Delivered, self::Returned],
            self::OutForDelivery => [self::Delivered, self::Returned],
            self::Delivered => [self::Returned],
            self::Returned, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedTransitions(), true);
    }

    /** Has the parcel left the merchant (stock physically gone)? */
    public function isShipped(): bool
    {
        return in_array($this, [self::Dispatched, self::InTransit, self::OutForDelivery, self::Delivered], true);
    }

    public function isOpen(): bool
    {
        return ! in_array($this, [self::Delivered, self::Returned, self::Cancelled], true);
    }

    /** Statuses the customer is told about, when a channel allows it. */
    public function notifiesCustomer(): bool
    {
        return in_array($this, [self::Confirmed, self::Dispatched, self::OutForDelivery, self::Delivered], true);
    }

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
