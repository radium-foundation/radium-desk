<?php

namespace Tests\Unit\IncomingEmail;

use App\Services\IncomingEmail\EmailInboxMessageHtmlService;
use Tests\TestCase;

class EmailInboxPlainTextLinkifyTest extends TestCase
{
    public function test_plain_text_links_are_clickable_and_markup_stays_escaped(): void
    {
        $html = app(EmailInboxMessageHtmlService::class)->renderPlainTextBody(
            "Watch <https://drive.google.com/file/d/abc123>\n"
            ."<script>alert(1)</script>\n"
            .'See https://example.com/photo.jpg. and https://evil.com"><img src=x onerror=alert(1)>'
        );

        $this->assertStringContainsString(
            '<a href="https://drive.google.com/file/d/abc123" target="_blank" rel="noopener noreferrer">https://drive.google.com/file/d/abc123</a>',
            $html,
        );
        $this->assertStringNotContainsString('&lt;https://drive.google.com', $html);
        $this->assertStringContainsString(
            '<a href="https://example.com/photo.jpg" target="_blank" rel="noopener noreferrer">https://example.com/photo.jpg</a>.',
            $html,
        );
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('https://evil.com&quot;&gt;', $html);
        $this->assertStringNotContainsString('href="https://evil.com&quot;', $html);
    }

    public function test_http_links_are_linked_and_non_http_schemes_are_not(): void
    {
        $html = app(EmailInboxMessageHtmlService::class)->renderPlainTextBody(
            'http://example.com/a and javascript:alert(1) and ftp://files.example.com/a',
        );

        $this->assertStringContainsString(
            '<a href="http://example.com/a" target="_blank" rel="noopener noreferrer">http://example.com/a</a>',
            $html,
        );
        $this->assertStringNotContainsString('href="javascript:', $html);
        $this->assertStringNotContainsString('href="ftp:', $html);
        $this->assertStringContainsString('javascript:alert(1)', $html);
    }

    public function test_sanitized_html_links_open_in_a_new_tab(): void
    {
        $html = app(EmailInboxMessageHtmlService::class)->presentHtmlFragment(
            '<p>Watch <a href="https://drive.google.com/file/d/abc" target="_self" rel="opener">video</a></p>'
            .'<script>alert(1)</script>'
            .'<a href="javascript:alert(1)" onclick="alert(1)">bad</a>',
        );

        $this->assertStringContainsString(
            '<a href="https://drive.google.com/file/d/abc" target="_blank" rel="noopener noreferrer">video</a>',
            $html,
        );
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringContainsString('target="_blank" rel="noopener noreferrer"', $html);
    }
}
