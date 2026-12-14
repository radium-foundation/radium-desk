<?php

namespace Tests\Unit\Oem\Startek;

final class AcplHtmlFixtures
{
    public static function loginPage(string $viewState = 'LOGIN_VS'): string
    {
        return self::formPage(
            viewState: $viewState,
            body: '<input name="txtUsername" id="txtUsername" /><input name="txtPassword" id="txtPassword" type="password" />',
        );
    }

    public static function homePage(string $viewState = 'HOME_VS'): string
    {
        return self::formPage(viewState: $viewState, body: '<h1>Partner portal</h1>');
    }

    public static function deviceInfoPage(string $viewState = 'DEVICE_VS'): string
    {
        return self::formPage(
            viewState: $viewState,
            body: '<input name="txtSingleSrno" id="txtSingleSrno" /><input name="txtMultiSrno" id="txtMultiSrno" />',
        );
    }

    public static function deviceSearchResult(string $serial = 'M240353772'): string
    {
        return self::formPage(
            viewState: 'RESULT_VS',
            body: <<<HTML
<span id="lblDeviceSrNo">{$serial}</span>
<span id="lblDeviceCode">uuid-device</span>
<span id="lblDeviceFirmare">V2.07</span>
<span id="lblValidity">27-01-2028</span>
<span id="lblWarranty">04-01-2026</span>
<span id="lblBlock">NO</span>
<span id="lblLastReg">2026-12-11 13:00:48</span>
HTML,
        );
    }

    public static function deviceSearchResultBlocked(string $serial = 'M240353772'): string
    {
        return self::formPage(
            viewState: 'RESULT_VS',
            body: <<<HTML
<span id="lblDeviceSrNo">{$serial}</span>
<span id="lblDeviceCode">uuid-device</span>
<span id="lblDeviceFirmare">V2.07</span>
<span id="lblValidity">01-01-2020</span>
<span id="lblWarranty">01-01-2019</span>
<span id="lblBlock">YES</span>
<span id="lblLastReg">2020-01-01 10:00:00</span>
HTML,
        );
    }

    /**
     * Brand-new unactivated stock: no warranty date and no last registration.
     * An already-activated device with expired validity belongs in
     * deviceSearchResultPreviouslyActivatedExpired() and must use Phase 3 renewal.
     */
    public static function deviceSearchResultInactive(string $serial = 'M240353772'): string
    {
        return self::formPage(
            viewState: 'RESULT_VS',
            body: <<<HTML
<span id="lblDeviceSrNo">{$serial}</span>
<span id="lblDeviceCode">STOCK-UNACTIVATED</span>
<span id="lblDeviceFirmare">V2.07</span>
<span id="lblValidity"></span>
<span id="lblWarranty"></span>
<span id="lblBlock">NO</span>
<span id="lblLastReg"></span>
HTML,
        );
    }

    /**
     * Already activated, validity expired. Mirrors live lookup shape for M240402077
     * (validity 2026-11-26, warranty 2025-11-09, device code present).
     */
    public static function deviceSearchResultPreviouslyActivatedExpired(string $serial = 'M240402077'): string
    {
        return self::formPage(
            viewState: 'RESULT_VS',
            body: <<<HTML
<span id="lblDeviceSrNo">{$serial}</span>
<span id="lblDeviceCode">uuid-already-activated</span>
<span id="lblDeviceFirmare">V2.07</span>
<span id="lblValidity">26-11-2026</span>
<span id="lblWarranty">09-11-2025</span>
<span id="lblBlock">NO</span>
<span id="lblLastReg">2025-11-09 10:00:00</span>
HTML,
        );
    }

    public static function deviceSearchResultRenewed(string $serial = 'M240402077'): string
    {
        return self::formPage(
            viewState: 'RESULT_RENEWED_VS',
            body: <<<HTML
<span id="lblDeviceSrNo">{$serial}</span>
<span id="lblDeviceCode">uuid-already-activated</span>
<span id="lblDeviceFirmare">V2.07</span>
<span id="lblValidity">26-11-2027</span>
<span id="lblWarranty">09-11-2025</span>
<span id="lblBlock">NO</span>
<span id="lblLastReg">2026-12-14 19:00:00</span>
HTML,
        );
    }

    public static function subscriptionWalletPage(string $viewState = 'WALLET_VS', string $credit = '36830.80'): string
    {
        return self::formPage(
            viewState: $viewState,
            body: <<<HTML
<span id="lblDealerCredit">{$credit}</span>
<span id="lblOriginalPrice1Year">200</span>
<span id="lblPrice1Year">160</span>
<span id="lblOriginalPrice2Years">400</span>
<span id="lblPrice2Years">320</span>
<span id="lblOriginalWarrantyPrice">300</span>
<span id="lblWarrantyPrice">240</span>
<span id="lblSelfDiscountPercent">20%</span>
<span id="lblOtherDiscountPercent">15%</span>
<textarea name="txtSrnoList"></textarea>
HTML,
        );
    }

