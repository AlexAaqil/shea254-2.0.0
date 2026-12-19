<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\Payments\Payment;
use App\Models\Sales\Sale;
use App\Models\Products\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Exception;

class DarajaSTKPushController extends Controller
{
    protected $base_url;
    protected $consumer_key;
    protected $consumer_secret;
    protected $short_code;
    protected $mpesa_till;
    protected $pass_key;
    protected $callback_url;
    protected $is_production;
    protected $logger;
    protected $inventory_logger;

    public function __construct()
    {
        $this->is_production   = env('MPESA_ENVIRONMENT', 'sandbox') === 'production';
        $this->base_url        = $this->is_production
            ? 'https://api.safaricom.co.ke'
            : 'https://sandbox.safaricom.co.ke';
        $this->consumer_key    = env('MPESA_CONSUMER_KEY');
        $this->consumer_secret = env('MPESA_CONSUMER_SECRET');
        $this->short_code      = env('MPESA_SHORTCODE');
        $this->mpesa_till      = env('MPESA_TILL', $this->short_code);
        $this->pass_key        = env('MPESA_PASSKEY');
        $this->callback_url    = env('MPESA_CALLBACK_URL');

        $this->logger           = Log::channel('mpesa');
        $this->inventory_logger = Log::channel('inventory_management');

        $this->logger->info('DarajaSTKPushController initialized', [
            'base_url'     => $this->base_url,
            'callback_url' => $this->callback_url,
            'short_code'   => $this->short_code,
            'mpesa_till'    => $this->mpesa_till,
            'is_production' => $this->is_production,
        ]);
    }

