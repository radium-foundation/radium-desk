<?php

namespace App\Console\Commands;

use App\Models\WhatsAppAutoReplyRule;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

#[Signature('whatsapp:sync-qa-cta-rules {--dry-run : Show changes without writing}')]
#[Description('Append website click-to-chat CTA trigger phrases and ensure Forgot Transaction ID rules exist')]
class SyncWhatsAppQaCtaRulesCommand extends Command
{
    /** @var array<string, list<string>> */
    private const CTA_PHRASES_BY_CODE = [
        'QA-208' => [
            'i need help with order',
            'help with order',
        ],
        'QA-001' => [
            'i need help with rd service activation',
            'i need help with rd service',
            'i need rd service support',
            'rd service activation',
            'rd service support',
        ],
        'QA-209' => [
            'i need help with rd service activation',
            'i need help with rd service',
            'i need rd service support',
            'rd service activation',
            'rd service support',
        ],
        'QA-008' => [
            'driver installation',
            'rd service recharge driver installation',
            'mantra mfs 110 l1 rd service recharge driver installation',
        ],
        'QA-201' => [
            'driver installation',
            'rd service recharge driver installation',
            'mantra mfs 110 l1 rd service recharge driver installation',
        ],
        'QA-018' => [
            'checking my rd service status',
            'i need help checking my rd service status',
            'check my rd service status',
        ],
        'QA-205' => [
            'checking my rd service status',
            'i need help checking my rd service status',
            'check my rd service status',
        ],
    ];

    private const FORGOT_TXN_RULES = [
        [
            'code' => 'QA-020',
            'phase' => 'phase_1',
            'segment' => 'non_customer',
        ],
        [
            'code' => 'QA-211',
            'phase' => 'phase_2',
            'segment' => 'existing_customer',
        ],
    ];

    private const FORGOT_TXN_TRIGGERS = [
        'forgot my transaction id',
        'i forgot my transaction id',
        'transaction id bhul gaya',
        'lost transaction id',
        'find my transaction id',
    ];

    private const FORGOT_TXN_REPLY_EN = 'Hi! No problem — I can help you find your transaction ID. Please share your registered mobile number, registered email ID, or your device serial number here so our team can look up your order and transaction ID quickly.';

    private const FORGOT_TXN_REPLY_HI = 'नमस्ते! कोई बात नहीं — मैं आपकी ट्रांजेक्शन आईडी ढूँढने में मदद कर सकती हूँ। कृपया अपना रजिस्टर्ड मोबाइल नंबर, रजिस्टर्ड ईमेल आईडी, या डिवाइस का सीरियल नंबर यहाँ साझा करें ताकि हम आपका ऑर्डर और ट्रांजेक्शन आईडी जल्दी देख सकें।';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $appended = 0;
        $rulesTouched = 0;
        $createdRules = 0;

        foreach (self::CTA_PHRASES_BY_CODE as $code => $phrases) {
            $rule = WhatsAppAutoReplyRule::query()->where('code', $code)->first();
            if ($rule === null) {
                $this->warn("Rule {$code} not found — skipped CTA phrase append.");

                continue;
            }

            $merged = $this->appendPhrasesIdempotently(
                is_array($rule->trigger_phrases) ? $rule->trigger_phrases : [],
                $phrases,
            );

            if ($merged['added'] === 0) {
                continue;
            }

            $rulesTouched++;
            $appended += $merged['added'];

            if ($dryRun) {
                $this->line("{$code}: would append {$merged['added']} phrase(s).");

                continue;
            }

            $rule->forceFill(['trigger_phrases' => $merged['phrases']])->save();
            $this->line("{$code}: appended {$merged['added']} phrase(s).");
        }

        foreach (self::FORGOT_TXN_RULES as $definition) {
            $code = (string) $definition['code'];
            $existing = WhatsAppAutoReplyRule::query()->where('code', $code)->first();
            if ($existing !== null) {
                continue;
            }

            if ($dryRun) {
                $this->line("{$code}: would create Forgot Transaction ID rule.");
                $createdRules++;

                continue;
            }

            WhatsAppAutoReplyRule::query()->create([
                'code' => $code,
                'phase' => $definition['phase'],
                'segment' => $definition['segment'],
                'category' => 'Forgot Transaction ID',
                'trigger_phrases' => self::FORGOT_TXN_TRIGGERS,
                'reply_en' => self::FORGOT_TXN_REPLY_EN,
                'reply_hi' => self::FORGOT_TXN_REPLY_HI,
                'after_reply_action' => 'wait_for_customer',
                'is_approved' => true,
                'approved_at' => Carbon::now(),
            ]);
            $createdRules++;
            $this->line("{$code}: created Forgot Transaction ID rule.");
        }

        $summary = $dryRun
            ? "Dry run: {$appended} phrase(s) would be appended across {$rulesTouched} rule(s); {$createdRules} rule(s) would be created."
            : "Done: {$appended} phrase(s) appended across {$rulesTouched} rule(s); {$createdRules} rule(s) created.";

        $this->info($summary);

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $existing
     * @param  list<string>  $toAdd
     * @return array{phrases: list<string>, added: int}
     */
    private function appendPhrasesIdempotently(array $existing, array $toAdd): array
    {
        $known = [];
        $merged = [];

        foreach ($existing as $phrase) {
            $phrase = trim((string) $phrase);
            if ($phrase === '') {
                continue;
            }
            $key = mb_strtolower($phrase, 'UTF-8');
            if (isset($known[$key])) {
                continue;
            }
            $known[$key] = true;
            $merged[] = $phrase;
        }

        $added = 0;
        foreach ($toAdd as $phrase) {
            $phrase = trim($phrase);
            if ($phrase === '') {
                continue;
            }
            $key = mb_strtolower($phrase, 'UTF-8');
            if (isset($known[$key])) {
                continue;
            }
            $known[$key] = true;
            $merged[] = $phrase;
            $added++;
        }

        return ['phrases' => $merged, 'added' => $added];
    }
}