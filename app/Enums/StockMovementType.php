<?php

namespace App\Enums;

enum StockMovementType: string
{
    /** Stock held for a confirmed order. */
    case Reserve = 'reserve';
    /** Hold removed (order cancelled). */
    case Release = 'release';
    /** Deducted from stock on hand (order dispatched). */
    case Sale = 'sale';
    /** Put back on hand (order returned). */
    case Return = 'return';
    /** Manual correction or count. */
    case Adjustment = 'adjustment';
    /** Goods received. */
    case Restock = 'restock';
}
