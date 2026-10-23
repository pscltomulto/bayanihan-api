<?php

namespace App\Enums;

enum PaymentProvider: string
{
    case Paymongo = 'paymongo';
    case Xendit = 'xendit';
}
