<?php

namespace Tests\Unit\Auth;

use App\Support\Auth\SafeLocalRedirectPath;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SafeLocalRedirectPathTest extends TestCase
{
    #[DataProvider('acceptedPathsProvider')]
    public function test_accepts_valid_local_paths(string $input, string $expected): void
    {
        $this->assertSame($expected, SafeLocalRedirectPath::validate($input));
    }

    public static function acceptedPathsProvider(): array
    {
        return [
            'dashboard path' => ['/dashboard', '/dashboard'],
            'path with query' => ['/dashboard?filter=action_required', '/dashboard?filter=action_required'],
            'encoded query preserved' => ['/cases?view=1', '/cases?view=1'],
            'deep path' => ['/dashboard/service-cases/123/customer-360', '/dashboard/service-cases/123/customer-360'],
        ];
    }

    #[DataProvider('rejectedPathsProvider')]
    public function test_rejects_unsafe_paths(?string $input): void
    {
        $this->assertNull(SafeLocalRedirectPath::validate($input));
    }

    public static function rejectedPathsProvider(): array
    {
        return [
            'protocol relative' => ['//evil.com'],
            'https absolute' => ['https://evil.com'],
            'javascript' => ['javascript:alert(1)'],
            'login' => ['/login'],
            'login trailing slash' => ['/login/'],
            'logout' => ['/logout'],
            'backslash' => ['\\evil'],
            'empty' => [''],
            'null decoded login bypass' => ['/login%2F'],
        ];
    }

    public function test_rejects_encoded_protocol_relative_bypass(): void
    {
        $this->assertNull(SafeLocalRedirectPath::validate('%2F%2Fevil.com'));
    }
}
