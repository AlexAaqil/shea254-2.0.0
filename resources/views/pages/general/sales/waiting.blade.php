<x-guest-layout>
    <div class="OrderWaiting OrderSuccess">
        <div class="container">
            <div class="icon">
                <img src="/assets/images/mobile-wallet.gif" alt="Payment Processing Icon" />
            </div>

            <h1>Processing Payment</h1>
            <p>Your order (<span class="order_number">{{ $order_number }}</span>) is awaiting payment confirmation.</p>
            <p>Please check your phone and enter your M-Pesa PIN to complete the payment.</p>

            <div id="status_box" data-order="{{ $order_number }}">
                <p id="status_message">Waiting for payment confirmation...</p>
            </div>

            <div class="actions flex gap-8 align-center">
                {{-- Shown only after a failure --}}
                <div id="retry_box" style="display: none;">
                    <p>Payment was not completed. You can try again below.</p>
                    <form action="{{ route('checkout.retry-stk', $order_number) }}" method="post">
                        @csrf
                        <button type="submit" class="btn">Request STK Push Again</button>
                    </form>
                </div>

                <div class="continue_shopping_btn">
                    <a href="{{ Route::has('shop-page') ? route('shop-page') : '#' }}" class="btn">Continue Shopping</a>
                </div>
            </div>
        </div>
    </div>

    @push('scripts')
        <script>
        document.addEventListener('DOMContentLoaded', function () {
            const orderNumber = @json($order_number);
            const statusMessage = document.getElementById('status_message');
            const retryBox = document.getElementById('retry_box');

            // Poll every 3 seconds
            const pollInterval = setInterval(function () {
                fetch(`/api/orders/${orderNumber}/status`)
                    .then(r => r.json())
                    .then(data => {
                        if (data.order_status === 'paid') {
                            clearInterval(pollInterval);
                            statusMessage.textContent = 'Payment received! Redirecting...';
                            window.location.href = "{{ route('checkout.success') }}";
                        } else if (data.order_status === 'failed') {
                            clearInterval(pollInterval);
                            statusMessage.textContent = 'Payment failed.';
                            retryBox.style.display = 'block';
                        }
                    })
                    .catch(() => { /* ignore transient errors, keep polling */ });
            }, 3000);

            // Safety timeout — stop polling after 5 minutes
            setTimeout(function () {
                clearInterval(pollInterval);
                statusMessage.textContent = 'Payment confirmation timed out. Please contact support.';
                retryBox.style.display = 'block';
            }, 5 * 60 * 1000);
        });
        </script>
    @endpush
</x-guest-layout>