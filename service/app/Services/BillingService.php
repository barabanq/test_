<?php

namespace App\Services;

use App\Models\ChargeAttempt;
use App\Models\Subscriber;
use Illuminate\Support\Facades\DB;

class BillingService
{
    public function __construct(private CarrierClient $carrier) {}

    public static function makeExternalTrxId(string $subscriberId, string $billingDate): string
    {
        return 'dp_' . substr(hash('sha256', "{$subscriberId}|{$billingDate}"), 0, 24);
    }

    public function runDailyBilling(string $billingDate, bool $sleepOnThrottle = true): array
    {
        $ids = Subscriber::where('status', Subscriber::STATUS_ACTIVE)->pluck('id');
        $summary = ['date' => $billingDate, 'processed' => 0, 'results' => []];

        foreach ($ids as $id) {
            $result = $this->chargeSubscriber((int) $id, $billingDate, $sleepOnThrottle);
            $summary['processed']++;
            $summary['results'][] = $result;
        }

        return $summary;
    }

    public function chargeSubscriber(int $subscriberDbId, string $billingDate, bool $sleepOnThrottle = true): array
    {
        $amount = (string) config('carrier.daily_amount', '5.00');
        $currency = (string) config('carrier.currency', 'XTS');
        $maxGrace = (int) config('carrier.max_grace_attempts', 3);
        $maxThrottleRetries = (int) config('carrier.max_throttle_retries', 3);

        // Шаг 1: Атомарная проверка статуса + создание/резервирование попытки под lockForUpdate
        $reservation = DB::transaction(function () use ($subscriberDbId, $billingDate, $amount, $currency, $maxGrace) {
            $subscriber = Subscriber::where('id', $subscriberDbId)->lockForUpdate()->first();

            if (!$subscriber || $subscriber->status !== Subscriber::STATUS_ACTIVE) {
                return ['skip' => true, 'reason' => 'not_active'];
            }

            $attempt = ChargeAttempt::where('subscriber_id', $subscriber->id)
                ->where('billing_date', $billingDate)
                ->lockForUpdate()
                ->first();

            if ($attempt) {
                if (in_array($attempt->status, [
                    ChargeAttempt::STATUS_SUCCESS,
                    ChargeAttempt::STATUS_PENDING,
                    ChargeAttempt::STATUS_DUPLICATE,
                    ChargeAttempt::STATUS_PERMANENT_FAILED,
                ], true)) {
                    return ['skip' => true, 'reason' => 'already_handled:' . $attempt->status];
                }

                if ($attempt->status === ChargeAttempt::STATUS_RETRYABLE_FAILED && $subscriber->grace_attempts >= $maxGrace) {
                    return ['skip' => true, 'reason' => 'grace_exhausted'];
                }

                $attempt->update([
                    'status' => ChargeAttempt::STATUS_PENDING,
                    'attempt_count' => $attempt->attempt_count + 1,
                ]);
            } else {
                $attempt = ChargeAttempt::create([
                    'subscriber_id' => $subscriber->id,
                    'billing_date' => $billingDate,
                    'external_trx_id' => self::makeExternalTrxId($subscriber->subscriber_id, $billingDate),
                    'amount' => $amount,
                    'currency' => $currency,
                    'status' => ChargeAttempt::STATUS_PENDING,
                    'attempt_count' => 1,
                ]);
            }

            return [
                'skip' => false,
                'subscriber' => $subscriber,
                'attempt' => $attempt,
            ];
        });

        if ($reservation['skip']) {
            return [
                'subscriber_db_id' => $subscriberDbId,
                'action' => 'skipped',
                'reason' => $reservation['reason'],
            ];
        }

        /** @var Subscriber $subscriber */
        $subscriber = $reservation['subscriber'];
        /** @var ChargeAttempt $attempt */
        $attempt = $reservation['attempt'];

        // Шаг 2: Вызов Direct Debit (с ограниченным backoff для E1318 / NETWORK_ERROR и тем же externalTrxId)
        $response = [];
        for ($i = 0; $i < $maxThrottleRetries; $i++) {
            $response = $this->carrier->directDebit(
                $subscriber->subscriber_id,
                $attempt->external_trx_id,
                $amount,
                $currency
            );

            $code = (string) ($response['statusCode'] ?? 'NETWORK_ERROR');
            if (!in_array($code, ['E1318', 'NETWORK_ERROR'], true)) {
                break;
            }

            if ($i < $maxThrottleRetries - 1 && $sleepOnThrottle) {
                usleep((int) (200_000 * (2 ** $i))); // 200ms, 400ms...
            }
        }

        $code = (string) ($response['statusCode'] ?? 'NETWORK_ERROR');

        // Шаг 3: Классификация ответа и фиксация состояния
        $finalStatus = DB::transaction(function () use ($subscriber, $attempt, $code, $response, $maxGrace) {
            $freshSub = Subscriber::where('id', $subscriber->id)->lockForUpdate()->first();
            $freshAttempt = ChargeAttempt::where('id', $attempt->id)->lockForUpdate()->first();

            if ($code === 'S1000') {
                $freshAttempt->update([
                    'status' => ChargeAttempt::STATUS_SUCCESS,
                    'platform_status_code' => $code,
                    'reference_id' => $response['referenceId'] ?? null,
                    'internal_trx_id' => $response['internalTrxId'] ?? null,
                ]);
                if ($freshSub->status === Subscriber::STATUS_ACTIVE) {
                    $freshSub->update(['grace_attempts' => 0]);
                }
                return ChargeAttempt::STATUS_SUCCESS;
            }

            if ($code === 'E1337') {
                $freshAttempt->update([
                    'status' => ChargeAttempt::STATUS_DUPLICATE,
                    'platform_status_code' => $code,
                    'reference_id' => $response['referenceId'] ?? $freshAttempt->reference_id,
                ]);
                return ChargeAttempt::STATUS_DUPLICATE;
            }

            if ($code === 'E1308') {
                $freshAttempt->update([
                    'status' => ChargeAttempt::STATUS_PERMANENT_FAILED,
                    'platform_status_code' => $code,
                ]);
                if ($freshSub->status === Subscriber::STATUS_ACTIVE) {
                    $freshSub->update([
                        'status' => Subscriber::STATUS_SUSPENDED,
                        'suspended_at' => now(),
                    ]);
                }
                return ChargeAttempt::STATUS_PERMANENT_FAILED;
            }

            // E1326 (insufficient balance) / E1318 / NETWORK_ERROR — transient, retryable
            $freshAttempt->update([
                'status' => ChargeAttempt::STATUS_RETRYABLE_FAILED,
                'platform_status_code' => $code,
            ]);

            if ($code === 'E1326' && $freshSub->status === Subscriber::STATUS_ACTIVE) {
                $newGrace = $freshSub->grace_attempts + 1;
                $updates = ['grace_attempts' => $newGrace];
                if ($newGrace >= $maxGrace) {
                    $updates['status'] = Subscriber::STATUS_SUSPENDED;
                    $updates['suspended_at'] = now();
                }
                $freshSub->update($updates);
            }

            return ChargeAttempt::STATUS_RETRYABLE_FAILED;
        });

        if ($finalStatus === ChargeAttempt::STATUS_SUCCESS) {
            $ref = $response['referenceId'] ?? 'N/A';
            $this->carrier->sendSms(
                $subscriber->subscriber_id,
                "Daily Pass charged {$amount} {$currency}. Reference: {$ref}"
            );
        }

        return [
            'subscriber_id' => $subscriber->subscriber_id,
            'external_trx_id' => $attempt->external_trx_id,
            'platform_code' => $code,
            'status' => $finalStatus,
            'reference_id' => $response['referenceId'] ?? null,
        ];
    }
}
