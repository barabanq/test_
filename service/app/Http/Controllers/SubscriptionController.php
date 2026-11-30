<?php

namespace App\Http\Controllers;

use App\Models\Subscriber;
use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    public function optIn(Request $request, SubscriptionService $service): JsonResponse
    {
        $validated = $request->validate([
            // Поддерживает и tel:1000000001, и masked MSISDN (tel:alias_xyz)
            'subscriberId' => ['required', 'string', 'max:128', 'regex:/^tel:[A-Za-z0-9:_\-.]+$/'],
        ]);

        $result = $service->optIn($validated['subscriberId']);

        return response()->json([
            'subscriber' => $result['subscriber'],
            'already_active' => $result['already_active'],
        ], $result['already_active'] ? 200 : 201);
    }

    public function status(string $subscriberId): JsonResponse
    {
        $subscriber = Subscriber::where('subscriber_id', $subscriberId)
            ->with(['chargeAttempts' => fn ($q) => $q->orderByDesc('billing_date')])
            ->first();

        if (!$subscriber) {
            return response()->json(['error' => 'Subscriber not found'], 404);
        }

        return response()->json($subscriber);
    }
}
