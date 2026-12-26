<?php

namespace Tests\Feature\WhatsAppCloud;

use Tests\TestCase;

class WhatsAppCloudQuickRepliesConfigTest extends TestCase
{
    public function test_quick_replies_and_templates_match_whatsapp_cloud_contract(): void
    {
        $quickReplies = config('whatsapp_cloud.quick_replies', []);
        $this->assertIsArray($quickReplies);

        $forbiddenShortcuts = ['upi-bank', 'upi-bank-hi'];
        foreach ($quickReplies as $entry) {
            $this->assertIsArray($entry);
            $shortcut = (string) ($entry['shortcut'] ?? '');
            $this->assertNotContains($shortcut, $forbiddenShortcuts);

            $body = (string) ($entry['body'] ?? '');
            $this->assertFalse(
                str_contains($body, '\\n'),
                "Quick reply [{$shortcut}] must not contain literal \\n sequences.",
            );
            $this->assertDoesNotMatchRegularExpression(
                '/\\\\\R/',
                $body,
                "Quick reply [{$shortcut}] must not contain a backslash immediately before a line break.",
            );
            $this->assertStringNotContainsString('www.radiumbox.com', $body);
        }

        $templateNames = array_map(
            static fn (array $row): string => (string) ($row['name'] ?? ''),
            array_filter(config('whatsapp_cloud.templates', []), 'is_array'),
        );
        $this->assertNotContains('hello_world', $templateNames);
    }
}