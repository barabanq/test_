<?php

namespace App\Http\Controllers;

use App\Services\SubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebhookController extends Controller
{
    public function subscriptionNotification(Request $request, SubscriptionService $service): JsonResponse
    {
        $validated = $request->validate([
            'applicationId' => ['required', 'string'],
            'subscriberId' => ['required', 'string', 'max:128', 'regex:/^tel:[A-Za-z0-9:_\-.]+$/'],
            'status' => ['required', 'string', 'in:REGISTERED,UNREGISTERED,PENDING,CHARGE'],
            'timeStamp' => ['required', 'string'],
            'frequency' => ['nullable', 'string'],
            'version' => ['nullable', 'string'],
        ]);

        $service->handleWebhook($validated);

        return response()->json(['statusCode' => 'S1000', 'statusDetail' => 'Success']);
    }

    public function moSms(Request $request, SubscriptionService $service): JsonResponse
    {
        $validated = $request->validate([
            'applicationId' => ['required', 'string'],
            'sourceAddress' => ['required', 'string', 'max:128', 'regex:/^tel:[A-Za-z0-9:_\-.]+$/'],
            'message' => ['required', 'string'],
        ]);

        if (strtoupper(trim($validated['message'])) === 'STOP') {
            $service->optOut($validated['sourceAddress']);
        }

        return response()->json(['statusCode' => 'S1000', 'statusDetail' => 'Success']);
    }
}
