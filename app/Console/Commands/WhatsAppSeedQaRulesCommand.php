<?php

namespace App\Console\Commands;

use App\Models\WhatsAppAutoReplyRule;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('whatsapp:seed-qa-rules {--force : Overwrite existing rules seeded by code}')]
#[Description('Seed WhatsApp Q&A auto-reply rules for Phase 1 and Phase 2 (idempotent by code)')]
class WhatsAppSeedQaRulesCommand extends Command
{
    private const RD_LINK = 'https://www.radiumbox.com/rd-service/online-register-biometric-device';

    private const DEVICES_LINK = 'https://www.radiumbox.com/biometric-devices';

    private const SHIPPING_LINK = 'https://www.radiumbox.com/shipping-policy';

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ([self::phaseOneRules(), self::phaseTwoRules()] as $ruleSet) {
            foreach ($ruleSet as $rule) {
                $code = (string) $rule['code'];
                $existing = WhatsAppAutoReplyRule::query()->where('code', $code)->first();

                if ($existing !== null && ! $force) {
                    $skipped++;

                    continue;
                }

                $payload = [
                    'phase' => $rule['phase'],
                    'segment' => $rule['segment'],
                    'category' => $rule['category'],
                    'trigger_phrases' => $rule['trigger_phrases'],
                    'reply_en' => $rule['reply_en'],
                    'reply_hi' => $rule['reply_hi'],
                    'after_reply_action' => $rule['after_reply_action'],
                    'is_approved' => false,
                ];

                if ($existing === null) {
                    WhatsAppAutoReplyRule::query()->create(array_merge(['code' => $code], $payload));
                    $created++;
                } else {
                    $existing->fill($payload)->save();
                    $updated++;
                }
            }
        }

        $this->info("WhatsApp Q&A rules: {$created} created, {$updated} updated, {$skipped} skipped (use --force to refresh existing).");

