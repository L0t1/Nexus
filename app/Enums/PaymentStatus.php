<?php

namespace App\Enums;

enum PaymentStatus: string
{
    /** Not paid yet (cash on delivery not collected, transfer not received). */
    case Pending = 'pending';
    /** Paid by the customer: COD collected by the courier, or transfer received. */
    case Collected = 'collected';
    /** Will not be paid: the order was cancelled or returned unpaid. */
    case Returned = 'returned';
    /** Money given back to the customer. */
    case Refunded = 'refunded';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
