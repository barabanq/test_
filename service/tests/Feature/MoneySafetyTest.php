<?php

namespace Tests\Feature;

use App\Models\ChargeAttempt;
use App\Models\Subscriber;
use App\Services\BillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MoneySafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_billing_run_twice_charges_only_once(): void
    {
        Http::fake([
            '*/caas/direct/debit' => Http::response([
                'statusCode' => 'S1000',
                'referenceId' => 'REF-999111',
                'internalTrxId' => 'INT-123456',
            ], 200),
            '*/sms/send' => Http::response(['statusCode' => 'S1000'], 200),
        ]);

        Subscriber::create([
            'subscriber_id' => 'tel:masked_alias_001',
            'status' => Subscriber::STATUS_ACTIVE,
            'opted_in_at' => now(),
        ]);

        $billing = app(BillingService::class);
        $billing->runDailyBilling('2026-11-30', false);
        $billing->runDailyBilling('2026-11-30', false);

        Http::assertSentCount(2); // 1 direct debit + 1 receipt SMS
        $this->assertDatabaseCount('charge_attempts', 1);
        $this->assertDatabaseHas('charge_attempts', [
            'status' => ChargeAttempt::STATUS_SUCCESS,
            'reference_id' => 'REF-999111',
        ]);
    }

    public function test_duplicate_webhook_is_idempotent(): void
    {
        $payload = [
            'applicationId' => 'APP_000123',
            'subscriberId' => 'tel:1000000002',
            'status' => 'REGISTERED',
            'timeStamp' => '20261130120000',
        ];

        $this->postJson('/api/webhooks/subscription', $payload)->assertOk()->assertJson(['statusCode' => 'S1000']);
        $this->postJson('/api/webhooks/subscription', $payload)->assertOk()->assertJson(['statusCode' => 'S1000']);

        $this->assertDatabaseCount('webhook_events', 1);
        $this->assertDatabaseCount('subscribers', 1);
    }

    public function test_retry_classification_e1326_vs_e1308_vs_e1318_vs_e1337(): void
    {
        Http::fake([
            '*/caas/direct/debit' => Http::sequence()
                ->push(['statusCode' => 'E1308', 'statusDetail' => 'Permanent'], 200)
                ->push(['statusCode' => 'E1326', 'statusDetail' => 'Insufficient balance'], 200)
                ->push(['statusCode' => 'E1318', 'statusDetail' => 'Throttle'], 200)
                ->push(['statusCode' => 'S1000', 'referenceId' => 'REF-RETRY-OK'], 200)
                ->push(['statusCode' => 'E1337', 'statusDetail' => 'Duplicate'], 200),
            '*/sms/send' => Http::response(['statusCode' => 'S1000'], 200),
        ]);

        $subPermanent = Subscriber::create(['subscriber_id' => 'tel:10001', 'status' => Subscriber::STATUS_ACTIVE]);
        $subGrace = Subscriber::create(['subscriber_id' => 'tel:10002', 'status' => Subscriber::STATUS_ACTIVE]);
        $subThrottle = Subscriber::create(['subscriber_id' => 'tel:10003', 'status' => Subscriber::STATUS_ACTIVE]);
        $subDup = Subscriber::create(['subscriber_id' => 'tel:10004', 'status' => Subscriber::STATUS_ACTIVE]);

        $billing = app(BillingService::class);

        // E1308 -> сразу SUSPENDED
        $billing->chargeSubscriber($subPermanent->id, '2026-11-30', false);
        $this->assertEquals(Subscriber::STATUS_SUSPENDED, $subPermanent->fresh()->status);

        // E1326 -> остаётся ACTIVE, grace_attempts = 1
        $billing->chargeSubscriber($subGrace->id, '2026-11-30', false);
        $this->assertEquals(Subscriber::STATUS_ACTIVE, $subGrace->fresh()->status);
        $this->assertEquals(1, $subGrace->fresh()->grace_attempts);

        // E1318 -> ретрай с тем же externalTrxId -> S1000
        $res = $billing->chargeSubscriber($subThrottle->id, '2026-11-30', false);
        $this->assertEquals(ChargeAttempt::STATUS_SUCCESS, $res['status']);

        // E1337 -> DUPLICATE, без ретрая
        $resDup = $billing->chargeSubscriber($subDup->id, '2026-11-30', false);
        $this->assertEquals(ChargeAttempt::STATUS_DUPLICATE, $resDup['status']);
    }

    public function test_opt_out_prevents_charge_and_handles_race(): void
    {
        Http::fake([
            '*/subscription/send' => Http::response(['statusCode' => 'S1000'], 200),
            '*/sms/send' => Http::response(['statusCode' => 'S1000'], 200),
            '*/caas/direct/debit' => Http::response(['statusCode' => 'S1000'], 200),
        ]);

        $sub = Subscriber::create([
            'subscriber_id' => 'tel:1000000099',
            'status' => Subscriber::STATUS_ACTIVE,
        ]);

        // MO SMS STOP
        $this->postJson('/api/webhooks/sms/mo', [
            'applicationId' => 'APP_000123',
            'sourceAddress' => 'tel:1000000099',
            'message' => 'STOP',
        ])->assertOk();

        $this->assertEquals(Subscriber::STATUS_INACTIVE, $sub->fresh()->status);

        // Гонка: джоба уже взяла ID абонента и пытается списать
        $result = app(BillingService::class)->chargeSubscriber($sub->id, '2026-11-30', false);
        $this->assertEquals('skipped', $result['action']);
        $this->assertDatabaseCount('charge_attempts', 0);
    }
}
