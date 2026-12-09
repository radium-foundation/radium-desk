<?php

namespace App\Enums;

enum LateLoginBlockStatus: string
{
    case Blocked = 'blocked';
    case Unblocked = 'unblocked';
}
