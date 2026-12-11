<?php

namespace App\Enums;

enum CashBookHandoverStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
}