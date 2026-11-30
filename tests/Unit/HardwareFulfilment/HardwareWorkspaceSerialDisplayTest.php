<?php

namespace Tests\Unit\HardwareFulfilment;

use App\Support\HardwareFulfilment\HardwareWorkspaceSerialDisplay;
use PHPUnit\Framework\TestCase;

class HardwareWorkspaceSerialDisplayTest extends TestCase
{
    public function test_short_serials_remain_unchanged(): void
    {
        $this->assertSame('10532347', HardwareWorkspaceSerialDisplay::gridCompact('10532347'));
        $this->assertSame('1234567890', HardwareWorkspaceSerialDisplay::gridCompact('1234567890'));
    }

    public function test_long_serials_compact_to_ellipsis_and_last_eight(): void
    {
        $this->assertSame(
            '…74080814',
            HardwareWorkspaceSerialDisplay::gridCompact('0000A82574080814'),
        );
    }

    public function test_empty_serial_renders_dash(): void
    {
        $this->assertSame('—', HardwareWorkspaceSerialDisplay::gridCompact(null));
        $this->assertSame('—', HardwareWorkspaceSerialDisplay::gridCompact(''));
    }
}
