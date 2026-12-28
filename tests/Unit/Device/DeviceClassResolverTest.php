<?php

namespace Tests\Unit\Device;

use App\Enums\DeviceClass;
use App\Support\Device\DeviceClassResolver;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DeviceClassResolverTest extends TestCase
{
    private const DESKTOP_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    private const DESKTOP_SITE_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Safari/605.1.15';

    public function test_missing_hint_on_a_desktop_user_agent_stays_desktop(): void
    {
        $request = $this->request(self::DESKTOP_UA);

        $this->assertSame(DeviceClass::Desktop, $this->resolver()->resolve($request));
        $this->assertNull($request->session()->get(DeviceClassResolver::SESSION_KEY));
    }

    public function test_desktop_hint_does_not_reclassify_a_laptop(): void
    {
        $request = $this->request(self::DESKTOP_UA, [
            DeviceClassResolver::COOKIE => 'desktop',
        ]);
        $request->headers->set(DeviceClassResolver::HEADER, 'desktop');

        $this->assertSame(DeviceClass::Desktop, $this->resolver()->resolve($request));
        $this->assertNull($request->session()->get(DeviceClassResolver::SESSION_KEY));
    }

    public function test_empty_user_agent_without_a_hint_stays_desktop(): void
    {
        $request = $this->request('');

        $this->assertSame(DeviceClass::Desktop, $this->resolver()->resolve($request));
    }

    public function test_sec_ch_ua_mobile_hint_one_classifies_desktop_user_agent_as_mobile_and_sticks(): void
    {
        $request = $this->request(self::DESKTOP_UA);
        $request->headers->set(DeviceClassResolver::CLIENT_HINT_MOBILE_HEADER, '?1');

        $this->assertSame(DeviceClass::Mobile, $this->resolver()->resolve($request));
        $this->assertSame(DeviceClass::Mobile->value, $request->session()->get(DeviceClassResolver::SESSION_KEY));
    }

    public function test_sec_ch_ua_mobile_hint_zero_keeps_desktop_user_agent_desktop(): void
    {
        $request = $this->request(self::DESKTOP_UA);
        $request->headers->set(DeviceClassResolver::CLIENT_HINT_MOBILE_HEADER, '?0');

        $this->assertSame(DeviceClass::Desktop, $this->resolver()->resolve($request));
        $this->assertNull($request->session()->get(DeviceClassResolver::SESSION_KEY));
    }

    public function test_missing_sec_ch_ua_mobile_header_keeps_desktop_user_agent_desktop(): void
    {
        $request = $this->request(self::DESKTOP_UA);

        $this->assertSame(DeviceClass::Desktop, $this->resolver()->resolve($request));
        $this->assertNull($request->session()->get(DeviceClassResolver::SESSION_KEY));
    }

    #[DataProvider('mobileUserAgents')]
    public function test_mobile_user_agents_are_mobile_even_when_the_hint_says_desktop(string $userAgent): void
    {
        $request = $this->request($userAgent);
        $request->headers->set(DeviceClassResolver::HEADER, 'desktop');

        $this->assertSame(DeviceClass::Mobile, $this->resolver()->resolve($request));
        $this->assertSame(DeviceClass::Mobile->value, $request->session()->get(DeviceClassResolver::SESSION_KEY));
    }

    public function test_request_desktop_site_hint_is_mobile_and_sticks_for_later_requests(): void
    {
        $session = $this->app['session']->driver();
        $session->start();
        $login = Request::create('/login', 'POST', [
            DeviceClassResolver::FIELD => 'mobile',
        ], [], [], [
            'HTTP_USER_AGENT' => self::DESKTOP_SITE_UA,
        ]);
        $login->setLaravelSession($session);

        $this->assertSame(DeviceClass::Mobile, $this->resolver()->resolve($login));

        $later = Request::create('/dashboard', 'GET', [], [], [], [
            'HTTP_USER_AGENT' => self::DESKTOP_SITE_UA,
        ]);
        $later->setLaravelSession($session);

        $this->assertSame(DeviceClass::Mobile, $this->resolver()->resolve($later));
    }

    public function test_header_and_cookie_hints_classify_a_desktop_user_agent_as_mobile(): void
    {
        $header = $this->request(self::DESKTOP_SITE_UA);
        $header->headers->set(DeviceClassResolver::HEADER, 'mobile');
        $this->assertSame(DeviceClass::Mobile, $this->resolver()->resolve($header));

        $session = $header->session();
        $session->flush();
        $session->start();

        $cookie = $this->request(self::DESKTOP_SITE_UA, [
            DeviceClassResolver::COOKIE => 'mobile',
        ]);
        $this->assertSame(DeviceClass::Mobile, $this->resolver()->resolve($cookie));
    }

    public function test_client_hint_is_wired_into_login_and_heartbeats_without_a_banner(): void
    {
        $login = file_get_contents(resource_path('views/auth/login.blade.php'));
        $hint = file_get_contents(resource_path('views/layouts/partials/desk-device-hint.blade.php'));
        $heartbeat = file_get_contents(resource_path('js/presence-heartbeat.js'));
        $probe = file_get_contents(resource_path('js/desk-device-hint.js'));

        $this->assertIsString($login);
        $this->assertStringContainsString('name="desk_device_hint"', $login);
        $this->assertStringContainsString('value="desktop"', $login);
        $this->assertStringNotContainsString('mobile device', (string) $login);
        $this->assertStringNotContainsString('Request Desktop Site', (string) $login);
        $this->assertStringContainsString("matchMedia('(pointer: coarse)')", $hint);
        $this->assertStringContainsString('1024', $hint);
        $this->assertStringContainsString('X-Desk-Device-Hint', $heartbeat);
        $this->assertStringContainsString('deskDeviceHint()', $heartbeat);
        $this->assertStringContainsString("matchMedia('(pointer: coarse)')", $probe);
        $this->assertStringContainsString('< 1024', $probe);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function mobileUserAgents(): array
    {
        return [
            'android' => ['Mozilla/5.0 (Linux; Android 14; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36'],
            'iphone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1'],
            'ipad' => ['Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1'],
            'ipod' => ['Mozilla/5.0 (iPod touch; CPU iPhone OS 15_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/15.0 Mobile/15E148 Safari/604.1'],
            'opera mini' => ['Opera/9.80 (Android; Opera Mini/7.5.33361/31.1448; U; en) Presto/2.8.119 Version/11.1010'],
            'iemobile' => ['Mozilla/5.0 (compatible; MSIE 10.0; Windows Phone 8.0; Trident/6.0; IEMobile/10.0; ARM; Touch)'],
        ];
    }

    /**
     * @param  array<string, string>  $cookies
     */
    private function request(string $userAgent, array $cookies = []): Request
    {
        $session = $this->app['session']->driver();
        $session->start();
        $request = Request::create('/login', 'GET', [], $cookies, [], [
            'HTTP_USER_AGENT' => $userAgent,
        ]);
        $request->setLaravelSession($session);

        return $request;
    }

    private function resolver(): DeviceClassResolver
    {
        return app(DeviceClassResolver::class);
    }
}