        return self::SUCCESS;
    }

    /**
     * @return list<array{
     *     code: string,
     *     phase: string,
     *     segment: string,
     *     category: string,
     *     trigger_phrases: list<string>,
     *     reply_en: string,
     *     reply_hi: string,
     *     after_reply_action: string,
     * }>
     */
    private static function phaseOneRules(): array
    {
        return array_map(
            static fn (array $rule): array => $rule + [
                'phase' => 'phase_1',
                'segment' => 'non_customer',
            ],
            self::phaseOneRuleDefinitions(),
        );
    }

    /**
     * @return list<array{
     *     code: string,
     *     category: string,
     *     trigger_phrases: list<string>,
     *     reply_en: string,
     *     reply_hi: string,
     *     after_reply_action: string,
     * }>
     */
    private static function phaseOneRuleDefinitions(): array
    {
        return [
            [
                'code' => 'QA-001',
                'category' => 'RD Service Pricing & Registration',
                'trigger_phrases' => [
                    'rd service price', 'rd renew', 'rd renewal', 'biometric register link', 'rd service link',
                    'rd registration', 'rd renew karna', 'rd service kitne ka',
                ],
                'reply_en' => 'Hi, I\'m Ira from Radium. You can register or renew your biometric RD Service directly here: '.self::RD_LINK.' — select your device model to see exact pricing and instant activation options.',
                'reply_hi' => 'नमस्ते, मैं रेडियम से इरा हूँ। आप यहाँ से सीधे अपनी बायोमेट्रिक RD सर्विस रजिस्टर या रिन्यू कर सकते हैं: '.self::RD_LINK.' — सही कीमत और तुरंत एक्टिवेशन के लिए अपना डिवाइस मॉडल चुनें।',
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-002',
                'category' => 'Device Pricing & Purchase',
                'trigger_phrases' => [
                    'mfs110 price', 'fm220u rate', 'new fingerprint machine', 'cost of biometric',
                    'buy mantra device', 'fingerprint device price', 'new device chahiye', 'biometric device rate',
                ],
                'reply_en' => 'Hi, I\'m Ira from Radium. You can purchase L1 biometric devices with RD Service and up to 3 years warranty here: '.self::DEVICES_LINK.' — ready stock, fast shipping, and dedicated technical support!',
                'reply_hi' => 'नमस्ते, मैं रेडियम से इरा हूँ। आप यहाँ से RD सर्विस और 3 साल तक की वारंटी के साथ नया L1 बायोमेट्रिक डिवाइस खरीद सकते हैं: '.self::DEVICES_LINK.' — रेडी स्टॉक, तेज़ डिलीवरी और पूरी टेक्निकल सपोर्ट के साथ!',
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-003',
                'category' => 'Delivery Time & COD',
                'trigger_phrases' => [
                    'kitne din me milega', 'cod available', 'delivery charges', 'urgent delivery',
                    'fast courier', 'delivery time', 'cash on delivery', 'shipping charges',
                ],
                'reply_en' => 'Hi, I\'m Ira from Radium. Estimated delivery time is 5–7 days depending on your location and courier availability. Shipping is free and COD is currently not available. Policy: '.self::SHIPPING_LINK,
                'reply_hi' => 'नमस्ते, मैं रेडियम से इरा हूँ। डिलीवरी का अनुमानित समय 5 से 7 दिन है (आपकी लोकेशन और कूरियर के अनुसार)। डिलीवरी बिल्कुल फ्री है और फिलहाल COD उपलब्ध नहीं है। पॉलिसी: '.self::SHIPPING_LINK,
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-005',
                'category' => 'Existing Order from Secondary Number — Handoff',
                'trigger_phrases' => [
                    'i already ordered', 'dusre number se', 'already placed order', 'other number se message',
                ],
                'reply_en' => 'Thanks for sharing! Our Radium team is checking your order details and will reply shortly.',
                'reply_hi' => 'जानकारी साझा करने के लिए धन्यवाद! हमारी रेडियम टीम आपके ऑर्डर की जाँच कर रही है और जल्द ही आपको जवाब देगी।',
                'after_reply_action' => 'hand_off_to_human',
            ],
            [
                'code' => 'QA-008',
                'category' => 'Driver & Installation Guide',
                'trigger_phrases' => [
                    'driver link', 'mfs110 install', 'rd software download', 'driver download',
                    'driver chahiye', 'driver bhejo', 'install kaise kare', 'rd driver',
                ],
                'reply_en' => 'Hi, I\'m Ira from Radium. You can download the latest official biometric drivers and setup guides here: https://www.radiumbox.com/download — please restart your system after installation. If you still face any error, share a screenshot here.',
                'reply_hi' => 'नमस्ते, मैं रेडियम से इरा हूँ। आप आधिकारिक बायोमेट्रिक ड्राइवर और सेटअप गाइड यहाँ से डाउनलोड कर सकते हैं: https://www.radiumbox.com/download — इंस्टॉलेशन के बाद सिस्टम को रीस्टार्ट करें। यदि कोई त्रुटि आए तो स्क्रीनशॉट साझा करें।',
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-011',
                'category' => 'Bulk Orders / Dealership — Handoff',
                'trigger_phrases' => [
                    'bulk order', 'dealer price', 'bulk qty', 'dealership', '10 pieces', 'wholesale price', 'bulk rate',
                ],
                'reply_en' => 'Hi, I\'m Ira from Radium. We offer special pricing for bulk orders! Please wait a moment — our sales representative will connect with you shortly.',
                'reply_hi' => 'नमस्ते, मैं रेडियम से इरा हूँ। बल्क ऑर्डर के लिए हम आपको सबसे अच्छे दाम दे सकते हैं। कृपया थोड़ा इंतज़ार करें, हमारी सेल्स टीम का प्रतिनिधि जल्द ही आपसे संपर्क करेगा।',
                'after_reply_action' => 'hand_off_to_human',
            ],
            [
                'code' => 'QA-012',
                'category' => 'Hardware Connectivity Issue — Handoff',
                'trigger_phrases' => [
                    'light not blinking', 'light nahi aa raha', 'device connect nhi', 'device not connected',
                    'finger nahi le raha', 'not detecting',
                ],
                'reply_en' => 'Hi, I\'m Ira from Radium. Please test the device on a laptop/desktop USB port and check if your RD Service plan is active. Our team will also assist you shortly.',
                'reply_hi' => 'नमस्ते, मैं रेडियम से इरा हूँ। कृपया डिवाइस को लैपटॉप या डेस्कटॉप में लगाकर कनेक्टिविटी चेक करें और यह भी देखें कि RD प्लान सक्रिय है या नहीं। हमारी टीम भी जल्द ही आपकी सहायता करेगी।',
                'after_reply_action' => 'hand_off_to_human',
            ],
            [
                'code' => 'QA-013',
                'category' => 'Device Capture / Revoke Error — Handoff',
                'trigger_phrases' => [
                    'device capture issue', 'capture revoke', 'capture error', 'hardware error',
                ],
                'reply_en' => 'Hi, I\'m Ira from Radium. This error is related to device hardware — please contact your device seller if it is under warranty. You can also upgrade to a new L1 device with up to 3 years warranty here: https://www.radiumbox.com/biometric-devices/fingerprint-scanner',
                'reply_hi' => 'नमस्ते, मैं रेडियम से इरा हूँ। यह एरर डिवाइस के हार्डवेयर से जुड़ा है, इसलिए यदि डिवाइस वारंटी में है तो विक्रेता से संपर्क करें। आप 3 साल तक की वारंटी के साथ नया L1 डिवाइस यहाँ से खरीद सकते हैं: https://www.radiumbox.com/biometric-devices/fingerprint-scanner',
                'after_reply_action' => 'hand_off_to_human',
            ],
            [
                'code' => 'QA-014',
                'category' => 'Serial Number Not Visible / Sticker Missing',
                'trigger_phrases' => [
                    'serial number not visible', 'sticker mit gaya', 'sticker nahi hai',
                    'where can i find my serial', 'serial number kaun sa',
                ],
                'reply_en' => 'Hi, I\'m Ira from Radium. Please apply for RD Service here leaving the Serial Number field blank: https://rdservice.in/rd-service — once done, share your Transaction ID and our team will extract the serial number and activate it remotely.',
                'reply_hi' => 'नमस्ते, मैं रेडियम से इरा हूँ। कृपया नीचे दिए गए लिंक से RD Service के लिए आवेदन करें और Serial Number खाली छोड़ दें: https://rdservice.in/rd-service — आवेदन के बाद Transaction ID साझा करें, हमारी टीम रिमोट सपोर्ट से सीरियल नंबर निकालकर एक्टिवेट कर देगी।',
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-015',
                'category' => 'Mantra MFS100 / V54 — L0 Discontinued',
                'trigger_phrases' => [
                    'mfs100', 'mfs 100', 'v54', 'mfs100 v54', 'mfs 100 v54', 'mfs100 l0',
                    'mfs100 chalega', 'mfs100 nahi chalega',
                ],
                'reply_en' => "Hi, I'm Ira from Radium. As per UIDAI guidelines, Mantra MFS100 / MFS100 V54 is an L0 device and is no longer supported for Aadhaar authentication — only L1-certified devices work now.\n\nYou can upgrade to a new L1 Fingerprint Scanner (like Mantra MFS110 L1) with up to 3 years warranty and free installation support at RadiumBox:\nhttps://www.radiumbox.com/biometric-devices/fingerprint-scanner",
                'reply_hi' => "नमस्ते, मैं रेडियम से इरा हूँ। UIDAI के दिशा-निर्देशों के अनुसार, Mantra MFS100 / MFS100 V54 एक L0 डिवाइस है और अब आधार प्रमाणीकरण के लिए समर्थित नहीं है — अब केवल L1-प्रमाणित डिवाइस ही काम करते हैं।\n\nआप फ्री इंस्टॉलेशन सपोर्ट और 3 साल तक की वारंटी के साथ नया L1 फिंगरप्रिंट स्कैनर (जैसे Mantra MFS110 L1) RadiumBox से खरीद सकते हैं:\nhttps://www.radiumbox.com/biometric-devices/fingerprint-scanner",
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-016',
                'category' => 'Morpho MSO1300 E2/E3 L0 Expired',
                'trigger_phrases' => [
                    'morpho e2', 'morpho e3 l0', 'morpho l0', 'mso1300e2', 'morpho expire', 'morpho nahi chalega',
                ],
                'reply_en' => "Hi, I'm Ira from Radium. As per UIDAI guidelines, Morpho MSO1300 E2/E3 L0 devices are no longer supported for Aadhaar authentication (since 01-05-2025). Only L1 devices are permitted.\n\nYou can upgrade to the Morpho MSO1300 E3 L1 device with free installation support here:\nhttps://www.radiumbox.com/product/morpho-mso-1300-e3-single-fingerprint-biometric-usb-device-idemia-with-rd-service",
                'reply_hi' => "नमस्ते, मैं रेडियम से इरा हूँ। UIDAI के दिशा-निर्देशों के अनुसार, 01-05-2025 से Morpho MSO1300 E2/E3 L0 डिवाइस आधार प्रमाणीकरण के लिए समर्थित नहीं हैं। अब केवल L1 डिवाइस की अनुमति है।\n\nआप फ्री इंस्टॉलेशन सपोर्ट के साथ नया Morpho MSO1300 E3 L1 डिवाइस यहाँ से खरीद सकते हैं:\nhttps://www.radiumbox.com/product/morpho-mso-1300-e3-single-fingerprint-biometric-usb-device-idemia-with-rd-service",
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-017',
                'category' => 'Startek / Access FM220 L0 Expired',
                'trigger_phrases' => [
                    'fm220 l0', 'startek l0', 'startek fm220 expire', 'fm220u l0', 'startek nahi chalega',
                ],
                'reply_en' => "Hi, I'm Ira from Radium. As per UIDAI guidelines, Startek/Access FM220 L0 devices are no longer supported for Aadhaar authentication (since 01-06-2025). Only L1 devices are permitted.\n\nYou can upgrade to a new L1 device with free installation support here:\nhttps://www.radiumbox.com/biometric-devices/fingerprint-scanner",
                'reply_hi' => "नमस्ते, मैं रेडियम से इरा हूँ। UIDAI के दिशा-निर्देशों के अनुसार, 01-06-2025 से Startek/Access FM220 L0 डिवाइस आधार प्रमाणीकरण के लिए समर्थित नहीं हैं। अब केवल L1 डिवाइस की अनुमति है।\n\nआप फ्री इंस्टॉलेशन सपोर्ट के साथ नया L1 डिवाइस यहाँ से खरीद सकते हैं:\nhttps://www.radiumbox.com/biometric-devices/fingerprint-scanner",
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-018',
                'category' => 'RD Service Validity / Status Check',
                'trigger_phrases' => [
                    'check validity', 'rd validity', 'validity check', 'rd status', 'expiry check', 'kab tak valid',
                ],
                'reply_en' => 'Hi, I\'m Ira from Radium. You can check your RD Service validity here: https://www.radiumbox.com/rd-service-status — enter your Transaction ID and Email ID, then click Check Status.',
                'reply_hi' => 'नमस्ते, मैं रेडियम से इरा हूँ। आप अपनी RD सर्विस की वैधता यहाँ चेक कर सकते हैं: https://www.radiumbox.com/rd-service-status — अपनी ट्रांजेक्शन आईडी और ईमेल आईडी दर्ज करके स्थिति जाँचें।',
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-019',
                'category' => 'Payment Deducted / Not Reflected — Handoff',
                'trigger_phrases' => [
                    'payment cut', 'cut gayi payment', 'payment deducted', 'payment not reflected',
                    'paise kat gaye', 'money deducted', 'payment success but',
                ],
                'reply_en' => 'Hi, I\'m Ira from Radium. Don\'t worry — please share your UTR number and payment screenshot here. Our accounts team will verify and assist you shortly.',
                'reply_hi' => 'नमस्ते, मैं रेडियम से इरा हूँ। चिंता न करें — कृपया अपना UTR नंबर और भुगतान का स्क्रीनशॉट यहाँ साझा करें। हमारी अकाउंट्स टीम तुरंत जाँच करके आपकी सहायता करेगी।',
                'after_reply_action' => 'hand_off_to_human',
            ],
        ];
    }

    /**
     * @return list<array{
     *     code: string,
     *     phase: string,
     *     segment: string,
     *     category: string,
     *     trigger_phrases: list<string>,
     *     reply_en: string,
     *     reply_hi: string,
     *     after_reply_action: string,
     * }>
     */
    private static function phaseTwoRules(): array
    {
        return [
            [
                'code' => 'QA-201',
                'phase' => 'phase_2',
                'segment' => 'existing_customer',
                'category' => 'Driver & Installation Guide',
                'trigger_phrases' => [
                    'driver link', 'driver download', 'rd software download', 'install kaise kare', 'rd driver',
                ],
                'reply_en' => 'Hi, please download the latest driver from here: https://www.radiumbox.com/download and restart your PC once installed. If you still see any error, just send a screenshot here and we\'ll check.',
                'reply_hi' => 'सर, कृपया यहाँ से लेटेस्ट ड्राइवर डाउनलोड करके इंस्टॉल कर लें: https://www.radiumbox.com/download इंस्टॉल होने के बाद PC एक बार रीस्टार्ट ज़रूर करें। फिर भी कोई एरर आए तो स्क्रीनशॉट भेज दीजिए।',
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-202',
                'phase' => 'phase_2',
                'segment' => 'existing_customer',
                'category' => 'Mantra MFS100 / V54 L0 Discontinued',
                'trigger_phrases' => [
                    'mfs100', 'mfs 100', 'v54', 'mfs100 v54', 'mfs 100 v54', 'mfs100 l0',
                ],
                'reply_en' => 'Hi, Mantra MFS100 / V54 is an older L0 model. UIDAI has discontinued L0 devices, so only L1 devices work now. You can upgrade to a new L1 scanner with up to 3 years warranty and free installation support here: https://www.radiumbox.com/biometric-devices/fingerprint-scanner',
                'reply_hi' => 'सर, Mantra MFS100 (V54) पुराना L0 मॉडल है — UIDAI ने अब L0 बंद कर दिया है, इसलिए अब सिर्फ L1 डिवाइस ही काम करते हैं। आप नया L1 डिवाइस 3 साल तक की वारंटी और फ्री इंस्टॉलेशन सपोर्ट के साथ यहाँ से ले सकते हैं: https://www.radiumbox.com/biometric-devices/fingerprint-scanner',
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-203',
                'phase' => 'phase_2',
                'segment' => 'existing_customer',
                'category' => 'Morpho MSO1300 L0 Expired',
                'trigger_phrases' => [
                    'morpho e2', 'morpho e3 l0', 'morpho l0', 'mso1300e2', 'morpho expire',
                ],
                'reply_en' => 'Hi, Morpho MSO1300 E2/E3 L0 models are no longer supported as per UIDAI rules — only L1 devices work now. You can upgrade to the Morpho MSO1300 E3 L1 here with free installation support: https://www.radiumbox.com/product/morpho-mso-1300-e3-single-fingerprint-biometric-usb-device-idemia-with-rd-service',
                'reply_hi' => 'सर, UIDAI के नियम के हिसाब से Morpho MSO1300 E2/E3 L0 डिवाइस अब बंद हो चुके हैं — अब सिर्फ L1 डिवाइस ही चलते हैं। आप नया Morpho MSO1300 E3 L1 फ्री इंस्टॉलेशन सपोर्ट के साथ यहाँ से ले सकते हैं: https://www.radiumbox.com/product/morpho-mso-1300-e3-single-fingerprint-biometric-usb-device-idemia-with-rd-service',
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-204',
                'phase' => 'phase_2',
                'segment' => 'existing_customer',
                'category' => 'Startek / Access FM220 L0 Expired',
                'trigger_phrases' => [
                    'fm220 l0', 'startek l0', 'startek fm220 expire', 'fm220u l0',
                ],
                'reply_en' => 'Hi, Startek/Access FM220 L0 devices are no longer supported as per UIDAI rules — only L1 devices work now. You can upgrade to a new L1 scanner with free installation support here: https://www.radiumbox.com/biometric-devices/fingerprint-scanner',
                'reply_hi' => 'सर, UIDAI के नियम के हिसाब से Startek/Access FM220 L0 डिवाइस अब बंद हो चुके हैं — अब सिर्फ L1 डिवाइस ही चलते हैं। आप नया L1 डिवाइस फ्री इंस्टॉलेशन सपोर्ट के साथ यहाँ से ले सकते हैं: https://www.radiumbox.com/biometric-devices/fingerprint-scanner',
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-205',
                'phase' => 'phase_2',
                'segment' => 'existing_customer',
                'category' => 'RD Service Validity Check',
                'trigger_phrases' => [
                    'check validity', 'rd validity', 'validity check', 'rd status', 'rd service status',
                ],
                'reply_en' => 'Hi, you can check your RD Service validity here: https://www.radiumbox.com/rd-service-status Just enter your Transaction ID and Email ID and click Check Status.',
                'reply_hi' => 'सर, आप अपनी RD सर्विस की वैलिडिटी यहाँ चेक कर सकते हैं: https://www.radiumbox.com/rd-service-status बस अपनी Transaction ID और Email ID डालकर Check Status पर क्लिक कीजिए।',
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-206',
                'phase' => 'phase_2',
                'segment' => 'existing_customer',
                'category' => 'Payment Deducted / Not Reflected — Handoff',
                'trigger_phrases' => [
                    'payment cut', 'cut gayi payment', 'payment deducted', 'payment not reflected',
                    'paise kat gaye', 'money deducted', 'payment success but',
                ],
                'reply_en' => 'Don\'t worry, please share your UTR number and payment screenshot here. I\'ll get it checked with our accounts team right away.',
                'reply_hi' => 'चिंता मत कीजिए सर, कृपया अपना UTR नंबर और पेमेंट का स्क्रीनशॉट यहाँ भेज दीजिए। मैं अभी अपनी अकाउंट्स टीम से चेक करवा देती हूँ।',
                'after_reply_action' => 'hand_off_to_human',
            ],
            [
                'code' => 'QA-207',
                'phase' => 'phase_2',
                'segment' => 'existing_customer',
                'category' => 'Wrong Serial / Serial Change — Handoff',
                'trigger_phrases' => [
                    'wrong serial', 'serial number change', 'galat serial', 'galat number dal gaya', 'change serial',
                ],
                'reply_en' => 'No problem! Please send either a clear photo of the back of your device or a screenshot of the internal serial number, and our team will update it for you.',
                'reply_hi' => 'कोई बात नहीं सर, कृपया अपने डिवाइस के पीछे की साफ फोटो या इंटरनल सीरियल नंबर का स्क्रीनशॉट भेज दीजिए, हमारी टीम अभी अपडेट कर देगी।',
                'after_reply_action' => 'hand_off_to_human',
            ],
            [
                'code' => 'QA-208',
                'phase' => 'phase_2',
                'segment' => 'existing_customer',
                'category' => 'Live Order & Tracking Status',
                'trigger_phrases' => [
                    'where is my order', 'tracking link', 'order status', 'order nahi mila', 'mera order kaha',
                    'courier detail', 'kab tak milega', 'track order', 'delivery status',
                ],
                'reply_en' => 'Hi, your order {{order_id}} is currently {{status}}.{{tracking_suffix_en}}',
                'reply_hi' => 'सर, आपका ऑर्डर {{order_id}} अभी {{status}} है।{{tracking_suffix_hi}}',
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-209',
                'phase' => 'phase_2',
                'segment' => 'existing_customer',
                'category' => 'Live RD Activation / Whitelisting Status',
                'trigger_phrases' => [
                    'rd activate hua', 'whitelisting status', 'serial number active', 'active nahi hua',
                    'kab tak activate', 'activation status', 'rd hua kya', 'not active',
                ],
                'reply_en' => 'Hi, we are checking RD activation for order {{order_id}}.',
                'reply_hi' => 'सर, ऑर्डर {{order_id}} की RD एक्टिवेशन स्थिति देख रहे हैं।',
                'after_reply_action' => 'wait_for_customer',
            ],
            [
                'code' => 'QA-210',
                'phase' => 'phase_2',
                'segment' => 'existing_customer',
                'category' => 'Live Invoice Request + Auto-Attach PDF',
                'trigger_phrases' => [
                    'share invoice', 'bill bhejiye', 'bill chahiye', 'bill nahi mila', 'need invoice',
                    'invoice required', 'send invoice', 'invoice bhejo', 'gst invoice',
                ],
                'reply_en' => 'Hi, sharing GST invoice {{invoice_number}} for order {{order_id}}.',
                'reply_hi' => 'सर, ऑर्डर {{order_id}} का GST इनवॉइस {{invoice_number}} भेज रही हूँ।',
                'after_reply_action' => 'wait_for_customer',
            ],
        ];
    }
}