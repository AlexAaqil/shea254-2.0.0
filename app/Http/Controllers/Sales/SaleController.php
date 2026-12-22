<?php

namespace App\Http\Controllers\Sales;

use App\Http\Controllers\Controller;
use App\Models\Sales\Sale;
use App\Models\Sales\OrderDelivery;
use App\Models\Sales\OrderItem;
use App\Models\Deliveries\DeliveryLocation;
use App\Models\Deliveries\DeliveryArea;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Services\CartService;
use App\Services\MetaConversionsApiService;
use App\Http\Requests\Sales\CheckoutRequest;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Session;
use App\Http\Controllers\Payments\DarajaSTKPushController;
use App\Http\Controllers\Payments\KCBMpesaExpressController;
use App\Http\Controllers\Payments\PaystackController;
use Illuminate\Support\Facades\Log;
use Throwable;
use Exception;

class SaleController extends Controller
{
    protected MetaConversionsApiService $capi;

    public function __construct(MetaConversionsApiService $capi)
    {
        $this->capi = $capi;
    }

    public function checkout(CartService $cart)
    {
        if ($cart->count() === 0) {
            session()->flash('notify', ['message' => 'Your cart is empty. Please add items to your cart before proceeding to checkout.']);
            return redirect()->route('shop-page');
        }

        $cart_count = $cart->count();
        $cart_subtotal = $cart->getSubtotal();

        $user = Auth::check() ? Auth::user() : null;

        $locations = DeliveryLocation::orderBy('location_name')->get();
        $areas = DeliveryArea::orderBy('area_name')->get();

        // Check if we have stored form data from a previous failed payment
        if (session()->has('checkout_form_data') && !old()) {
            // // Merge stored data with old input for the view
            // $stored_data = session('checkout_form_data');
            // foreach ($stored_data as $key => $value) {
            //     if (!old($key)) {
            //         request()->merge([$key => $value]);
            //     }
            // }

            session()->flashInput(session('checkout_form_data'));
        }

        // META TRACKING INITIATECHECKOUT EVENT
        // Get cart items for tracking
        $cart_items = $cart->getItems();
        $product_ids = [];

        foreach($cart_items as $item) {
            $product_ids[] = (string) $item->product->id;
        }

        $eventId = 'initiate_checkout_' . md5(json_encode($product_ids) . time());

        $userData = [];
        $userData['client_ip_address'] = request()->ip();
        $userData['client_user_agent'] = request()->header('User-Agent');

        if (request()->has('fbclid')) {
            $userData['fbclid'] = request()->input('fbclid');
        }
        
        if (isset($_COOKIE['_fbp'])) {
            $userData['fbp'] = $_COOKIE['_fbp'];
        }

        // If user is logged in, add their data
        if (Auth::check()) {
            $user = Auth::user();
            if ($user->email) {
                $userData['em'] = hash('sha256', strtolower($user->email));
            }
            if ($user->phone) {
                $userData['ph'] = hash('sha256', $this->capi->normalizePhoneNumber($user->phone));
            }
            if ($user->first_name) {
                $userData['fn'] = hash('sha256', strtolower($user->first_name));
            }
            if ($user->last_name) {
                $userData['ln'] = hash('sha256', strtolower($user->last_name));
            }
        }

        // Send initiatecheckout directly from server
        try {
            $this->capi->trackInitiateCheckout($cart_items, $cart_subtotal, $userData, $eventId);
            Log::info('CAPI intiate checkout sent for checkout page.');
        } catch (Exception $e) {
            Log::error('CAPI initiate checkout failed: ' . $e->getMessage());
        }

        // Dispatch the event to JavaScript
        session()->put('meta_initiate_checkout', [
            'value' => $cart_subtotal,
            'currency' => 'KES',
            'content_ids' => $product_ids,
            'num_items' => $cart_count,
            'event_id' => $eventId
        ]);

        return view('pages.general.sales.checkout', compact('user', 'cart_count', 'cart_subtotal', 'locations', 'areas'));
    }

