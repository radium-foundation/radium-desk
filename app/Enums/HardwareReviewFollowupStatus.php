<?php

namespace App\Enums;

enum HardwareReviewFollowupStatus: string
{
    case Claimed = 'claimed';
    case Dismissed = 'dismissed';
}
