<?php

namespace Tests\Unit\Oem\Startek;

use App\Services\Oem\Startek\StartekSubscriptionExtensionParser;
use Tests\TestCase;

class StartekSubscriptionExtensionParserTest extends TestCase
{
    public function test_live_step3_showmessage_extracts_refrence_and_drops_unload_script(): void
    {
        $parser = new StartekSubscriptionExtensionParser;

        $parsed = $parser->parseRenewalResponse(
            AcplHtmlFixtures::renewalShowMessageWithUnloadPolyfill(),
            'M240303437',
            '1Y',
        );

        $this->assertSame('renewed', $parsed['status']);
        $this->assertSame('1787703', $parsed['oem_reference']);
        $this->assertSame(
            'SUBSCRIPTION DONE SUCCESSFULLY. REFRENCE NO : 1787703.',
            $parsed['message'],
        );
        $this->assertStringNotContainsString('unload', $parsed['message']);
        $this->assertStringNotContainsString('console.error', $parsed['message']);
        $this->assertStringNotContainsString('addEventListener', $parsed['message']);
        $this->assertStringNotContainsString('<script', strtolower($parsed['message']));
    }

    public function test_unload_script_error_text_does_not_fail_a_page_without_a_modal_error(): void
    {
        $parser = new StartekSubscriptionExtensionParser;

        $parsed = $parser->parseRenewalResponse(
            AcplHtmlFixtures::renewalNoisyUnloadWithoutSuccess(),
            'M240303437',
            '1Y',
        );

        $this->assertSame('uncertain', $parsed['status']);
        $this->assertSame('Please wait.', $parsed['message']);
        $this->assertStringNotContainsString('error', strtolower($parsed['message']));
        $this->assertStringNotContainsString('unload', $parsed['message']);
    }
}
