<?php

namespace App\Services\WhatsAppCloud;

use App\Data\InteraktSendResult;
use App\Models\WhatsAppTemplateDispatch;
use App\Services\Interakt\InteraktDocumentHeader;
use Throwable;

class WhatsAppCloudTemplateDispatchAdapter
{
    public function __construct(
        private readonly WhatsAppCloudClient $whatsAppCloudClient,
    ) {}

    /**
     * @param  array{country_code: string, phone_number: string}  $phone
     * @param  array<string, mixed>  $templatePayload
     */
    public function send(
        array $phone,
        array $templatePayload,
        ?InteraktDocumentHeader $documentHeader,
        WhatsAppTemplateDispatch $dispatch,
    ): InteraktSendResult {
        $countryDigits = preg_replace('/\D+/', '', (string) ($phone['country_code'] ?? '')) ?? '';
        $localDigits = preg_replace('/\D+/', '', (string) ($phone['phone_number'] ?? '')) ?? '';
        $toPhone = $countryDigits.$localDigits;

        $templateName = trim((string) ($templatePayload['name'] ?? ''));
        if ($templateName === '') {
            return InteraktSendResult::failure('Template name is missing.');
        }

        $languageCode = trim((string) ($templatePayload['languageCode'] ?? 'en'));
        if ($languageCode === '') {
            $languageCode = 'en';
        }

        $bodyParameters = [];
        if (isset($templatePayload['bodyValues']) && is_array($templatePayload['bodyValues'])) {
            $bodyParameters = array_values(array_map(
                static fn (mixed $value): string => trim((string) $value),
                $templatePayload['bodyValues'],
            ));
        }

        $metaDocumentHeader = null;
        if ($documentHeader !== null) {
            $metaDocumentHeader = [
                'link' => $documentHeader->url,
                'filename' => $documentHeader->fileName,
            ];
        }

        $urlButtonParameters = $this->extractUrlButtonParameters($templatePayload);

        try {
            $message = $this->whatsAppCloudClient->sendTemplate(
                toPhone: $toPhone,
                templateName: $templateName,
                languageCode: $languageCode,
                bodyParameters: $bodyParameters,
                documentHeader: $metaDocumentHeader,
                urlButtonParameters: $urlButtonParameters,
                sentByUserId: $dispatch->triggered_by_user_id,
            );

            return InteraktSendResult::success($message->wamid);
        } catch (Throwable $exception) {
            $httpStatus = null;
            if (preg_match('/HTTP (\d{3})/', $exception->getMessage(), $matches) === 1) {
                $httpStatus = (int) $matches[1];
            }

            $retriable = $httpStatus !== null && ($httpStatus === 429 || $httpStatus >= 500);

            return InteraktSendResult::failure(
                errorMessage: $exception->getMessage(),
                httpStatus: $httpStatus,
                retriable: $retriable,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $templatePayload
     * @return null|list<string>
     */
    private function extractUrlButtonParameters(array $templatePayload): ?array
    {
        $buttonValues = $templatePayload['buttonValues'] ?? null;

        if ($buttonValues instanceof \stdClass) {
            $buttonValues = (array) $buttonValues;
        }

        if (! is_array($buttonValues) || $buttonValues === []) {
            return null;
        }

        $firstButtonValues = null;

        foreach ($buttonValues as $values) {
            if (is_array($values) && $values !== []) {
                $firstButtonValues = $values;

                break;
            }
        }

        if ($firstButtonValues === null) {
            return null;
        }

        return array_values(array_map(
            static fn (mixed $value): string => trim((string) $value),
            $firstButtonValues,
        ));
    }
}