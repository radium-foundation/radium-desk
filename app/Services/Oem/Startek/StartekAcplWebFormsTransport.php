<?php

namespace App\Services\Oem\Startek;

use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

final class StartekAcplWebFormsTransport
{
    private const BASE_ALLOWED_SUBMIT_BUTTONS = [
        'btnLogin',
        'btnSearch',
        'btnExport',
        'btnFilter',
        'btnNextSummary',
    ];

    private const ACTIVATION_ALLOWED_SUBMIT_BUTTONS = [
        'btnActivate',
    ];

    private const RENEWAL_ALLOWED_SUBMIT_BUTTONS = [
        'btnConfirm',
    ];

    private readonly CookieJar $cookieJar;

    private bool $authenticated = false;

    private int $reloginAttempts = 0;

    public function __construct(
        private readonly StartekAdapterConfiguration $configuration,
        private readonly StartekViewStateFormBuilder $formBuilder,
    ) {
        $this->cookieJar = new CookieJar;
    }

    public function resetSession(): void
    {
        $this->authenticated = false;
        $this->reloginAttempts = 0;
    }

    /**
     * @param  array<string, string>  $fields
     */
    public function postForm(string $relativePath, array $fields): string
    {
        $this->assertSubmitButtonsAllowed($fields);
        $this->ensureAuthenticated();

        $response = $this->sendPost($this->absoluteUrl($relativePath), $fields);

        if ($this->requiresReauthentication($response->body())) {
            $this->authenticated = false;
            $this->ensureAuthenticated();
            $response = $this->sendPost($this->absoluteUrl($relativePath), $fields);
        }

        $body = $response->body();
        $this->assertNotErrorPage($body);

        return $body;
    }

    public function getPage(string $relativePath): string
    {
        $this->ensureAuthenticated();

        $response = $this->sendGet($this->absoluteUrl($relativePath));
        if ($this->requiresReauthentication($response->body())) {
            $this->authenticated = false;
            $this->ensureAuthenticated();
            $response = $this->sendGet($this->absoluteUrl($relativePath));
        }

        $body = $response->body();
        $this->assertNotErrorPage($body);

        return $body;
    }

    public function loginPageHtml(): string
    {
        $homeResponse = $this->sendGet($this->absoluteUrl('/acplpurchase/OemHome.aspx'));
        if ($this->isLoginHtml($homeResponse->body())) {
            return $homeResponse->body();
        }

        $loginResponse = $this->sendGet($this->absoluteUrl('/AcplPurchase/OemLogin.aspx?ReturnUrl=%2facplpurchase%2fOemHome.aspx'));

        return $loginResponse->body();
    }

    public function authenticate(): void
    {
        $loginHtml = $this->loginPageHtml();
        $fields = $this->formBuilder->buildFreshSubmission($loginHtml, [
            'txtUsername' => $this->configuration->credentials()['username'],
            'txtPassword' => $this->configuration->credentials()['password'],
            'btnLogin' => 'Sign in',
        ]);

        $response = $this->sendPost(
            $this->absoluteUrl('/AcplPurchase/OemLogin.aspx?ReturnUrl=%2facplpurchase%2fOemHome.aspx'),
            $fields,
        );

        $body = $response->body();
        if ($this->isLoginHtml($body) && ! str_contains($body, 'Partner portal')) {
            throw new RuntimeException('ACPL OEM authentication failed.');
        }

        $this->authenticated = true;
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function assertSubmitButtonsAllowed(array $fields): void
    {
        foreach ($fields as $name => $_value) {
            if (! Str::startsWith($name, 'btn')) {
                continue;
            }

            if (in_array($name, self::RENEWAL_ALLOWED_SUBMIT_BUTTONS, true) && ! $this->configuration->isRenewalEnabled()) {
                throw new LogicException(sprintf('Forbidden ACPL submit button "%s" was blocked by read-only guard.', $name));
            }

            if (! in_array($name, $this->allowedSubmitButtons(), true)) {
                throw new LogicException(sprintf('Non-whitelisted ACPL submit button "%s" was blocked by read-only guard.', $name));
            }
        }
    }

    /**
     * @return list<string>
     */
    private function allowedSubmitButtons(): array
    {
        $allowed = self::BASE_ALLOWED_SUBMIT_BUTTONS;
        if ($this->configuration->isActivationEnabled()) {
            $allowed = array_merge($allowed, self::ACTIVATION_ALLOWED_SUBMIT_BUTTONS);
        }
        if ($this->configuration->isRenewalEnabled()) {
            $allowed = array_merge($allowed, self::RENEWAL_ALLOWED_SUBMIT_BUTTONS);
        }

        return $allowed;
    }

    private function ensureAuthenticated(): void
    {
        if ($this->authenticated) {
            return;
        }

        if ($this->reloginAttempts > 1) {
            throw new RuntimeException('ACPL OEM session could not be established.');
        }

        $this->reloginAttempts++;
        $this->authenticate();
    }

    private function sendGet(string $url): Response
    {
        return Http::withOptions(['cookies' => $this->cookieJar])
            ->timeout($this->configuration->timeoutSeconds())
            ->withHeaders(['User-Agent' => 'RadiumDesk/StartekAcpl'])
            ->get($url)
            ->throw();
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function sendPost(string $url, array $fields): Response
    {
        return Http::withOptions(['cookies' => $this->cookieJar])
            ->asForm()
            ->timeout($this->configuration->timeoutSeconds())
            ->withHeaders(['User-Agent' => 'RadiumDesk/StartekAcpl'])
            ->post($url, $fields)
            ->throw();
    }

    private function absoluteUrl(string $path): string
    {
        if (Str::startsWith($path, 'http')) {
            return $path;
        }

        return $this->configuration->baseUrl().'/'.ltrim($path, '/');
    }

    private function isLoginHtml(string $html): bool
    {
        return str_contains($html, 'id="txtUsername"')
            && str_contains($html, 'id="txtPassword"');
    }

    private function requiresReauthentication(string $html): bool
    {
        if ($this->isLoginHtml($html)) {
            return true;
        }

        return str_contains(Str::lower($html), 'sign in to your partner account')
            && str_contains($html, 'OemLogin.aspx');
    }

    private function assertNotErrorPage(string $html): void
    {
        if (str_contains($html, 'Something went wrong | Access Computech Ltd')) {
            throw new RuntimeException('ACPL returned a generic error page.');
        }
    }
}