    public static function subscriptionFilterStep(string $viewState = 'FILTER_VS'): string
    {
        return self::formPage(
            viewState: $viewState,
            body: <<<'HTML'
<input type="radio" name="subscription" value="1Y" checked="checked" />
<input type="submit" name="btnNextSummary" value="Continue to summary" />
HTML,
        );
    }

    public static function subscriptionSummaryStep(
        string $total = '200.60',
        ?string $confirmValue = null,
        int $selfCount = 0,
        int $otherCount = 1,
    ): string {
        $confirm = '';
        if ($confirmValue !== null) {
            $escaped = htmlspecialchars($confirmValue, ENT_QUOTES);
            $confirm = '<input type="submit" name="btnConfirm" value="'.$escaped.'" id="btnConfirm" />';
        }

        return self::formPage(
            viewState: 'SUMMARY_VS',
            body: <<<HTML
<span id="lblSelfCount">{$selfCount}</span>
<span id="lblOtherCount">{$otherCount}</span>
<span id="lblSubscriptionType">1 Year</span>
<span id="lblSelfPrice">0.00</span>
<span id="lblOtherPrice">200.00</span>
<span id="lblDiscountSelf">0.00</span>
<span id="lblDiscountOther">30.00</span>
<span id="lblGst">30.6</span>
<span id="lblTotalAmount">{$total}</span>
{$confirm}
HTML,
        );
    }

    public static function renewalShowMessageWithUnloadPolyfill(): string
    {
        return <<<'HTML'
<html><body>
<script>
window.addEventListener('unload', function () {
    console.error('error');
});
</script>
<script>
showMessage('SUBSCRIPTION DONE SUCCESSFULLY. REFRENCE NO : 1787703.');
</script>
<form method="post" action="./OemSubscriptionExtension.aspx">
<input type="hidden" name="__VIEWSTATE" value="RENEWAL_SHOW_MESSAGE_VS" />
</form>
</body></html>
HTML;
    }

    public static function renewalNoisyUnloadWithoutSuccess(): string
    {
        return <<<'HTML'
<html><body>
<script>
window.addEventListener('unload', function () {
    console.error('error');
});
</script>
<p>Please wait.</p>
</body></html>
HTML;
    }

    public static function renewalSuccessResult(string $serial = 'M240402077'): string
    {
        return self::formPage(
            viewState: 'RENEWAL_SUCCESS_VS',
            body: <<<HTML
<p>RD service subscription extended successfully for {$serial}.</p>
<p>Transaction reference number: ACPL-REN-99001</p>
<p>Validity date: 26-11-2027</p>
HTML,
        );
    }

    public static function activationStepOnePage(string $viewState = 'ACTIVATION_STEP1_VS'): string
    {
        return self::formPage(
            viewState: $viewState,
            body: <<<'HTML'
<h1>Device activation</h1>
<p>Activate devices that are blocked pending OEM registration.</p>
<textarea name="txtSrnoList" id="txtSrnoList" rows="8" cols="20"></textarea>
<input type="submit" name="btnFilter" value="Check serial numbers" id="btnFilter" />
HTML,
        );
    }

    public static function activationReviewStep(string $serial = 'M240353772', string $viewState = 'ACTIVATION_REVIEW_VS'): string
    {
        return self::formPage(
            viewState: $viewState,
            body: <<<HTML
<span id="lblValidCount">1</span>
<ul id="lstValid"><li>{$serial}</li></ul>
<span id="lblInvalidCount">0</span>
<ul id="lstInvalid"></ul>
<input name="txtInvoice" id="txtInvoice" value="" />
<input type="submit" name="btnActivate" value="Activate valid devices" id="btnActivate" />
HTML,
        );
    }

    public static function activationSuccessResult(string $serial = 'M240353772'): string
    {
        return self::formPage(
            viewState: 'ACTIVATION_SUCCESS_VS',
            body: <<<HTML
<p>Device {$serial} was successfully activated on ACPL.</p>
<p>Transaction reference number: ACPL-OEM-REF-778812</p>
<p>Validity date: 27-01-2028</p>
HTML,
        );
    }

    public static function activationInsufficientBalance(): string
    {
        return self::formPage(
            viewState: 'ACTIVATION_FAIL_VS',
            body: '<p>Insufficient wallet credit to complete activation.</p>',
        );
    }

    private static function formPage(string $viewState, string $body): string
    {
        return <<<HTML
<html><body>
<form method="post" action="./page.aspx">
<input type="hidden" name="__VIEWSTATE" value="{$viewState}" />
<input type="hidden" name="__VIEWSTATEGENERATOR" value="GEN123" />
<input type="hidden" name="__EVENTVALIDATION" value="EV_{$viewState}" />
<input type="hidden" name="__EVENTTARGET" value="" />
<input type="hidden" name="__EVENTARGUMENT" value="" />
<input type="hidden" name="__SCROLLPOSITIONX" value="0" />
<input type="hidden" name="__SCROLLPOSITIONY" value="0" />
{$body}
</form>
</body></html>
HTML;
    }
}