    public function store(CheckoutRequest $request, CartService $cart)
    {
        $validated_data = $request->validated();

        // Store form data in session before any payment processing to ensure we can repopulate the form if payment fails
        session()->put('checkout_form_data', $validated_data);

        // Store the selected delivery method details for later use
        if ($validated_data['delivery_method'] === 'delivery') {
            session()->put('checkout_selected_location', $validated_data['location']);
            session()->put('checkout_selected_area', $validated_data['area']);
        }

        $cart_items = $cart->getItems();

        $delivery_method = $validated_data['delivery_method'];
        $shipping_cost = 0.0;
        $address = null;
        $location_name = null;
        $area_name = null;

        if ($delivery_method === 'delivery') {
            $location = DeliveryLocation::findOrFail($validated_data['location']);
            $area = DeliveryArea::findOrFail($validated_data['area']);

            $address = $validated_data['address'];
            $location_name = $location->location_name;
            $area_name = $area->area_name;
            $shipping_cost = (float)$area->price;
        } else {
            $address = 'Shop';
            $location_name = 'Shop';
            $area_name = 'Shop';
        }

        $total_amount = $cart->getTotal($shipping_cost);
        $order_number = 'ord_' . Str::upper(Str::random(6)) . '_' . now()->format('dmy');
        $user_id = Auth::check() ? Auth::user()->id : null;

        $payment_method = $validated_data['payment_method'];

        return match($payment_method) {
            'mpesa'    => $this->processMpesaPayment($validated_data, $cart_items, $total_amount, $order_number, $user_id, $shipping_cost, $address, $location_name, $area_name),
            'paystack' => $this->processPayStackPayment($validated_data, $cart_items, $total_amount, $order_number, $user_id, $shipping_cost, $address, $location_name, $area_name),
            'paypal'   => $this->processPayPalPayment($validated_data, $cart_items, $total_amount, $order_number, $user_id, $shipping_cost, $address, $location_name, $area_name),
            'kcb_mpesa' => $this->processKcbMpesaPayment($validated_data, $cart_items, $total_amount, $order_number, $user_id, $shipping_cost, $address, $location_name, $area_name),
            default    => $this->processMpesaPayment($validated_data, $cart_items, $total_amount, $order_number, $user_id, $shipping_cost, $address, $location_name, $area_name),
        };
    }

    /**
     * Uses Daraja.
     */
    private function processMpesaPayment($validated_data, $cart_items, $total_amount, $order_number, $user_id, $shipping_cost, $address, $location_name, $area_name)
    {
        // Validate stock before creating the order or sending STK Push.
        foreach ($cart_items as $item) {
            $product = \App\Models\Products\Product::find($item->product->id);

            if (!$product || $product->stock_count < $item->quantity) {
                $available = $product ? $product->stock_count : 0;

                session()->flash('notify', [
                    'message' => "Sorry, '{$item->product->title}' only has {$available} left in stock. Please update your cart.",
                    'type' => 'error',
                ]);

                // Send them back to the cart to adjust quantities
                return redirect()->route('cart-page');
            }
        }

        // Create the order FIRST so we have an order to tie the payment to,
        // and so polling has something to check.
        $order = $this->createOrder(
            $validated_data,
            $cart_items,
            $total_amount,
            $order_number,
            $user_id,
            $shipping_cost,
            $address,
            $location_name,
            $area_name,
            'mpesa'
        );

        // Initiate STK Push via Daraja — returns KCB-shaped object:
        // ->response->ResponseCode, ->response->CustomerMessage,
        // ->response->MerchantRequestID, ->response->CheckoutRequestID,
        // ->response->ResponseDescription, ->header->statusCode
        $daraja = app(DarajaSTKPushController::class);
        $response = $daraja->initiatePayment(
            $validated_data['phone_number'],
            $total_amount,
            $order_number
        );

        if (isset($response->response->ResponseCode) && $response->response->ResponseCode === '0') {
            // Persist the payment record with Daraja identifiers
            $order->payment()->create([
                'payment_gateway'        => 'mpesa',
                'merchant_request_id'    => $response->response->MerchantRequestID ?? '',
                'checkout_request_id'    => $response->response->CheckoutRequestID ?? '',
                'transaction_reference'  => $order_number,
                'response_code'          => $response->response->ResponseCode ?? '',
                'response_description'   => $response->response->ResponseDescription ?? '',
                'customer_message'       => $response->response->CustomerMessage ?? '',
                'status'                 => 'pending',
                'order_id'               => $order->id,
            ]);

            // Order stays payment_pending until callback
            $order->update(['status' => 'payment_pending']);

            Session::put(['order_number' => $order->order_number, 'order_id' => $order->id]);

            // Cart is consumed — order exists
            Session::forget(['cart', 'cart_count']);

            session()->flash('notify', [
                'message' => "{$response->response->CustomerMessage}. Please complete the payment on your phone for {$order->order_number}.",
                'type' => 'success',
            ]);

            return redirect()->route('checkout.waiting');
        }

        // Failed to initiate — keep order as payment_pending, send to waiting page to retry
        $order->update(['status' => 'payment_pending']);

        session()->flash('notify', [
            'message' => "{$response->response->CustomerMessage}. Payment initiation failed. Please try again.",
            'type' => 'error',
        ]);

        Session::put(['order_number' => $order->order_number, 'order_id' => $order->id]);
        return redirect()->route('checkout.waiting');
    }

