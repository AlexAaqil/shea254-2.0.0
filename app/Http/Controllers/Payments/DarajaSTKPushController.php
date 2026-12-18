<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\Sales\Sale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class DarajaSTKPushController extends Controller
{
    /**
     * Daraja base URL depending on MPESA_ENV.
     */
    protected function baseUrl(): string
    {
        return env('MPESA_ENV', 'sandbox') === 'production'
            ? 'https://api.safaricom.co.ke'
            : 'https://sandbox.safaricom.co.ke';
    }

    /**
     * Get OAuth access token from Daraja.
     */
    protected function getAccessToken(): string
    {
        $response = Http::withBasicAuth(
            env('MPESA_CONSUMER_KEY'),
            env('MPESA_CONSUMER_SECRET')
        )->get($this->baseUrl() . '/oauth/v1/generate?grant_type=client_credentials');

        if (!$response->successful()) {
            Log::error('Daraja OAuth failed: ' . $response->body());
            throw new \Exception('Failed to get Daraja access token');
        }

        return $response->json('access_token');
    }

    /**
     * Build the STK Push password = Base64(Shortcode + Passkey + Timestamp).
     */
    protected function buildPassword(string $timestamp): string
    {
        return base64_encode(
            env('MPESA_SHORTCODE') . env('MPESA_PASSKEY') . $timestamp
        );
    }

    /**
     * Normalize phone to 2547XXXXXXXX / 2541XXXXXXXX.
     */
    public function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/[^0-9]/', '', $phone);

        if (strlen($phone) === 10 && str_starts_with($phone, '0')) {
            $phone = '254' . substr($phone, 1);
        } elseif (strlen($phone) === 9 && (str_starts_with($phone, '7') || str_starts_with($phone, '1'))) {
            $phone = '254' . $phone;
        }

        return $phone;
    }

    /**
     * Initiate STK Push for an order.
     *
     * @return array [success(bool), message(string), raw(array|null)]
     */
    public function initiatePayment(string $phone, float $amount, string $orderNumber): array
    {
        try {
            $token = $this->getAccessToken();

            $timestamp = Carbon::now()->format('YmdHis');
            $password  = $this->buildPassword($timestamp);

            // Daraja requires an integer amount
            $amountInt = (int) round($amount);

            $payload = [
                'BusinessShortCode' => env('MPESA_SHORTCODE'),
                'Password'          => $password,
                'Timestamp'         => $timestamp,
                'TransactionType'   => 'CustomerPayBillOnline', // TODO: Change to CustomerBuyGoodsOnline for Till number flow
                'Amount'            => $amountInt,
                'PartyA'            => $this->normalizePhone($phone),
                'PartyB'            => env('MPESA_SHORTCODE'),
                'PhoneNumber'       => $this->normalizePhone($phone),
                'CallBackURL'       => env('MPESA_CALLBACK_URL'),
                'AccountReference'  => $orderNumber,
                'TransactionDesc'   => 'Order ' . $orderNumber,
            ];

            $response = Http::withToken($token)
                ->post($this->baseUrl() . '/mpesa/stkpush/v1/processrequest', $payload);

            $data = $response->json();

            Log::info('Daraja STK Push response for ' . $orderNumber, ['response' => $data]);

            if ($response->successful() && isset($data['ResponseCode']) && $data['ResponseCode'] === '0') {
                return [
                    'success' => true,
                    'message' => $data['CustomerMessage'] ?? 'STK Push sent. Enter PIN on your phone.',
                    'raw'     => $data,
                ];
            }

            return [
                'success' => false,
                'message' => $data['errorMessage']
                    ?? $data['CustomerMessage']
                    ?? 'Failed to initiate STK Push.',
                'raw' => $data,
            ];
        } catch (\Throwable $e) {
            Log::error('Daraja STK Push exception: ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Payment service unavailable. Please try again.',
                'raw' => null,
            ];
        }
    }

    /**
     * Handle Daraja callback.
     */
    public function callback(Request $request)
    {
        Log::info('Daraja callback received', ['body' => $request->all()]);

        $callback = $request->input('Body.stkCallback');

        if (!$callback) {
            Log::warning('Daraja callback missing stkCallback');
            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
        }

        $checkoutRequestId = $callback['CheckoutRequestID'] ?? null;
        $resultCode        = (int) ($callback['ResultCode'] ?? 1);
        $resultDesc        = $callback['ResultDesc'] ?? 'Unknown';

        if (!$checkoutRequestId) {
            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
        }

        $payment = \App\Models\Payments\Payment::where('checkout_request_id', $checkoutRequestId)->first();

        if (!$payment) {
            Log::warning('Daraja callback: payment not found for ' . $checkoutRequestId);
            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
        }

        $order = $payment->order;

        // Extract receipt number if successful
        $receiptNumber = null;
        if ($resultCode === 0) {
            foreach (($callback['CallbackMetadata']['Item'] ?? []) as $item) {
                if (($item['Name'] ?? null) === 'MpesaReceiptNumber') {
                    $receiptNumber = $item['Value'] ?? null;
                }
            }
        }

        $payment->update([
            'status'               => $resultCode === 0 ? 'paid' : 'failed',
            'response_code'        => (string) $resultCode,
            'response_description' => $resultDesc,
            'customer_message'     => $resultDesc,
        ]);

        if ($order) {
            $order->update([
                'status' => $resultCode === 0 ? 'paid' : 'failed',
            ]);

            if ($resultCode === 0 && $receiptNumber) {
                $order->update([
                    'amount_paid' => $order->total_amount,
                ]);
            }
        }

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}