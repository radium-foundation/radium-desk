<?php

namespace Tests\Feature\Inbox;

use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WhatsAppInboxThreadsQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_WA = 919000000000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RolePermissionSeeder::class);

        config([
            'whatsapp_cloud.enabled' => true,
            'whatsapp_cloud.inbox_not_before' => null,
        ]);
    }

    public function test_threads_load_uses_bounded_queries_as_thread_volume_grows(): void
    {
        $agent = $this->supportAgent();
        $tz = config('app.timezone');
        Carbon::setTestNow(Carbon::parse('2026-12-20 15:00:00', $tz));

        $this->seedThreadFixtures($agent, 1, 15);
        $firstBatchCount = $this->countQueriesForThreadsLoad();

        $this->seedThreadFixtures($agent, 16, 30);
        $secondBatchCount = $this->countQueriesForThreadsLoad();

        $this->assertLessThanOrEqual(120, $firstBatchCount, 'threads() should not explode query count for ~15 threads');
        $this->assertLessThanOrEqual(120, $secondBatchCount, 'threads() should stay bounded for ~30 threads');
        $this->assertLessThan(
            25,
            abs($secondBatchCount - $firstBatchCount),
            'Query count should not scale linearly with thread count (N+1 eliminated)',
        );

        Carbon::setTestNow();
    }

    public function test_needs_reply_closing_ack_and_tab_filtering_stay_accurate_with_many_threads(): void
    {
        $agent = $this->supportAgent();
        $tz = config('app.timezone');
        Carbon::setTestNow(Carbon::parse('2026-12-20 16:00:00', $tz));

        $this->seedThreadFixtures($agent, 1, 24);

        $service = app(WhatsAppCloudInboxService::class);
        $payload = $service->threads(tab: 'customers', needsReplyOnly: false, limit: 100);

        $this->assertSame(7, $payload['tab_counts']['customers']);
        $this->assertSame(9, $payload['tab_counts']['unknown']);
        $this->assertSame(4, $payload['tab_counts']['auto']);
        $this->assertSame(4, $payload['tab_counts']['spam']);

        $needsReplyPayload = $service->threads(tab: 'customers', needsReplyOnly: true, limit: 100);
        $needsReplyWaIds = collect($needsReplyPayload['threads'])->pluck('wa_id')->sort()->values()->all();

        $expectedNeedsReply = collect([1, 2, 3, 4, 7, 8, 9, 11, 13, 14, 17, 19, 21, 22, 23])
            ->map(fn (int $i): string => (string) (self::BASE_WA + $i))
            ->sort()
            ->values()
            ->all();

        $this->assertSame($expectedNeedsReply, $needsReplyWaIds);
        $this->assertSame(15, (int) $needsReplyPayload['needs_reply_count']);

        $ackWaId = (string) (self::BASE_WA + 16);
        $ackRow = collect($needsReplyPayload['threads'])->firstWhere('wa_id', $ackWaId);
        $this->assertNull($ackRow, 'Closing ack thread must not appear in needs-reply queue');

        Carbon::setTestNow();
    }

    private function countQueriesForThreadsLoad(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        app(WhatsAppCloudInboxService::class)->threads(tab: 'customers', limit: 40);

        return count(DB::getQueryLog());
    }

    private function seedThreadFixtures(User $agent, int $fromIndex, int $toIndex): void
    {
        $tz = config('app.timezone');
        $at = Carbon::parse('2026-12-20 12:00:00', $tz);

        for ($i = $fromIndex; $i <= $toIndex; $i++) {
            $waId = (string) (self::BASE_WA + $i);
            $customerPhone = '900000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT);

            if ($i % 6 === 0) {
                $this->createMessage($waId, $customerPhone, 'wamid.spam.'.$i, 'inbound', 'Spam promo', $at, false, 'text', true);
                continue;
            }

            if ($i % 5 === 0) {
                $this->createMessage($waId, $customerPhone, 'wamid.auto.'.$i, 'outbound', 'Auto away', $at, true);
                continue;
            }

            if ($i <= 10) {
                Order::query()->firstOrCreate(
                    ['customer_phone' => $customerPhone],
                    [
                        'order_id' => 'RD-P2-'.$i,
                        'serial_number' => 'SN-P2-'.$i,
                        'product_name' => 'MFS',
                        'device_model' => 'MFS',
                        'transaction_id' => 'TX-P2-'.$i,
                        'customer_name' => 'Customer '.$i,
                        'customer_email' => "p2-{$i}@example.com",
                        'status' => 'active',
                        'created_by' => $agent->id,
                        'created_at' => $at->copy()->subDay(),
                        'updated_at' => $at->copy()->subDay(),
                    ],
                );
            }

            $this->createMessage($waId, $customerPhone, 'wamid.in.'.$i, 'inbound', 'Question '.$i, $at);

            if ($i === 16) {
                $this->createMessage($waId, $customerPhone, 'wamid.out.'.$i, 'outbound', 'Answer', $at->copy()->addMinutes(5), false, 'text', false, $agent->id);
                $this->createMessage($waId, $customerPhone, 'wamid.ack.'.$i, 'inbound', 'thanks', $at->copy()->addMinutes(10));
                continue;
            }

            if ($i % 2 === 0) {
                $this->createMessage($waId, $customerPhone, 'wamid.out.'.$i, 'outbound', 'Prior answer', $at->copy()->subHour(), false, 'text', false, $agent->id);
            }
        }
    }

    private function createMessage(
        string $waId,
        string $customerPhone,
        string $wamid,
        string $direction,
        string $body,
        Carbon $at,
        bool $isAutoReply = false,
        string $messageType = 'text',
        bool $markSpamContact = false,
        ?int $sentByUserId = null,
    ): void {
        $message = WhatsAppCloudMessage::query()->create([
            'wamid' => $wamid,
            'phone_number_id' => '100',
            'wa_id' => $waId,
            'customer_phone' => $customerPhone,
            'contact_name' => 'Contact '.$waId,
            'direction' => $direction,
            'message_type' => $messageType,
            'body' => $body,
            'media_status' => 'none',
            'delivery_status' => $direction === 'inbound' ? 'received' : 'sent',
            'is_auto_reply' => $isAutoReply,
            'sent_by_user_id' => $sentByUserId,
        ]);
        $message->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

        if ($markSpamContact) {
            \App\Models\WhatsAppCloudContact::query()->updateOrCreate(
                ['wa_id' => $waId],
                ['customer_phone' => $customerPhone, 'is_spam' => true],
            );
        }
    }

    private function supportAgent(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RolePermissionSeeder::ROLE_AGENT);

        return $user;
    }
}