    private function processKcbMpesaPayment($validated_data, $cart_items, $total_amount, $order_number, $user_id, $shipping_cost, $address, $location_name, $area_name) 
    {
        try {
            $kcb_mpesa_express = app(KCBMpesaExpressController::class);
            $response = $kcb_mpesa_express->initiatePayment($validated_data['phone_number'], $total_amount, $order_number);
        } catch (Throwable $e) {
            report($e);
            session()->flash('notify', ['message' => 'Payment initialization failed. Please try again', 'type' => 'error']);
            return redirect()->route('checkout-page');
        }

        if (isset($response->response->ResponseCode) && $response->response->ResponseCode === '0') {
            $order = $this->createOrder(
                $validated_data,
                $cart_items,
                $total_amount,
                $order_number,
                $user_id,
                $shipping_cost,
                $address,
                $location_name,
                $area_name,
                'kcb_mpesa',
            );

            $this->createPaymentRecord($order, $response, 'kcb_mpesa', $order_number);

            Session::put(['order_number' => $order->order_number, 'order_id' => $order->id]);

            Session::forget(['cart', 'cart_count']);

            session()->flash('notify', ['message' => "Please complete the payment on your phone for {$order->order_number}.", 'type' => 'success']);
            return redirect()->route('checkout.success');
        }

        session()->flash('notify', ['message' => "{$response->response->CustomerMessage}. Payment initiation failed. Please try again.", 'type' => 'error']);
        return redirect()->route('checkout-page');
    }

    private function processPayStackPayment($validated_data, $cart_items, $total_amount, $order_number, $user_id, $shipping_cost, $address, $location_name, $area_name)
    {
        // Validate stock before creating the order
        foreach ($cart_items as $item) {
            $product = \App\Models\Products\Product::find($item->product->id);

            if (!$product || $product->stock_count < $item->quantity) {
                $available = $product ? $product->stock_count : 0;

                session()->flash('notify', [
                    'message' => "Sorry, '{$item->product->title}' only has {$available} left in stock. Please update your cart.",
                    'type' => 'error',
                ]);

                return redirect()->route('cart-page');
            }
        }

        // Create order first with 'pending' status
        $order = $this->createOrder(
            $validated_data,
            $cart_items,
            $total_amount,
            $order_number,
            $user_id,
            $shipping_cost,
            $address,
            $location_name,
            $area_name,
            'paystack'
        );

        // Store order ID in session for reference on return
        session()->put('pending_paystack_order_id', $order->id);

        // Initialize Paystack transaction
        $paystackController = app(PaystackController::class);
        return $paystackController->initializeTransaction($order, $validated_data['email'], $total_amount);
    }

    private function processPayPalPayment($validated_data, $cart_items, $total_amount, $order_number, $user_id, $shipping_cost, $address, $location_name, $area_name)
    {
        // Validate stock before creating the order
        foreach ($cart_items as $item) {
            $product = \App\Models\Products\Product::find($item->product->id);

            if (!$product || $product->stock_count < $item->quantity) {
                $available = $product ? $product->stock_count : 0;

                session()->flash('notify', [
                    'message' => "Sorry, '{$item->product->title}' only has {$available} left in stock. Please update your cart.",
                    'type' => 'error',
                ]);

                return redirect()->route('cart-page');
            }
        }

        // Create the order
        $order = $this->createOrder(
            $validated_data,
            $cart_items,
            $total_amount,
            $order_number,
            $user_id,
            $shipping_cost,
            $address,
            $location_name,
            $area_name,
            'paypal'
        );

        // Initialize PayPal payment (PayPalController handles the redirect to PayPal)
        $paypalController = app(\App\Http\Controllers\Payments\PayPalController::class);
        return $paypalController->initializePayment($order, $total_amount);
    }

        /**
     * The waiting/polling page. Shown after STK Push is initiated.
     */
    public function waiting()
    {
        $order_number = session('order_number');
        $order = Sale::with(['payment', 'order_delivery', 'order_items'])
            ->where('order_number', $order_number)
            ->first();

        if (!$order) {
            session()->flash('notify', ['message' => "No pending order found.", 'type' => 'error']);
            return redirect()->route('shop-page');
        }

        return view('pages.general.sales.waiting', compact('order_number', 'order'));
    }