    /**
     * Get OAuth access token from Daraja.
     */
    public function getAuthorizationToken()
    {
        try {
            $response = Http::withBasicAuth($this->consumer_key, $this->consumer_secret)
                ->get("{$this->base_url}/oauth/v1/generate?grant_type=client_credentials");

            $this->logger->info('Authorization Token Response: ', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

            if ($response->successful()) {
                return $response->json('access_token');
            }

            throw new Exception('Failed to get Authorization Token');
        } catch (Exception $e) {
            $this->logger->critical('Authorization Token Request Failed: ', ['message' => $e->getMessage()]);
            throw $e;
        }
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
     * Initiate STK Push.
     * Returns the same shaped object as the KCB controller so SaleController
     * can read ->response->ResponseCode / ->response->CustomerMessage, etc.
     */
    public function initiatePayment($phone_number, $amount, $order_number)
    {
        try {
            $access_token = $this->getAuthorizationToken();
            if (!$access_token) {
                throw new Exception('Failed to get Authorization Token');
            }

            $timestamp = Carbon::now()->format('YmdHis');
            $password  = base64_encode($this->short_code . $this->pass_key . $timestamp);

            $phone = $this->normalizePhone($phone_number);
            $amount_int = (int) round($amount);

            $payload = [
                'BusinessShortCode' => $this->short_code,
                'Password'          => $password,
                'Timestamp'         => $timestamp,
                'TransactionType'   => $this->is_production
                    ? 'CustomerBuyGoodsOnline'
                    : 'CustomerPayBillOnline',
                'Amount'            => $amount_int,
                'PartyA'            => $phone,
                'PartyB'            => $this->is_production
                    ? $this->mpesa_till
                    : $this->short_code,
                'PhoneNumber'       => $phone,
                'CallBackURL'       => $this->callback_url,
                'AccountReference'  => $order_number,
                'TransactionDesc'   => 'Order ' . $order_number,
            ];

            $this->logger->info('STK Push Request Payload: ', [
                'url'     => "{$this->base_url}/mpesa/stkpush/v1/processrequest",
                'payload' => $payload,
            ]);

            $response = Http::withToken($access_token)
                ->acceptJson()
                ->post("{$this->base_url}/mpesa/stkpush/v1/processrequest", $payload);

            $this->logger->info('Raw STK Push Response: ', [
                'status' => $response->status(),
                'body'   => $response->body(),
            ]);

            $response_data = $response->json();

            $formatted_response = [
                'response' => [
                    'MerchantRequestID'   => $response_data['MerchantRequestID'] ?? null,
                    'ResponseCode'        => $response_data['ResponseCode'] ?? '1',
                    'CustomerMessage'     => $response_data['CustomerMessage'] ?? 'Processing failed',
                    'CheckoutRequestID'   => $response_data['CheckoutRequestID'] ?? false,
                    'ResponseDescription' => $response_data['ResponseDescription']
                        ?? $response_data['errorMessage']
                        ?? 'System error occurred',
                ],
                'header' => [
                    'statusDescription' => $response_data['ResponseDescription']
                        ?? $response_data['errorMessage']
                        ?? 'System error occurred',
                    'statusCode' => $response_data['ResponseCode'] ?? '1',
                ],
            ];

            $this->logger->info('Formatted Response: ', ['response' => $formatted_response]);

            return json_decode(json_encode($formatted_response));
        } catch (Exception $e) {
            $this->logger->error('STK Push Error: ', [
                'message' => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
            ]);

            return (object) [
                'header' => (object) [
                    'statusCode'        => '1',
                    'statusDescription' => $e->getMessage(),
                ],
                'response' => (object) [
                    'ResponseCode'        => '1',
                    'ResponseDescription' => 'System error occurred',
                    'CustomerMessage'     => 'Sorry we could not process your payment. Please try again',
                ],
            ];
        }
    }

    /**
     * Handle Daraja STK callback.
     * Mirrors KCBMpesaExpressController::handleCallback().
     */
    public function callback(Request $request)
    {
        try {
            $data = json_decode($request->getContent(), true);

            if (empty($data) || !isset($data['Body']['stkCallback'])) {
                throw new Exception('Invalid callback data structure');
            }

            $callback          = $data['Body']['stkCallback'];
            $checkout_request  = $callback['CheckoutRequestID'] ?? null;
            $result_code       = $callback['ResultCode'] ?? null;
            $result_desc       = $callback['ResultDesc'] ?? null;

            $this->logger->info('Callback Received: ' . json_encode([
                'checkout_request_id' => $checkout_request,
                'result_code'         => $result_code,
                'result_desc'         => $result_desc,
            ]));

            if (!$checkout_request) {
                throw new Exception('Missing CheckoutRequestID');
            }

            $payment = Payment::where('checkout_request_id', $checkout_request)->first();

            if (!$payment) {
                throw new Exception("Payment not found for CheckoutRequestID: {$checkout_request}");
            }

            // Prevent duplicate processing
            if ($payment->status === 'paid') {
                $this->logger->warning('Payment already processed', [
                    'checkout_request_id' => $checkout_request,
                    'current_status'      => $payment->status,
                ]);
                return response()->json(['status' => 'success'], 200);
            }

            if ((int) $result_code === 0) {
                // Success — clear checkout session data
                session()->forget('checkout_form_data');
                session()->forget('checkout_selected_location');
                session()->forget('checkout_selected_area');

                $metadata = collect($callback['CallbackMetadata']['Item'] ?? [])
                    ->mapWithKeys(fn($item) => isset($item['Value'])
                        ? [$item['Name'] => $item['Value']]
                        : [$item['Name'] => null]
                    )->toArray();

                DB::transaction(function () use ($payment, $metadata, $result_code) {
                    $order = Sale::with('order_items')->find($payment->order_id);

                    if (!$order) {
                        throw new Exception("Sale order not found for ID: {$payment->order_id}");
                    }

                    // Decrement stock
                    // Payment has already succeeded — never roll back the transaction because of stock.
                    // If stock is insufficient, log for manual fulfilment/refund and continue.
                    if ($order->order_items->isNotEmpty()) {
                        foreach ($order->order_items as $item) {
                            $updated = Product::where('id', $item->product_id)
                                ->where('stock_count', '>=', $item->quantity)
                                ->decrement('stock_count', $item->quantity);

                            if ($updated) {
                                $this->inventory_logger->info('Stock decremented', [
                                    'product_id' => $item->product_id,
                                    'qty'        => $item->quantity,
                                    'order_id'   => $order->id,
                                    'payment_id' => $payment->id,
                                ]);
                            } else {
                                // Payment already succeeded. Do NOT throw — that would roll back
                                // the payment and leave the customer stuck on the waiting page.
                                $this->inventory_logger->error('Stock deduction failed', [
                                    'product_id' => $item->product_id,
                                    'qty'        => $item->quantity,
                                    'order_id'   => $order->id,
                                    'payment_id' => $payment->id,
                                    'note' => 'Payment succeeded. Manual fulfilment or refund required.',
                                ]);

                                // Force-decrement so stock reflects the sale (can go negative)
                                Product::where('id', $item->product_id)->decrement('stock_count', $item->quantity);
                            }
                        }
                    }

                    // Update Sale
                    $order->amount_paid    = $metadata['Amount'] ?? $order->total_amount;
                    $order->payment_method = 'mpesa';
                    $order->status         = 'paid';
                    $order->save();

                    $this->logger->info('Sale Updated: ' . json_encode([
                        'order_id'       => $order->id,
                        'amount_paid'    => $order->amount_paid,
                        'payment_method' => $order->payment_method,
                        'status'         => $order->status,
                    ]));

                    // Update Payment — JSON in response_description, plain text in customer_message
                    $payment->transaction_reference = $metadata['MpesaReceiptNumber'] ?? $payment->transaction_reference;
                    $payment->response_description = json_encode([
                        'amount'           => $metadata['Amount'] ?? null,
                        'mpesa_receipt'    => $metadata['MpesaReceiptNumber'] ?? null,
                        'transaction_date' => $metadata['TransactionDate'] ?? null,
                        'phone_number'     => $metadata['PhoneNumber'] ?? null,
                    ]);
                    $payment->status           = 'paid';
                    $payment->response_code    = $result_code;
                    $payment->customer_message = 'Payment completed successfully';
                    $payment->save();

                    $this->logger->info('Payment Updated: ' . json_encode([
                        'order_id'        => $payment->order_id,
                        'status'          => $payment->status,
                        'transaction_ref' => $payment->transaction_reference,
                        'response_code'   => $payment->response_code,
                        'customer_message'=> $payment->customer_message,
                    ]));
                });
            } else {
                // Failure
                $payment->status               = 'failed';
                $payment->response_code        = $result_code;
                $payment->response_description = $result_desc;
                $payment->customer_message     = 'Payment failed: ' . $result_desc;
                $payment->save();

                // Update the order so the waiting page knows immediately
                $order = Sale::find($payment->order_id);
                if($order) {
                    $order->status = 'failed';
                    $order->save();
                }

                $this->logger->info('Payment Failed: ' . json_encode([
                    'checkout_request_id' => $checkout_request,
                    'result_code'         => $result_code,
                    'result_desc'         => $result_desc,
                ]));
            }

            return response()->json(['status' => 'success'], 200);
        } catch (Exception $e) {
            $this->logger->error('Callback Processing Failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }
}