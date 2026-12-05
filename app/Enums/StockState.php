<?php

namespace App\Enums;

/** What an order has done to stock so far. See the orders_inventory_delivery migration. */
enum StockState: string
{
    case None = 'none';
    case Reserved = 'reserved';
    case Consumed = 'consumed';
    case Released = 'released';
}
