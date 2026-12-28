<?php

namespace App\Support\Device;

use App\Enums\DeviceClass;
use Illuminate\Http\Request;

/**
 * Classifies a browser as desktop or mobile.
 *
 * A normal desktop user agent with no mobile hint stays desktop. Mobile user
 * agents count as mobile, and so does the explicit client hint sent when
 * "Request Desktop Site" has replaced the user agent with a desktop string.
 * A mobile classification sticks to the browser session so later page loads
 * keep the same class after the hint was only sent on login or heartbeat.
 */
final class DeviceClassResolver
{
    public const HEADER = 'X-Desk-Device-Hint';

    public const FIELD = 'desk_device_hint';

    public const COOKIE = 'desk_device_hint';

    public const SESSION_KEY = 'desk_device_class';

    public const CLIENT_HINT_MOBILE_HEADER = 'Sec-CH-UA-Mobile';

    private const MOBILE_USER_AGENT = '/android|iphone|ipad|ipod|opera mini|iemobile|webos|blackberry|windows phone|mobile/i';

    public function resolve(Request $request): DeviceClass
    {
        if ($this->sessionIsMobile($request)) {
            return DeviceClass::Mobile;
        }

        $class = DeviceClass::Desktop;

        if ($this->userAgentIsMobile($request->userAgent())
            || $this->hintIsMobile($request)
            || $this->clientHintIsMobile($request)) {
            $class = DeviceClass::Mobile;
        }

        $this->remember($request, $class);

        return $class;
    }

    public function isMobile(Request $request): bool
    {
        return $this->resolve($request) === DeviceClass::Mobile;
    }

    public function userAgentIsMobile(?string $userAgent): bool
    {
        if ($userAgent === null || trim($userAgent) === '') {
            return false;
        }

        return preg_match(self::MOBILE_USER_AGENT, $userAgent) === 1;
    }

    private function sessionIsMobile(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        return $request->session()->get(self::SESSION_KEY) === DeviceClass::Mobile->value;
    }

    private function clientHintIsMobile(Request $request): bool
    {
        return trim((string) $request->headers->get(self::CLIENT_HINT_MOBILE_HEADER)) === '?1';
    }

    private function hintIsMobile(Request $request): bool
    {
        $candidates = [
            $request->headers->get(self::HEADER),
            $request->input(self::FIELD),
            $request->cookie(self::COOKIE),
        ];

        foreach ($candidates as $candidate) {
            if ($this->valueIsMobile($candidate)) {
                return true;
            }
        }

        return false;
    }

    private function valueIsMobile(mixed $value): bool
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return false;
        }

        return in_array(strtolower(trim((string) $value)), ['mobile', '1', 'true'], true);
    }

    private function remember(Request $request, DeviceClass $class): void
    {
        if ($class !== DeviceClass::Mobile || ! $request->hasSession()) {
            return;
        }

        if ($request->session()->get(self::SESSION_KEY) !== DeviceClass::Mobile->value) {
            $request->session()->put(self::SESSION_KEY, DeviceClass::Mobile->value);
        }
    }
}
