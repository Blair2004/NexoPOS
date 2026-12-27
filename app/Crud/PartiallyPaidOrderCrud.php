<?php

namespace App\Crud;

use App\Models\Order;

class PartiallyPaidOrderCrud extends HoldOrderCrud
{
    /**
     * Define the autoload status
     */
    const AUTOLOAD = true;

    /**
     * Define the identifier
     */
    const IDENTIFIER = 'ns.partially-paid-orders';

    /**
     * Define Constructor
     */
    public function __construct()
    {
        parent::__construct();
    }

    protected string $paymentStatus = Order::PAYMENT_PARTIALLY;
}
