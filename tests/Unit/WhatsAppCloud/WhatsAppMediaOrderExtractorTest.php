<?php

namespace Tests\Unit\WhatsAppCloud;

use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppMediaOrderExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppMediaOrderExtractorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'whatsapp_cloud.media_auto_read.enabled' => true,
            'whatsapp_cloud.media_auto_read.vision_api_key' => 'vision-test',
            'whatsapp_cloud.media_auto_read.vision_model' => 'gemini-2.5-flash-lite',
            'whatsapp_cloud.media_auto_read.pdftotext_binary' => '/usr/bin/false',
        ]);
    }

    public function test_normalize_attachment_type_maps_invalid_values_to_other(): void
    {
        $extractor = app(WhatsAppMediaOrderExtractor::class);

        $this->assertSame('error_screenshot', $extractor->normalizeAttachmentType('error_screenshot'));
        $this->assertSame('payment_proof', $extractor->normalizeAttachmentType('payment-proof'));
        $this->assertSame('other', $extractor->normalizeAttachmentType('unknown_type'));
    }

    public function test_infer_is_l0_device_flags_mfs100_and_clears_l1_models(): void
    {
        $extractor = app(WhatsAppMediaOrderExtractor::class);

        $this->assertTrue($extractor->inferIsL0Device('Mantra MFS100', 'device label'));
        $this->assertFalse($extractor->inferIsL0Device('Mantra MFS110 L1', ''));
        $this->assertFalse($extractor->inferIsL0Device('Mantra MIS100V2', ''));
    }

    public function test_image_extract_includes_device_model_and_l0_flags(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'order_codes' => [],
                            'serial_numbers' => ['10500999'],
                            'summary' => 'MFS100 device label',
                            'attachment_type' => 'device_serial',
                            'device_model' => 'Mantra MFS100',
                            'is_l0_device' => true,
                        ]),
                    ]]],
                ]],
            ]),
        ]);

        $result = app(WhatsAppMediaOrderExtractor::class)->extract($this->imageMessage(), 'img-bytes');

        $this->assertNotNull($result);
        $this->assertSame('Mantra MFS100', $result['device_model']);
        $this->assertTrue($result['is_l0_device']);
    }

    public function test_image_extract_includes_attachment_type_from_vision_json(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'order_codes' => [],
                            'serial_numbers' => [],
                            'summary' => 'RD error on screen',
                            'attachment_type' => 'error_screenshot',
                        ]),
                    ]]],
                ]],
            ]),
        ]);

        $message = $this->imageMessage();
        $result = app(WhatsAppMediaOrderExtractor::class)->extract($message, 'img-bytes');

        $this->assertNotNull($result);
        $this->assertSame('error_screenshot', $result['attachment_type']);
    }

    public function test_pdf_classifies_invoice_and_payment_attachment_types(): void
    {
        $extractor = app(WhatsAppMediaOrderExtractor::class);
        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.PDF',
            'phone_number_id' => '1',
            'wa_id' => '919999999999',
            'customer_phone' => '9999999999',
            'direction' => 'inbound',
            'message_type' => 'document',
            'media_mime' => 'application/pdf',
            'media_status' => 'synced',
        ]);

        $stubDir = sys_get_temp_dir().'/wa-extract-'.uniqid();
        mkdir($stubDir);
        file_put_contents($stubDir.'/pdftotext', "#!/bin/sh\nfor a; do prev=\"\$last\"; last=\"\$a\"; done\ntail -n +2 \"\$prev\"\n");
        chmod($stubDir.'/pdftotext', 0755);
        config(['whatsapp_cloud.media_auto_read.pdftotext_binary' => $stubDir.'/pdftotext']);

        $invoicePdf = "%PDF-1.4\nTax Invoice GST RDS22198";
        $invoice = $extractor->extract($message, $invoicePdf);
        $this->assertSame('invoice_or_order', $invoice['attachment_type'] ?? null);

        $paymentPdf = "%PDF-1.4\nUPI transaction successful utr 123";
        $payment = $extractor->extract($message, $paymentPdf);
        $this->assertSame('payment_proof', $payment['attachment_type'] ?? null);

        @unlink($stubDir.'/pdftotext');
        @rmdir($stubDir);
    }

    private function imageMessage(): WhatsAppCloudMessage
    {
        return WhatsAppCloudMessage::query()->create([
            'wamid' => 'wamid.IMG',
            'phone_number_id' => '1',
            'wa_id' => '919999999999',
            'customer_phone' => '9999999999',
            'direction' => 'inbound',
            'message_type' => 'image',
            'media_mime' => 'image/jpeg',
            'media_status' => 'synced',
        ]);
    }
}