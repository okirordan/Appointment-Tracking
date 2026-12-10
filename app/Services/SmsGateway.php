<?php

namespace App\Services;

use App\Pulse\OutboundDelivery;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Text messages through Africa's Talking (config/services.php). Nothing is sent
 * until an account is set up: without its username and key, isConfigured() is
 * false and codes go by email only.
 */
class SmsGateway
{
    public function isConfigured(): bool
    {
        return filled(config('services.africastalking.username')) && filled(config('services.africastalking.key'));
    }

    /** Neither the message, which may carry a code, nor the number is logged. */
    public function send(string $phone, #[\SensitiveParameter] string $message): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }
        $username = (string) config('services.africastalking.username');
        $host = $username === 'sandbox' ? 'api.sandbox.africastalking.com' : 'api.africastalking.com';
        $status = null;

        try {
            OutboundDelivery::measure('sms', function () use ($host, $username, $phone, $message, &$status) {
                $response = Http::asForm()->acceptJson()->timeout(15)
                    ->withHeaders(['apiKey' => (string) config('services.africastalking.key')])
                    ->post("https://{$host}/version1/messaging", array_filter([
                        'username' => $username,
                        'to' => $phone,
                        'message' => $message,
                        'from' => config('services.africastalking.sender_id'),
                    ]));
                // A refused number still gets a successful answer, so its own status decides. 100 to 102: processed, sent, queued.
                $status = $response->successful() ? (int) $response->json('SMSMessageData.Recipients.0.statusCode') : $response->status();
                if (! in_array($status, [100, 101, 102], true)) {
                    throw new RuntimeException('The text message was not accepted.');
                }
            });

            return true;
        } catch (Throwable $exception) {
            Log::error('Text message failed', ['error' => $exception::class, 'status' => $status]);

            return false;
        }
    }
}