    /**
     * Polling endpoint — returns current order + payment status as JSON.
     */
    public function status($orderNumber)
    {
        $order = Sale::with('payment')
            ->where('order_number', $orderNumber)
            ->first();

        if (!$order) {
            return response()->json(['status' => 'not_found'], 404);
        }

        return response()->json([
            'order_status'   => $order->status,
            'payment_status' => optional($order->payment)->status,
            'message' => optional($order->payment)->customer_message,
        ]);
    }

    private function createOrder($validated_data, $cart_items, $total_amount, $order_number, $user_id, $shipping_cost, $address, $location_name, $area_name, $payment_method)
    {
        $order = Sale::create([
            'order_number' => $order_number,
            'order_type' => 1,
            'discount_code' => null,
            'discount' => 0,
            'total_amount' => $total_amount,
            'payment_method' => $payment_method,
            'status' => 'payment_pending',
            'user_id' => $user_id,
        ]);

        OrderDelivery::create([
            'order_id' => $order->id,
            'full_name' => $validated_data['full_name'],
            'email' => $validated_data['email'],
            'phone_number' => $validated_data['phone_number'],
            'address' => $address,
            'additional_information' => $validated_data['additional_information'] ?? null,
            'location' => $location_name,
            'area' => $area_name,
            'shipping_cost' => $shipping_cost,
        ]);

        foreach ($cart_items as $item) {
            OrderItem::create([
                'product_id'    => $item->product->id,
                'title'         => $item->product->title,
                'quantity'      => $item->quantity,
                'buying_price'  => $item->product->buying_price,
                'selling_price' => $item->unit_price,
                'order_id'      => $order->id,
            ]);
        }

        return $order;
    }

    private function createPaymentRecord($order, $response, $gateway, $order_number)
    {
        $order->payment()->create([
            'payment_gateway' => $gateway,
            'merchant_request_id' => $response->response->MerchantRequestID ?? '',
            'checkout_request_id' => $response->response->CheckoutRequestID ?? '',
            'transaction_reference' => $order_number,
            'response_code' => $response->response->ResponseCode ?? '',
            'response_description' => $response->response->ResponseDescription ?? '',
            'customer_message' => $response->response->CustomerMessage ?? '',
            'status' => $response->response->ResponseCode === '0' ? 'pending' : 'failed',
            'order_id' => $order->id,
        ]);
    }

    public function success()
    {
        $order_number = session('order_number');
        $order = Sale::with(['payment', 'order_delivery', 'order_items'])
            ->where('order_number', $order_number)
            ->first();

        if (!$order) {
            session()->flash('notify', ['message' => "You currently have no successful order", 'type' => 'error']);
            return redirect()->route('shop-page');
        }

        // Clear cart now that order is confirmed paid.
        if (optional($order->payment)->status === 'paid') {
            Session::forget(['cart', 'cart_count']);
        }

        // META TRACKING PURCHASE EVENT
        // Get all product ids for Meta Ads!
        $product_ids = $order->order_items->pluck('product_id')->map(function($id) {
            return (string) $id;
        })->toArray();

        $eventId = 'purchase_' . $order->id . '_' . time();

        $userData = [];

        if ($order->order_delivery) {
            $delivery = $order->order_delivery;

            if ($delivery->email) {
                $userData['em'] = hash('sha256', strtolower($delivery->email));
            }

            if ($delivery->phone_number) {
                $userData['ph'] = hash('sha256', $this->capi->normalizePhoneNumber($delivery->phone_number));
            }

            if ($delivery->full_name) {
                $nameParts = explode(' ', $delivery->full_name, 2);
                $firstName = $nameParts[0];
                $lastName = $nameParts[1] ?? '';
                
                if ($firstName) {
                    $userData['fn'] = hash('sha256', strtolower($firstName));
                }
                if ($lastName) {
                    $userData['ln'] = hash('sha256', strtolower($lastName));
                }
            }

            if ($delivery->location && ($delivery->location !== 'Shop')) {
                $userData['ct'] = hash('sha256', strtolower($delivery->location));
            }
            if ($delivery->area && $delivery->area !== 'Shop') {
                $userData['zp'] = hash('sha256', strtolower($delivery->area));
            }
        }

        // Add standard data
        $userData['client_ip_address'] = request()->ip();
        $userData['client_user_agent'] = request()->header('User-Agent');
        
        if (request()->has('fbclid')) {
            $userData['fbclid'] = request()->input('fbclid');
        }
        
        if (isset($_COOKIE['_fbp'])) {
            $userData['fbp'] = $_COOKIE['_fbp'];
        }

        try {
            $this->capi->trackPurchase($order, $product_ids, $userData, $eventId);
            Log::info('CAPI purchase sent for order ' . $order->order_number);
        } catch (Exception $e) {
            Log::error('CAPI purchase failed: ' . $e->getMessage());
        }

        session()->put('meta_purchase', [
            'value' => $order->total_amount,
            'currency' => 'KES',
            'content_ids' => $product_ids,
            'content_type' => 'product',
            'num_items' => $order->order_items->count(),
            'event_id' => $eventId,
        ]);

        session()->forget('order_number');

        return match ($order->payment_method) {
            'paystack' => view('pages.general.sales.success-paystack', compact('order_number', 'order')),
            'paypal'   => view('pages.general.sales.success-paypal', compact('order_number', 'order')),
            default    => view('pages.general.sales.success', compact('order_number', 'order')),
        };
    }

