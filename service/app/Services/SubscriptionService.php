<?php

namespace App\Services;

use App\Models\Subscriber;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\DB;

class SubscriptionService
{
    public function __construct(private CarrierClient $carrier) {}

    public function optIn(string $subscriberId): array
    {
        $alreadyActive = false;

        $subscriber = DB::transaction(function () use ($subscriberId, &$alreadyActive) {
            $sub = Subscriber::where('subscriber_id', $subscriberId)->lockForUpdate()->first();

            if ($sub && $sub->status === Subscriber::STATUS_ACTIVE) {
                $alreadyActive = true;
                return $sub;
            }

            $resp = $this->carrier->sendSubscription($subscriberId, '1');
            if (($resp['statusCode'] ?? null) !== 'S1000') {
                throw new \RuntimeException('Carrier opt-in failed: ' . ($resp['statusCode'] ?? 'UNKNOWN'));
            }

            return Subscriber::updateOrCreate(
                ['subscriber_id' => $subscriberId],
                [
                    'status' => Subscriber::STATUS_ACTIVE,
                    'grace_attempts' => 0,
                    'opted_in_at' => now(),
                    'opted_out_at' => null,
                    'suspended_at' => null,
                ]
            );
        });

        if (!$alreadyActive) {
            $this->carrier->sendSms(
                $subscriberId,
                'Welcome to Daily Pass! Daily fee: ' . config('carrier.daily_amount') . ' ' . config('carrier.currency') . '. Text STOP to unsubscribe.'
            );
        }

        return ['subscriber' => $subscriber, 'already_active' => $alreadyActive];
    }

    public function optOut(string $subscriberId): ?Subscriber
    {
        $changed = false;

        $subscriber = DB::transaction(function () use ($subscriberId, &$changed) {
            $sub = Subscriber::where('subscriber_id', $subscriberId)->lockForUpdate()->first();
            if (!$sub) {
                return null;
            }

            if ($sub->status !== Subscriber::STATUS_INACTIVE) {
                $sub->update([
                    'status' => Subscriber::STATUS_INACTIVE,
                    'opted_out_at' => now(),
                ]);
                $changed = true;
            }

            return $sub;
        });

        if ($changed) {
            $this->carrier->sendSubscription($subscriberId, '0');
            $this->carrier->sendSms($subscriberId, 'You have been unsubscribed from Daily Pass. Goodbye!');
        }

        return $subscriber;
    }

    public function handleWebhook(array $payload): bool
    {
        $subscriberId = (string) ($payload['subscriberId'] ?? '');
        $status = (string) ($payload['status'] ?? '');
        $timeStamp = (string) ($payload['timeStamp'] ?? '');

        $eventKey = hash('sha256', "{$subscriberId}|{$status}|{$timeStamp}");

        $inserted = WebhookEvent::insertOrIgnore([
            'event_key' => $eventKey,
            'payload' => json_encode($payload),
            'processed_at' => now(),
        ]);

        if ($inserted === 0) {
            return false; // Duplicate webhook — idempotent no-op
        }

        DB::transaction(function () use ($subscriberId, $status) {
            $sub = Subscriber::where('subscriber_id', $subscriberId)->lockForUpdate()->first();

            if ($status === 'REGISTERED') {
                if (!$sub) {
                    Subscriber::create([
                        'subscriber_id' => $subscriberId,
                        'status' => Subscriber::STATUS_ACTIVE,
                        'grace_attempts' => 0,
                        'opted_in_at' => now(),
                    ]);
                } elseif ($sub->status !== Subscriber::STATUS_ACTIVE) {
                    $sub->update([
                        'status' => Subscriber::STATUS_ACTIVE,
                        'grace_attempts' => 0,
                        'opted_in_at' => now(),
                    ]);
                }
            } elseif ($status === 'UNREGISTERED' && $sub) {
                $sub->update([
                    'status' => Subscriber::STATUS_INACTIVE,
                    'opted_out_at' => now(),
                ]);
            }
        });

        return true;
    }
}
