<?php

namespace App\Enums;

enum LateLoginBlockTrigger: string
{
    case RepeatFifthOver15 = 'repeat_5th_over_15m';
    case Severe30 = 'severe_30m_plus';

    public function label(): string
    {
        $repeat = max(0, (int) config('presence.late_login_block_repeat_minutes', 15));
        $severe = max(1, (int) config('presence.late_login_block_severe_minutes', 30));

        return match ($this) {
            self::RepeatFifthOver15 => '5th+ late login over '.$repeat.' min',
            self::Severe30 => $severe.'+ minutes late',
        };
    }
}