    public function requestKCBSTKPush($order)
    {
        $order = Sale::where('order_number', $order)->firstOrFail();
        $payment = optional($order->payment);

        if ($payment->status === 'failed' || $payment->status === 'pending') {
            $amount = (int) round($order->total_amount);
            $phone_number = $order->order_delivery->phone_number;
            $order_number = $order->order_number;

            $kcb_mpesa_express = new KCBMpesaExpressController();
            $response = $kcb_mpesa_express->initiatePayment($phone_number, $amount, $order_number);

            if ($response->header->statusCode === '0') {
                $payment->update([
                    'merchant_request_id' => $response->response->MerchantRequestID,
                    'checkout_request_id' => $response->response->CheckoutRequestID,
                    'response_code' => $response->response->ResponseCode,
                    'response_description' => $response->response->ResponseDescription,
                    'customer_message' => $response->response->CustomerMessage,
                    'status' => $response->response->ResponseCode === '0' ? 'pending' : 'failed',
                ]);

                session()->flash('notify', ['message' => "Success. {$response->response->CustomerMessage}", 'type' => 'success']);
                return redirect()->back();
            }

            session()->flash('notify', ['message' => "Sorry. {$response->response->CustomerMessage}", 'type' => 'error']);
            return redirect()->back();
        }

        session()->flash('notify', ['message' => "Sorry. Cannot initiate payment at this time.", 'type' => 'error']);
        return redirect()->back();
    }

    /**
     * Now works for Daraja. Used for manual retry from admin
     * and customer-initiated retry from the waiting page.
     */
    public function requestSTKPush($order)
    {
        if (!session()->has('order_number') || session('order_number') !== $order) {
            abort(403, 'You cannot retry payment for this order.');
        }

        $order = Sale::where('order_number', $order)->firstOrFail();
        $payment = optional($order->payment);

        // Only allow retry when payment is pending or failed.
        if ($payment && !in_array($payment->status, ['pending', 'failed'], true)) {
            session()->flash('notify', ['message' => "Cannot initiate payment at this time.", 'type' => 'error']);
            return redirect()->back();
        }

        $amount = (float) $order->total_amount;
        $phone_number = $order->order_delivery->phone_number;

        $daraja = app(DarajaSTKPushController::class);
        $response = $daraja->initiatePayment($phone_number, $amount, $order->order_number);

        if (isset($response->response->ResponseCode) && $response->response->ResponseCode === '0') {
            // Update existing payment or create a new one
            if ($payment) {
                $payment->update([
                    'merchant_request_id'    => $response->response->MerchantRequestID ?? $payment->merchant_request_id,
                    'checkout_request_id'    => $response->response->CheckoutRequestID ?? $payment->checkout_request_id,
                    'response_code'          => $response->response->ResponseCode ?? '',
                    'response_description'   => $response->response->ResponseDescription ?? '',
                    'customer_message'       => $response->response->CustomerMessage ?? '',
                    'status'                 => 'pending',
                ]);
            } else {
                $order->payment()->create([
                    'payment_gateway'        => 'mpesa',
                    'merchant_request_id'    => $response->response->MerchantRequestID ?? '',
                    'checkout_request_id'    => $response->response->CheckoutRequestID ?? '',
                    'transaction_reference'  => $order->order_number,
                    'response_code'          => $response->response->ResponseCode ?? '',
                    'response_description'   => $response->response->ResponseDescription ?? '',
                    'customer_message'       => $response->response->CustomerMessage ?? '',
                    'status'                 => 'pending',
                    'order_id'               => $order->id,
                ]);
            }

            $order->update(['status' => 'payment_pending']);

            Session::put(['order_number' => $order->order_number, 'order_id' => $order->id]);

            session()->flash('notify', ['message' => $response->response->CustomerMessage, 'type' => 'success']);
            return redirect()->route('checkout.waiting');
        }

        session()->flash('notify', ['message' => $response->response->CustomerMessage, 'type' => 'error']);
        return redirect()->back();
    }
}
