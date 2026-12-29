<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVolumeDiscount;
use App\Models\User;
use App\Services\AdminSettingsService;
use App\Services\AiOrderCallingService;
use App\Services\CouponEligibilityService;
use App\Services\CustomerNotificationService;
use App\Services\FraudCheckerService;
use App\Services\JwtService;
use App\Services\MetaConversionsApiService;
use App\Services\MfsVerifyService;
use App\Services\OrderAssignmentService;
use App\Services\SmsGatewayService;
use App\Services\SmsOtpService;
use App\Services\SslCommerzService;
use App\Support\BangladeshPhone;
use App\Support\ClientIp;
use Digitrix\OmniBarta\OmniBartaClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class OrderController extends Controller
{
    public function __construct(
        protected JwtService $jwtService,
        protected SmsOtpService $smsOtpService,
        protected SmsGatewayService $smsGatewayService,
        protected AdminSettingsService $settings,
        protected AiOrderCallingService $aiOrderCallingService,
        protected FraudCheckerService $fraudCheckerService,
        protected OrderAssignmentService $orderAssignmentService,
        protected CustomerNotificationService $customerNotificationService,
        protected CouponEligibilityService $couponEligibility,
        protected SslCommerzService $sslCommerzService,
        protected MetaConversionsApiService $metaConversionsApi,
        protected MfsVerifyService $mfsVerifyService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $orders = Order::query()
            ->with('items')
            ->where('user_id', $request->user()->id)
            ->where('status', '!=', 'incomplete')
            ->latest()
            ->get();

        return response()->json([
            'data' => $orders,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $payload = $this->validateOrderPayload($request);

        $customer = $this->resolveAuthenticatedUser($request);
        $timeLock = $this->resolveMinimumFormTimeBlock(
            $payload['checkout_intent_token'] ?? null,
            $customer !== null,
        );

        if ($timeLock) {
            return response()->json([
                'message' => $timeLock['message'],
                'retry_after_seconds' => $timeLock['retry_after_seconds'],
            ], $timeLock['status']);
        }

        $clientIp = $this->resolveClientIp($request);
        $fraudProtection = $this->resolveLocalFraudProtectionBlock(
            $payload['phone'],
            $clientIp,
        );

        if ($fraudProtection) {
            return response()->json([
                'message' => $fraudProtection['message'],
                'checkout_guard' => $fraudProtection,
            ], 429);
        }

        $checkoutGuard = $this->resolveCheckoutGuardBlock(
            $payload['phone'],
            $clientIp,
            $payload['device_id'] ?? null,
            $payload['cart_session_id'] ?? null,
        );

        $conditionalOtpReasons = $this->resolveConditionalOtpReasons($checkoutGuard);

        if ($checkoutGuard && $conditionalOtpReasons === null) {
            return response()->json([
                'message' => $checkoutGuard['message'],
                'checkout_guard' => $checkoutGuard,
            ], 429);
        }

        $surgeProtection = $this->resolveOrderSurgeProtection(true);

        if ($surgeProtection && ! $surgeProtection['otp_available']) {
            return response()->json([
                'message' => $surgeProtection['message'],
                'checkout_guard' => $surgeProtection,
            ], 429);
        }

        $requiresOrderOtp = $this->smsOtpService->isRequiredForEveryOrder()
            || $conditionalOtpReasons !== null
            || $surgeProtection !== null;

        if ($requiresOrderOtp) {
            if (empty($payload['otp_session_token'])) {
                $settings = $this->settings->getGroup('checkout_guard');
                $message = $conditionalOtpReasons !== null
                    ? (string) ($settings['suspicious_otp_message'] ?? 'Please verify your phone number to complete this order.')
                    : ($surgeProtection['message'] ?? 'Please verify the order OTP before placing your order.');

                return response()->json([
                    'message' => $message,
                    'requires_otp' => true,
                    'otp_reason' => $surgeProtection !== null
                        ? 'checkout_surge'
                        : ($conditionalOtpReasons !== null ? 'suspicious_order' : 'all_orders'),
                ], 428);
            }

            try {
                $this->smsOtpService->consumeVerified(
                    'order',
                    $payload['otp_session_token'],
                    $payload['phone'],
                );
            } catch (RuntimeException $exception) {
                throw ValidationException::withMessages([
                    'otp_session_token' => [$exception->getMessage()],
                ]);
            }
        }

        if ($payload['payment_method'] === 'sslcommerz') {
            return $this->storeSslCommerzOrder($payload, $customer, $clientIp);
        }

        $isMfs = in_array($payload['payment_method'], ['bkash', 'nagad', 'rocket', 'upay', 'mfs'], true);
        $mfsPaymentStatus = 'authorized';
        $mfsPaymentDetails = null;
        $provider = null;

        if ($isMfs) {
            $provider = in_array($payload['payment_method'], ['bkash', 'nagad', 'rocket', 'upay'], true)
                ? $payload['payment_method']
                : ($payload['mfs_provider'] ?? 'bkash');
            $trxId = strtoupper(trim((string) ($payload['trx_id'] ?? '')));

            if ($trxId === '') {
                throw ValidationException::withMessages([
                    'trx_id' => ['Please enter the Transaction ID (TrxID) after completing your mobile payment.'],
                ]);
            }

            $preCalculation = $this->prepareOrderPayload($payload, false, false, $customer, false);
            $expectedAmount = (float) $preCalculation['grand_total'];
            $mfsEnabled = (bool) $this->settings->getSetting('mfs_gateway.enabled', false);

            if ($mfsEnabled) {
                $verification = $this->mfsVerifyService->verifyTransaction(
                    $provider,
                    $trxId,
                    $expectedAmount,
                    null,
                    $payload['mfs_account_id'] ?? null
                );

                if ($verification['status'] === 'pending_sync') {
                    return response()->json([
                        'message' => $verification['message'],
                        'status' => 'pending_sync',
                        'retry_after_seconds' => $verification['retry_after_seconds'] ?? 30,
                        'code' => $verification['code'] ?? 'TRANSACTION_PENDING_SYNC',
                    ], 202);
                }

                if ($verification['status'] === 'failed' || ! ($verification['verified'] ?? false)) {
                    $isAlreadyConsumed = ($verification['code'] ?? '') === 'TRANSACTION_ALREADY_USED';

                    // If Digitrix reports already consumed, check if it's already used on another order or needs recovery
                    if ($isAlreadyConsumed) {
                        $existingOrder = Order::whereJsonContains('payment_details->trx_id', $trxId)->first();
                        if ($existingOrder) {
                            throw ValidationException::withMessages([
                                'trx_id' => ["এই Transaction ID ({$trxId}) দিয়ে ইতোমধ্যে অর্ডার #{$existingOrder->order_number} সম্পন্ন করা হয়েছে।"],
                            ]);
                        }

                        // Try non-consuming search on Digitrix MFS to verify the transaction was indeed received
                        $search = $this->mfsVerifyService->searchTransaction(
                            $provider,
                            $trxId,
                            $expectedAmount,
                            $payload['mfs_account_id'] ?? null
                        );

                        if ($search && in_array(strtolower((string) ($search['status'] ?? '')), ['consumed', 'verified'], true)) {
                            $verification = [
                                'status' => 'verified',
                                'verified' => true,
                                'usage_id' => $search['usage']['public_id'] ?? ($search['id'] ?? null),
                                'transaction' => [
                                    'trx_id' => $search['trx_id'] ?? $trxId,
                                    'amount' => $search['amount'] ?? $expectedAmount,
                                    'sender' => $search['sender_masked'] ?? null,
                                ],
                                'data' => $search,
                            ];
                        } else {
                            throw ValidationException::withMessages([
                                'trx_id' => [$verification['message'] ?: 'Transaction ID verification failed. Please check your payment SMS and try again.'],
                            ]);
                        }
                    } else {
                        throw ValidationException::withMessages([
                            'trx_id' => [$verification['message'] ?: 'Transaction ID verification failed. Please check your payment SMS and try again.'],
                        ]);
                    }
                }

                $mfsPaymentStatus = 'paid';
                $mfsPaymentDetails = [
                    'gateway' => 'mfs_verify',
                    'provider' => $provider,
                    'trx_id' => $verification['transaction']['trx_id'] ?? $trxId,
                    'usage_id' => $verification['usage_id'] ?? null,
                    'sender' => $verification['transaction']['sender'] ?? null,
                    'amount' => $verification['transaction']['amount'] ?? $expectedAmount,
                    'verified_at' => Carbon::now()->toIso8601String(),
                    'status' => 'consumed',
                    'raw' => $verification['data'] ?? [],
                ];
            } else {
                $mfsPaymentStatus = 'pending_verification';
                $mfsPaymentDetails = [
                    'gateway' => 'manual_mfs',
                    'provider' => $provider,
                    'trx_id' => $trxId,
                    'submitted_at' => Carbon::now()->toIso8601String(),
                ];
            }
        }

        $order = DB::transaction(function () use ($customer, $payload, $clientIp, $isMfs, $provider, $mfsPaymentStatus, $mfsPaymentDetails) {
            $prepared = $this->prepareOrderPayload($payload, true, false, $customer);
            $order = $this->findMatchingIncompleteOrder($customer, $prepared)
                ?? new Order(['order_number' => $this->generateOrderNumber()]);
            $hadIncompleteAssignment = $order->exists && $order->status === 'incomplete';

            $this->fillOrderFromPreparedPayload(
                $order,
                $customer,
                $payload,
                $prepared,
                $clientIp,
                'processing',
            );
            $order->payment_status = $isMfs ? $mfsPaymentStatus : ($payload['payment_method'] === 'cod' ? 'pending_collection' : 'authorized');
            if ($isMfs) {
                $order->payment_method = $provider;
                if ($mfsPaymentDetails) {
                    $order->payment_details = $mfsPaymentDetails;
                }
            }
            $order->tracking_number = $order->tracking_number ?: 'TRK-'.random_int(100000, 999999);
            $order->placed_at = Carbon::now();
            $order->completed_at = Carbon::now();
            $order->last_activity_at = Carbon::now();
            $order->save();

            $this->replaceOrderItems($order, $prepared['order_items'], true);
            $keptAssignment = $hadIncompleteAssignment
                ? $this->orderAssignmentService->keepExistingModeratorForStatus($order, 'processing')
                : null;
            $keptAssignment ?? $this->orderAssignmentService->assignProcessingOrder($order);

            if (! empty($prepared['coupon_code'])) {
                Coupon::where('code', $prepared['coupon_code'])->increment('used_count');
            }

            $this->deleteDuplicateIncompleteOrders($order, $customer, $prepared);

            return $order->load('items');
        });

        $this->dispatchPostResponseOrderWork($order);

        return response()->json([
            'message' => 'Order created successfully.',
            'data' => $order,
            'purchase_verification_token' => $this->purchaseVerificationToken($order),
            'checkout_guard' => $this->resolveNextCheckoutGuardState($order),
        ], 201);
    }

    public function sslCommerzSuccess(Request $request): JsonResponse|RedirectResponse
    {
        $order = $this->findSslCommerzOrder($request);

        if (! $order) {
            return $this->sslCommerzRedirect('fail', null, 'Order not found.');
        }

        try {
            $validation = $this->sslCommerzService->validateTransaction((string) $request->input('val_id'));
            $this->finalizeSslCommerzOrder($order, $validation);

            return $this->sslCommerzRedirect('success', $order);
        } catch (Throwable $exception) {
            $this->markSslCommerzOrderFailed($order, 'payment_validation_failed', $exception->getMessage());

            return $this->sslCommerzRedirect('fail', $order, 'Payment validation failed.');
        }
    }

    public function sslCommerzIpn(Request $request): JsonResponse
    {
        $order = $this->findSslCommerzOrder($request);

        if (! $order) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        try {
            $validationId = (string) ($request->input('val_id') ?: $request->input('val_id'));
            $validation = $validationId
                ? $this->sslCommerzService->validateTransaction($validationId)
                : $request->all();
            $this->finalizeSslCommerzOrder($order, $validation, false);

            return response()->json(['message' => 'Payment verified successfully.']);
        } catch (Throwable $exception) {
            $this->markSslCommerzOrderFailed($order, 'payment_ipn_failed', $exception->getMessage());

            return response()->json(['message' => 'Payment validation failed.'], 422);
        }
    }

    public function sslCommerzFail(Request $request): JsonResponse|RedirectResponse
    {
        $order = $this->findSslCommerzOrder($request);

        if ($order) {
            $this->markSslCommerzOrderFailed($order, 'payment_failed', $request->input('failedreason'));
        }

        return $this->sslCommerzRedirect('fail', $order, 'Payment failed.');
    }

    public function sslCommerzCancel(Request $request): JsonResponse|RedirectResponse
    {
        $order = $this->findSslCommerzOrder($request);

        if ($order) {
            $this->markSslCommerzOrderFailed($order, 'payment_cancelled', 'Customer cancelled payment.');
        }

        return $this->sslCommerzRedirect('cancel', $order, 'Payment cancelled.');
    }

    protected function storeSslCommerzOrder(array $payload, ?User $customer, ?string $clientIp): JsonResponse
    {
        $order = DB::transaction(function () use ($customer, $payload, $clientIp) {
            $prepared = $this->prepareOrderPayload($payload, true, false, $customer);
            $order = $this->findMatchingIncompleteOrder($customer, $prepared)
                ?? new Order(['order_number' => $this->generateOrderNumber()]);

            $this->fillOrderFromPreparedPayload(
                $order,
                $customer,
                $payload,
                $prepared,
                $clientIp,
                'pending',
            );
            $order->payment_status = 'pending';
            $order->tracking_number = null;
            $order->placed_at = null;
            $order->completed_at = null;
            $order->last_activity_at = Carbon::now();
            $order->save();

            $this->replaceOrderItems($order, $prepared['order_items'], false);
            $this->deleteDuplicateIncompleteOrders($order, $customer, $prepared);

            return $order->load('items');
        });

        try {
            $paymentSession = $this->sslCommerzService->initiate($order);
        } catch (Throwable $exception) {
            $this->markSslCommerzOrderFailed($order, 'payment_initiation_failed', $exception->getMessage());
            Log::warning('SSLCommerz payment initiation failed.', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'reason' => $exception->getMessage(),
            ]);

            return response()->json([
                'message' => $this->publicSslCommerzFailureMessage($exception),
                'data' => $order->fresh('items'),
            ], 422);
        }

        return response()->json([
            'message' => 'SSLCommerz payment session created successfully.',
            'data' => $order,
            'purchase_verification_token' => $this->purchaseVerificationToken($order),
            'payment' => [
                'provider' => 'sslcommerz',
                'redirect_url' => $paymentSession['GatewayPageURL'],
                'session_key' => $paymentSession['sessionkey'] ?? null,
            ],
            'checkout_guard' => $this->resolveNextCheckoutGuardState($order),
        ], 201);
    }

    protected function publicSslCommerzFailureMessage(Throwable $exception): string
    {
        $message = trim($exception->getMessage());

        return match (true) {
            $message === 'SSLCommerz payment is not enabled.' => 'SSLCommerz payment is not enabled yet. Please choose Cash on Delivery.',
            $message === 'SSLCommerz credentials are not configured.' => 'SSLCommerz credentials are missing. Please check payment gateway settings.',
            str_contains($message, 'could not be created') => 'SSLCommerz service is not responding right now. Please try again or choose Cash on Delivery.',
            str_contains($message, 'did not return a payment URL') => 'SSLCommerz did not return a payment link. Please check sandbox/live credential mode.',
            $message !== '' => "SSLCommerz rejected the payment request: {$message}",
            default => 'SSLCommerz payment could not be started. Please try again or choose Cash on Delivery.',
        };
    }

    protected function findSslCommerzOrder(Request $request): ?Order
    {
        $orderId = $request->input('value_a');
        $orderNumber = $request->input('tran_id') ?: $request->input('value_b');

        if (! $orderId && ! $orderNumber) {
            return null;
        }

        return Order::query()
            ->with('items')
            ->when($orderId, fn ($query) => $query->whereKey($orderId))
            ->when(! $orderId && $orderNumber, fn ($query) => $query->where('order_number', $orderNumber))
            ->first();
    }

    protected function finalizeSslCommerzOrder(Order $order, array $validation, bool $dispatchWork = true): void
    {
        if (! $this->sslCommerzService->isSuccessful($validation)) {
            throw new RuntimeException('SSLCommerz payment was not valid.');
        }

        $validatedTransactionId = (string) ($validation['tran_id'] ?? '');

        if ($validatedTransactionId && $validatedTransactionId !== $order->order_number) {
            throw new RuntimeException('SSLCommerz transaction does not match this order.');
        }

        $validatedAmount = round((float) ($validation['amount'] ?? $validation['store_amount'] ?? 0), 2);
        $orderAmount = round((float) $order->grand_total, 2);

        if ($validatedAmount <= 0 || abs($validatedAmount - $orderAmount) > 0.01) {
            throw new RuntimeException('SSLCommerz amount does not match this order.');
        }

        $shouldDispatch = false;

        DB::transaction(function () use ($order, &$shouldDispatch): void {
            $lockedOrder = Order::query()
                ->with('items')
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->payment_status === 'paid') {
                return;
            }

            $this->decrementInventoryForPlacedOrder($lockedOrder);

            $lockedOrder->payment_status = 'paid';
            $lockedOrder->status = 'processing';
            $lockedOrder->tracking_number = $lockedOrder->tracking_number ?: 'TRK-'.random_int(100000, 999999);
            $lockedOrder->placed_at = $lockedOrder->placed_at ?: Carbon::now();
            $lockedOrder->completed_at = $lockedOrder->completed_at ?: Carbon::now();
            $lockedOrder->last_activity_at = Carbon::now();
            $lockedOrder->save();

            $this->orderAssignmentService->assignProcessingOrder($lockedOrder);

            if (! empty($lockedOrder->coupon_code)) {
                Coupon::where('code', $lockedOrder->coupon_code)->increment('used_count');
            }

            $order->setRawAttributes($lockedOrder->getAttributes(), true);
            $shouldDispatch = true;
        });

        $freshOrder = $order->fresh('items');

        if ($dispatchWork && $shouldDispatch) {
            $this->dispatchPostResponseOrderWork($freshOrder);

            return;
        }

        $this->dispatchPostResponseFraudCheck($freshOrder);
    }

    private function deductClothingStock(Product $product, int $variantId, int $quantity): void
    {
        $changed = $product->activeVariations()->whereKey($variantId)
            ->where('inventory', '>=', $quantity)->decrement('inventory', $quantity);
        if ($changed !== 1) {
            throw ValidationException::withMessages(['items' => ['Selected clothing option is unavailable.']]);
        }
    }

    protected function decrementInventoryForPlacedOrder(Order $order): void
    {
        foreach ($order->items as $item) {
            if (! $item->product_id) {
                continue;
            }

            $product = Product::query()
                ->whereKey($item->product_id)
                ->lockForUpdate()
                ->first();

            if ($product?->product_type === 'clothing' && $item->variant_id && ! $item->is_free_gift) {
                $this->deductClothingStock($product, (int) $item->variant_id, (int) $item->quantity);
            }
            if (! $product || ! $product->manage_stock) {
                continue;
            }

            if ($item->is_free_gift) {
                if ($product->inventory > 0) {
                    Product::query()
                        ->whereKey($product->id)
                        ->where('inventory', '>', 0)
                        ->decrement('inventory');
                }

                continue;
            }

            $quantity = max(1, (int) $item->quantity);
            $updated = Product::query()
                ->whereKey($product->id)
                ->where('inventory', '>=', $quantity)
                ->decrement('inventory', $quantity);

            if ($updated !== 1) {
                throw ValidationException::withMessages([
                    'items' => ["{$product->name} does not have enough stock."],
                ]);
            }
        }
    }

    protected function markSslCommerzOrderFailed(Order $order, string $statusDetail, ?string $message = null): void
    {
        $notes = trim(implode("\n", array_filter([
            $order->notes,
            'SSLCommerz: '.$statusDetail.($message ? ' - '.$message : ''),
        ])));

        $order->forceFill([
            'status' => 'cancelled',
            'payment_status' => 'failed',
            'last_activity_at' => Carbon::now(),
            'notes' => $notes ?: null,
        ])->save();
    }

    protected function sslCommerzRedirect(string $state, ?Order $order, ?string $message = null): RedirectResponse
    {
        $path = $state === 'success' ? '/checkout/success' : '/checkout';
        $query = [
            'payment' => 'sslcommerz',
            'status' => $state,
        ];

        if ($order) {
            $query['order_id'] = $order->order_number;
        }

        if ($message) {
            $query['message'] = $message;
        }

        return redirect()->away($this->sslCommerzService->frontendUrl($path, $query));
    }

    public function storeIncomplete(Request $request): JsonResponse
    {
        $payload = $this->validateOrderPayload($request);
        $customer = $this->resolveAuthenticatedUser($request);
        $clientIp = $this->resolveClientIp($request);
        $checkoutGuard = $this->resolveIncompleteOrderGuardBlock(
            $payload['phone'],
            $clientIp,
            $payload['device_id'] ?? null,
            $payload['cart_session_id'] ?? null,
        );

        if ($checkoutGuard) {
            return response()->json([
                'message' => 'Incomplete order skipped during checkout cooldown.',
                'data' => null,
                'checkout_guard' => $checkoutGuard,
                'incomplete_order_skipped' => true,
            ]);
        }

        $order = DB::transaction(function () use ($customer, $payload, $clientIp) {
            $prepared = $this->prepareOrderPayload($payload, false, false, $customer, false);
            $recentCompletedOrder = $this->findRecentCompletedOrder($customer, $prepared);

            if ($recentCompletedOrder) {
                return $recentCompletedOrder->load('items');
            }

            $order = $this->findMatchingIncompleteOrder($customer, $prepared)
                ?? new Order(['order_number' => $this->generateOrderNumber()]);

            $this->fillOrderFromPreparedPayload(
                $order,
                $customer,
                $payload,
                $prepared,
                $clientIp,
                'incomplete',
            );
            $order->payment_status = 'pending';
            $order->tracking_number = null;
            $order->placed_at = null;
            $order->completed_at = null;
            $order->last_activity_at = Carbon::now();
            $order->save();

            $this->replaceOrderItems($order, $prepared['order_items'], false);
            $this->orderAssignmentService->assignIncompleteOrder($order);
            $this->deleteDuplicateIncompleteOrders($order, $customer, $prepared);

            return $order->load('items');
        });

        return response()->json([
            'message' => 'Incomplete order saved successfully.',
            'data' => $order,
        ]);
    }

    public function sendOtp(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'device_id' => ['nullable', 'string', 'max:120'],
            'cart_session_id' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            if (! $this->smsOtpService->isRequiredForEveryOrder()) {
                $checkoutGuard = $this->resolveCheckoutGuardBlock(
                    $payload['phone'],
                    $this->resolveClientIp($request),
                    $payload['device_id'] ?? null,
                    $payload['cart_session_id'] ?? null,
                );

                $surgeProtection = $this->resolveOrderSurgeProtection();

                if ($this->resolveConditionalOtpReasons($checkoutGuard) === null && ! ($surgeProtection['otp_available'] ?? false)) {
                    return response()->json([
                        'message' => 'OTP verification is not required for this order.',
                    ], 422);
                }
            }

            $otp = $this->smsOtpService->issue('order', $payload['phone'], null, [
                'name' => $payload['customer_name'] ?? 'Customer',
            ]);

            return response()->json([
                'message' => 'Order OTP sent successfully.',
                'data' => $otp,
            ]);
        } catch (Throwable $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'otp_session_token' => ['required', 'string'],
            'code' => ['required', 'string', 'size:6'],
        ]);

        try {
            $result = $this->smsOtpService->verify(
                'order',
                $payload['otp_session_token'],
                $payload['code'],
                $payload['phone'],
            );

            return response()->json([
                'message' => 'Order OTP verified successfully.',
                'data' => $result,
            ]);
        } catch (Throwable $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    public function track(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'order_number' => ['nullable', 'string', 'required_without:tracking_number'],
            'tracking_number' => ['nullable', 'string', 'required_without:order_number'],
            'phone' => ['required', 'string', 'max:30'],
        ]);

        try {
            $phone = BangladeshPhone::normalizeToLocal($payload['phone']);
        } catch (InvalidArgumentException) {
            return response()->json(['message' => 'Order could not be found.'], 404);
        }
        $phoneVariants = [$phone, '880'.substr($phone, 1), '+880'.substr($phone, 1)];

        $order = Order::query()
            ->where(function ($query) use ($payload): void {
                if (! empty($payload['order_number'])) {
                    $query->where('order_number', $payload['order_number']);
                } else {
                    $query->where('tracking_number', $payload['tracking_number']);
                }
            })
            ->where(function ($query) use ($phone, $phoneVariants): void {
                $query->where('normalized_phone', $this->normalizePhoneForMatch($phone))
                    ->orWhereIn('phone', $phoneVariants);
            })
            ->with('items')
            ->first();

        if (! $order) {
            return response()->json([
                'message' => 'Order could not be found.',
            ], 404);
        }

        return response()->json([
            'data' => [
                'order_number' => $order->order_number,
                'tracking_number' => $order->tracking_number,
                'status' => $order->status,
                'payment_method' => $order->payment_method,
                'payment_status' => $order->payment_status,
                'placed_at' => $order->placed_at,
                'updated_at' => $order->updated_at,
                'items' => $order->items->map(fn ($item): array => [
                    'product_name' => $item->product_name,
                    'quantity' => $item->quantity,
                ])->values(),
            ],
        ]);
    }

    public function verifyPurchase(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'order_number' => ['required', 'string', 'max:80'],
            'verification_token' => ['required', 'string', 'size:64'],
        ]);
        $order = Order::query()
            ->where('order_number', $payload['order_number'])
            ->with('items')
            ->first();

        if (! $order || ! hash_equals(
            $this->purchaseVerificationToken($order),
            $payload['verification_token'],
        )) {
            return response()->json(['confirmed' => false], 404);
        }

        $confirmed = $order->placed_at
            && ! in_array($order->status, ['pending', 'incomplete', 'cancelled', 'refunded'], true)
            && ($order->payment_method !== 'sslcommerz' || $order->payment_status === 'paid');

        return response()->json([
            'confirmed' => (bool) $confirmed,
            'data' => $confirmed ? [
                'order_number' => $order->order_number,
                'subtotal' => $order->subtotal,
                'shipping_total' => $order->shipping_total,
                'discount_total' => $order->discount_total,
                'grand_total' => $order->grand_total,
                'items' => $order->items->map(fn ($item): array => [
                    'product_name' => $item->product_name,
                    'sku' => $item->sku,
                    'price' => $item->price,
                    'quantity' => $item->quantity,
                    'line_total' => $item->line_total,
                ]),
            ] : null,
        ]);
    }

    public function checkoutIntent(): JsonResponse
    {
        $issuedAt = Carbon::now()->timestamp;
        $payload = $issuedAt.'|'.Str::random(32);
        $encodedPayload = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        $signature = hash_hmac('sha256', $encodedPayload, (string) config('app.key'));

        return response()->json([
            'data' => [
                'token' => $encodedPayload.'.'.$signature,
                'issued_at' => Carbon::createFromTimestamp($issuedAt)->toIso8601String(),
            ],
        ]);
    }

    protected function purchaseVerificationToken(Order $order): string
    {
        return hash_hmac(
            'sha256',
            'purchase|'.$order->id.'|'.$order->order_number,
            (string) config('app.key'),
        );
    }

    protected function validateOrderPayload(Request $request): array
    {
        $payload = $request->validate([
            'customer_name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['required', 'string', 'max:30'],
            'payment_method' => ['required', 'in:stripe,paypal,cod,sslcommerz,bkash,nagad,rocket,upay,mfs'],
            'mfs_provider' => ['nullable', 'string', 'in:bkash,nagad,rocket,upay'],
            'trx_id' => ['nullable', 'string', 'max:100'],
            'mfs_account_id' => ['nullable', 'string', 'max:255'],
            'shipping_method' => ['required', 'string', 'max:80'],
            'shipping_charge' => ['nullable', 'numeric', 'min:0'],
            'landing_checkout_slug' => ['nullable', 'string', 'max:180', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'landing_checkout_offer' => ['nullable', 'array:block_id,package_index'],
            'landing_checkout_offer.block_id' => ['required_with:landing_checkout_offer', 'string', 'max:180'],
            'landing_checkout_offer.package_index' => ['nullable', 'integer', 'between:1,10'],
            'coupon_code' => ['nullable', 'string', 'max:80'],
            'otp_session_token' => ['nullable', 'string'],
            'checkout_intent_token' => ['nullable', 'string', 'max:512'],
            'device_id' => ['nullable', 'string', 'max:120'],
            'cart_session_id' => ['nullable', 'string', 'max:120'],
            'order_source' => ['nullable', 'string', 'max:80'],
            'order_source_detail' => ['nullable', 'string', 'max:255'],
            'referrer_url' => ['nullable', 'string', 'max:2000'],
            'utm_source' => ['nullable', 'string', 'max:120'],
            'meta_fbp' => ['nullable', 'string', 'max:255'],
            'meta_fbc' => ['nullable', 'string', 'max:255'],
            'meta_campaign_facebook_pixel_ids' => ['nullable', 'array', 'max:20'],
            'meta_campaign_facebook_pixel_ids.*' => ['string', 'max:80', 'regex:/^[A-Za-z0-9_-]+$/', 'distinct'],
            'meta_event_source_url' => ['nullable', 'url:http,https', 'max:2000'],
            'meta_landing_page_slug' => ['nullable', 'string', 'max:180', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'meta_user_agent' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'shipping_address' => ['required', 'array'],
            'shipping_address.address' => ['required', 'string', 'max:1000'],
            'shipping_address.city' => ['nullable', 'string', 'max:120'],
            'shipping_address.country' => ['nullable', 'string', 'max:120'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100'],
            'items.*.volume_discount_id' => ['nullable', 'integer', 'exists:product_volume_discounts,id'],
            'items.*.variant_id' => ['nullable'],
            'items.*.variantId' => ['nullable'],
            'items.*.variant_title' => ['nullable', 'string', 'max:255'],
            'items.*.variantTitle' => ['nullable', 'string', 'max:255'],
            'items.*.variant_attributes' => ['nullable', 'array'],
            'items.*.variantAttributes' => ['nullable', 'array'],
            'items.*.variant_image' => ['nullable', 'string', 'max:2000'],
            'items.*.variantImage' => ['nullable', 'string', 'max:2000'],
            'items.*.variant_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.variantPrice' => ['nullable', 'numeric', 'min:0'],
            'items.*.price' => ['nullable', 'numeric', 'min:0'],
            'items.*.sku' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $payload['phone'] = BangladeshPhone::normalizeToLocal($payload['phone']);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'phone' => [$exception->getMessage()],
            ]);
        }

        return $payload;
    }

    protected function prepareOrderPayload(
        array $payload,
        bool $enforceInventory,
        bool $includeFraudCheck,
        ?User $customer = null,
        bool $enforceCouponUsageLimit = true,
    ): array {
        $productIds = collect($payload['items'])->pluck('product_id')->unique()->sort()->values()->all();
        $products = Product::query()
            ->whereIn('id', $productIds)
            ->orderBy('id')
            ->when($enforceInventory, fn ($query) => $query->lockForUpdate())
            ->get()
            ->keyBy('id');
        $tierIds = collect($payload['items'])->pluck('volume_discount_id')->filter()->all();
        $tiers = ProductVolumeDiscount::with('freeProduct')
            ->whereIn('id', $tierIds)
            ->get()
            ->keyBy('id');

        $subtotal = 0;
        $orderItems = [];

        $seenLines = [];
        foreach ($payload['items'] as $index => $item) {
            $product = $products->get($item['product_id']);

            if (! $product) {
                throw ValidationException::withMessages([
                    'items' => ['One or more products could not be found.'],
                ]);
            }

            if (! $product->is_active) {
                throw ValidationException::withMessages([
                    'items' => ["{$product->name} is not available for checkout."],
                ]);
            }

            if ($product->stock_status === 'out_of_stock') {
                throw ValidationException::withMessages([
                    'items' => ["{$product->name} is out of stock."],
                ]);
            }

            $tier = ! empty($item['volume_discount_id'])
                ? $tiers->get($item['volume_discount_id'])
                : null;

            if ($tier) {
                if ($tier->product_id !== $product->id || ! $tier->is_active) {
                    throw ValidationException::withMessages([
                        'items' => ["Selected volume discount is not available for {$product->name}."],
                    ]);
                }

                if (! $this->tierSupportsQuantity($tier, (int) $item['quantity'])) {
                    throw ValidationException::withMessages([
                        'items' => [$this->tierQuantityMessage($tier)],
                    ]);
                }
            }

            if ($enforceInventory && $product->manage_stock && $product->inventory < $item['quantity']) {
                throw ValidationException::withMessages([
                    'items' => ["{$product->name} does not have enough stock."],
                ]);
            }

            $variantId = $item['variant_id'] ?? $item['variantId'] ?? null;
            $variantTitle = $item['variant_title'] ?? $item['variantTitle'] ?? null;
            $variantAttributes = $item['variant_attributes'] ?? $item['variantAttributes'] ?? null;
            $variantImage = $item['variant_image'] ?? $item['variantImage'] ?? null;
            $customPrice = isset($item['variant_price']) || isset($item['variantPrice']) || isset($item['price'])
                ? (float) ($item['variant_price'] ?? $item['variantPrice'] ?? $item['price'])
                : null;

            if ($product->product_type === 'clothing' && ($variantId || $product->variations()->exists())) {
                $variant = is_numeric($variantId) ? $product->activeVariations()->find((int) $variantId) : null;
                if (! $variant || ($enforceInventory && $variant->inventory < $item['quantity'])) {
                    throw ValidationException::withMessages(['items' => ['Choose an available clothing option.']]);
                }
                $variantId = $variant->id;
                $variantTitle = $variant->title;
                $variantImage = $variant->image_url;
                $customPrice = (float) $variant->price;
                $item['sku'] = $variant->sku;
            }

            $key = $product->id.':'.($product->product_type === 'clothing' ? (int) $variantId : 0);
            if (isset($seenLines[$key])) {
                throw ValidationException::withMessages(["items.{$index}.product_id" => ['Duplicate product option.']]);
            }
            $seenLines[$key] = true;

            $lineTotal = $tier
                ? $this->calculateVolumeDiscountLineTotal($tier, (int) $item['quantity'])
                : (($customPrice ?? (float) $product->price) * (int) $item['quantity']);

            $subtotal += $lineTotal;
            $orderItems[] = [
                'product' => $product,
                'tier' => $tier,
                'quantity' => (int) $item['quantity'],
                'line_total' => $lineTotal,
                'variant_id' => $variantId,
                'variant_title' => $variantTitle,
                'variant_attributes' => $variantAttributes,
                'variant_image' => $variantImage,
                'price' => $customPrice,
                'sku' => $item['sku'] ?? null,
            ];
        }

        $coupon = $this->resolveCoupon(
            $payload['coupon_code'] ?? null,
            $subtotal,
            $enforceCouponUsageLimit,
        );

        if ($coupon && $enforceCouponUsageLimit) {
            $this->couponEligibility->assertEligible(
                $coupon,
                [
                    'source' => $payload['order_source'] ?? null,
                    'phone' => $payload['phone'] ?? null,
                    'email' => $payload['email'] ?? null,
                ],
                $customer,
            );
            $this->ensureCouponPerUserLimit($coupon, $payload, $customer);
        }

        $discountTotal = $coupon ? $this->calculateCouponDiscount($coupon, $subtotal) : 0;
        $shippingAddress = [
            'address' => $payload['shipping_address']['address'],
            // Delivery area determines the fee, not the customer's city.
            'city' => $payload['shipping_address']['city'] ?? '',
            'country' => $payload['shipping_address']['country'] ?? 'Bangladesh',
        ];
        $shippingTotal = $this->landingPackageHasFreeDelivery($payload) ? 0.0 : $this->resolveShippingTotal(
            $payload['shipping_method'],
            $subtotal,
            isset($payload['shipping_charge']) ? (float) $payload['shipping_charge'] : null
        );

        return [
            'order_items' => $orderItems,
            'subtotal' => $subtotal,
            'discount_total' => $discountTotal,
            'coupon_code' => $coupon?->code,
            'shipping_total' => $shippingTotal,
            'grand_total' => $subtotal + $shippingTotal - $discountTotal,
            'shipping_address' => $shippingAddress,
            'fraud_check' => $includeFraudCheck ? $this->resolveFraudCheck($payload['phone']) : null,
            'normalized_phone' => $this->normalizePhoneForMatch($payload['phone']),
            'normalized_address_hash' => $this->hashAddressForMatch($shippingAddress),
            'cart_hash' => $this->hashCartForMatch($payload),
            'cart_session_id' => $payload['cart_session_id'] ?? null,
        ];
    }

    protected function fillOrderFromPreparedPayload(
        Order $order,
        ?User $customer,
        array $payload,
        array $prepared,
        ?string $clientIp,
        string $status,
    ): void {
        $order->fill([
            'user_id' => $customer?->id,
            'customer_name' => $payload['customer_name'],
            'email' => $payload['email'] ?? $customer?->email ?? $order->email ?? $this->buildGuestEmail($payload['phone']),
            'phone' => $payload['phone'],
            'normalized_phone' => $prepared['normalized_phone'],
            'client_ip' => $clientIp,
            'device_id' => $payload['device_id'] ?? null,
            'cart_session_id' => $payload['cart_session_id'] ?? null,
            'cart_hash' => $prepared['cart_hash'],
            'order_source' => $this->normalizeOrderSource($payload['order_source'] ?? null, $payload['utm_source'] ?? null, $payload['referrer_url'] ?? null),
            'order_source_detail' => $payload['order_source_detail'] ?? null,
            'referrer_url' => $payload['referrer_url'] ?? null,
            'utm_source' => $payload['utm_source'] ?? null,
            'meta_fbp' => $payload['meta_fbp'] ?? null,
            'meta_fbc' => $payload['meta_fbc'] ?? null,
            'meta_campaign_facebook_pixel_ids' => $payload['meta_campaign_facebook_pixel_ids'] ?? null,
            'meta_event_source_url' => $payload['meta_event_source_url'] ?? null,
            'meta_landing_page_slug' => $payload['meta_landing_page_slug'] ?? null,
            'meta_user_agent' => $payload['meta_user_agent'] ?? null,
            'status' => $status,
            'payment_method' => $payload['payment_method'],
            'subtotal' => $prepared['subtotal'],
            'discount_total' => $prepared['discount_total'],
            'coupon_code' => $prepared['coupon_code'],
            'shipping_total' => $prepared['shipping_total'],
            'grand_total' => $prepared['grand_total'],
            'shipping_address' => $prepared['shipping_address'],
            'normalized_address_hash' => $prepared['normalized_address_hash'],
            'fraud_check' => $prepared['fraud_check'],
            'notes' => $payload['notes'] ?? null,
        ]);
    }

    protected function replaceOrderItems(Order $order, array $orderItems, bool $decrementInventory): void
    {
        $order->items()->delete();

        foreach ($orderItems as $item) {
            /** @var Product $product */
            $product = $item['product'];
            $variantId = $item['variant_id'] ?? $item['variantId'] ?? null;
            $variantTitle = $item['variant_title'] ?? $item['variantTitle'] ?? null;
            $variantAttributes = $item['variant_attributes'] ?? $item['variantAttributes'] ?? null;
            $variantImage = $item['variant_image'] ?? $item['variantImage'] ?? null;
            $customPrice = isset($item['price']) && (float) $item['price'] > 0 ? (float) $item['price'] : null;

            $itemPrice = $item['tier']
                ? round($item['line_total'] / max(1, $item['quantity']), 2)
                : ($customPrice ?? $product->price);

            $displayTitle = $variantTitle ? trim($variantTitle) : null;

            $orderItemData = [
                'product_id' => $product->id,
                'variant_id' => $variantId,
                'variant_title' => $variantTitle,
                'variant_attributes' => $variantAttributes,
                'volume_discount_id' => $item['tier']?->id,
                'product_name' => $product->name.($displayTitle ? " ({$displayTitle})" : ''),
                'sku' => $item['sku'] ?? $product->sku,
                'product_image' => $variantImage ?: $this->firstProductImage($product),
                'price' => $itemPrice,
                'quantity' => $item['quantity'],
                'line_total' => $item['line_total'],
                'is_free_gift' => false,
            ];

            $line = $order->items()->make($this->orderItemPayload($orderItemData));
            if ($product->product_type === 'clothing' && $variantId) {
                $line->variant_id = $variantId;
                $line->variant_title = $variantTitle;
                if ($decrementInventory) {
                    $this->deductClothingStock($product, (int) $variantId, (int) $item['quantity']);
                }
            }
            $line->save();

            if ($decrementInventory && $product->manage_stock) {
                $updated = Product::query()
                    ->whereKey($product->id)
                    ->where('inventory', '>=', $item['quantity'])
                    ->decrement('inventory', $item['quantity']);

                if ($updated !== 1) {
                    throw ValidationException::withMessages([
                        'items' => ["{$product->name} does not have enough stock."],
                    ]);
                }
            }

            if ($item['tier']?->freeProduct) {
                $gift = $item['tier']->freeProduct;

                $order->items()->create($this->orderItemPayload([
                    'product_id' => $gift->id,
                    'volume_discount_id' => $item['tier']->id,
                    'product_name' => $gift->name.' (Free Gift)',
                    'sku' => $gift->sku,
                    'product_image' => $this->firstProductImage($gift),
                    'price' => 0,
                    'quantity' => 1,
                    'line_total' => 0,
                    'is_free_gift' => true,
                ]));

                if ($decrementInventory && $gift->manage_stock && $gift->inventory > 0) {
                    Product::query()
                        ->whereKey($gift->id)
                        ->where('inventory', '>', 0)
                        ->decrement('inventory');
                }
            }
        }
    }

    protected function firstProductImage(Product $product): ?string
    {
        return $product->gallery[0] ?? null;
    }

    protected function tierSupportsQuantity(ProductVolumeDiscount $tier, int $quantity): bool
    {
        if ($quantity === (int) $tier->quantity) {
            return true;
        }

        return $quantity > (int) $tier->quantity && $tier->extra_unit_price !== null;
    }

    protected function tierQuantityMessage(ProductVolumeDiscount $tier): string
    {
        if ($tier->extra_unit_price !== null) {
            return "{$tier->label} requires at least {$tier->quantity} items.";
        }

        return "{$tier->label} requires exactly {$tier->quantity} items.";
    }

    protected function calculateVolumeDiscountLineTotal(ProductVolumeDiscount $tier, int $quantity): float
    {
        $baseQuantity = max(1, (int) $tier->quantity);
        $extraQuantity = max(0, $quantity - $baseQuantity);

        return (float) $tier->flat_price + ($extraQuantity * (float) ($tier->extra_unit_price ?? 0));
    }

    protected function orderItemPayload(array $payload): array
    {
        if (! $this->orderItemsHaveProductImageColumn()) {
            unset($payload['product_image']);
        }

        return $payload;
    }

    protected function orderItemsHaveProductImageColumn(): bool
    {
        static $hasColumn = null;

        if ($hasColumn === null) {
            $hasColumn = Schema::hasColumn('order_items', 'product_image');
        }

        return $hasColumn;
    }

    protected function findMatchingIncompleteOrder(?User $customer, array $prepared): ?Order
    {
        $query = Order::query()->where('status', 'incomplete');

        if ($customer) {
            $query->where('user_id', $customer->id);
        } else {
            $cartSessionId = $prepared['cart_session_id'] ?? null;
            $normalizedPhone = $prepared['normalized_phone'] ?? null;

            if (! $cartSessionId && ! $normalizedPhone) {
                return null;
            }

            $query->where(function ($query) use ($cartSessionId, $normalizedPhone): void {
                if ($cartSessionId) {
                    $query->orWhere('cart_session_id', $cartSessionId);
                }

                if ($normalizedPhone) {
                    $query->orWhere('normalized_phone', $normalizedPhone);
                }
            });
        }

        return $query
            ->latest('last_activity_at')
            ->latest()
            ->first();
    }

    protected function findRecentCompletedOrder(?User $customer, array $prepared): ?Order
    {
        $query = Order::query()
            ->where('status', '!=', 'incomplete')
            ->where('cart_hash', $prepared['cart_hash'])
            ->where('completed_at', '>=', Carbon::now()->subMinutes(10));

        if ($customer) {
            $query->where('user_id', $customer->id);
        } else {
            $cartSessionId = $prepared['cart_session_id'] ?? null;
            $normalizedPhone = $prepared['normalized_phone'] ?? null;

            if (! $cartSessionId && ! $normalizedPhone) {
                return null;
            }

            $query->where(function ($query) use ($cartSessionId, $normalizedPhone): void {
                if ($normalizedPhone) {
                    $query->orWhere('normalized_phone', $normalizedPhone);

                    return;
                }

                if ($cartSessionId) {
                    $query->orWhere('cart_session_id', $cartSessionId);
                }
            });
        }

        return $query->latest('completed_at')->first();
    }

    protected function deleteDuplicateIncompleteOrders(
        Order $completedOrder,
        ?User $customer,
        array $prepared,
    ): void {
        $query = Order::query()
            ->where('status', 'incomplete')
            ->whereKeyNot($completedOrder->id);

        if ($customer) {
            $query->where('user_id', $customer->id);
        } else {
            $cartSessionId = $prepared['cart_session_id'] ?? null;
            $normalizedPhone = $prepared['normalized_phone'] ?? null;

            if (! $cartSessionId && ! $normalizedPhone) {
                return;
            }

            $query->where(function ($query) use ($cartSessionId, $normalizedPhone): void {
                if ($cartSessionId) {
                    $query->orWhere('cart_session_id', $cartSessionId);
                }

                if ($normalizedPhone) {
                    $query->orWhere('normalized_phone', $normalizedPhone);
                }
            });
        }

        $query->get()->each(function (Order $order): void {
            $order->items()->delete();
            $order->delete();
        });
    }

    protected function normalizePhoneForMatch(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', trim($phone)) ?? '';

        if (str_starts_with($digits, '880') && strlen($digits) === 13) {
            return '0'.substr($digits, 3);
        }

        return $digits;
    }

    /**
     * @return array<int, string>
     */
    protected function phoneVariantsForMatch(string $phone): array
    {
        $normalized = $this->normalizePhoneForMatch($phone);
        $variants = [trim($phone), $normalized];

        if (str_starts_with($normalized, '0') && strlen($normalized) === 11) {
            $international = '880'.substr($normalized, 1);
            $variants[] = $international;
            $variants[] = '+'.$international;
        }

        return array_values(array_unique(array_filter(
            $variants,
            fn (string $value): bool => trim($value) !== '',
        )));
    }

    protected function hashAddressForMatch(array $shippingAddress): string
    {
        $normalized = collect([
            $shippingAddress['address'] ?? '',
            $shippingAddress['city'] ?? '',
            $shippingAddress['country'] ?? '',
        ])
            ->map(fn ($value) => preg_replace('/\s+/', ' ', strtolower(trim((string) $value))))
            ->filter()
            ->implode('|');

        return hash('sha256', $normalized);
    }

    protected function hashCartForMatch(array $payload): string
    {
        $items = collect($payload['items'])
            ->map(fn (array $item) => [
                'product_id' => (int) $item['product_id'],
                'quantity' => (int) $item['quantity'],
                'volume_discount_id' => isset($item['volume_discount_id'])
                    ? (int) $item['volume_discount_id']
                    : null,
            ])
            ->sortBy([
                ['product_id', 'asc'],
                ['volume_discount_id', 'asc'],
                ['quantity', 'asc'],
            ])
            ->values()
            ->all();

        return hash('sha256', json_encode([
            'items' => $items,
            'shipping_method' => $payload['shipping_method'],
            'coupon_code' => strtoupper((string) ($payload['coupon_code'] ?? '')),
        ]));
    }

    protected function generateOrderNumber(): string
    {
        do {
            $orderNumber = 'SBA-'.random_int(10000000, 99999999);
        } while (Order::where('order_number', $orderNumber)->exists());

        return $orderNumber;
    }

    protected function resolveCoupon(?string $couponCode, float $subtotal, bool $lockForUpdate = false): ?Coupon
    {
        if (! $couponCode) {
            return null;
        }

        $coupon = Coupon::where('code', strtoupper($couponCode))
            ->where('is_active', true)
            ->when($lockForUpdate, fn ($query) => $query->lockForUpdate())
            ->first();

        if (! $coupon) {
            return null;
        }

        if (($coupon->starts_at && $coupon->starts_at->isFuture()) ||
            ($coupon->ends_at && $coupon->ends_at->isPast())) {
            return null;
        }

        if ($coupon->usage_limit && $coupon->used_count >= $coupon->usage_limit) {
            return null;
        }

        if ($subtotal < (float) $coupon->minimum_order_amount) {
            return null;
        }

        if ($coupon->maximum_order_amount !== null && $subtotal > (float) $coupon->maximum_order_amount) {
            return null;
        }

        return $coupon;
    }

    protected function calculateCouponDiscount(Coupon $coupon, float $subtotal): float
    {
        return $coupon->type === 'fixed'
            ? min((float) $coupon->value, $subtotal)
            : round($subtotal * ((float) $coupon->value / 100), 2);
    }

    protected function ensureCouponPerUserLimit(Coupon $coupon, array $payload, ?User $customer): void
    {
        $limit = (int) ($coupon->per_user_limit ?? 0);

        if ($limit < 1) {
            return;
        }

        $count = $this->couponUsageCount($coupon, $payload, $customer);

        if ($count >= $limit) {
            throw ValidationException::withMessages([
                'coupon_code' => ["This coupon can only be used {$limit} time(s) per customer."],
            ]);
        }
    }

    protected function couponUsageCount(Coupon $coupon, array $payload, ?User $customer): int
    {
        $normalizedPhone = $this->normalizePhoneForMatch((string) ($payload['phone'] ?? ''));
        $normalizedEmail = strtolower(trim((string) ($payload['email'] ?? $customer?->email ?? '')));

        if (! $customer && $normalizedPhone === '' && $normalizedEmail === '') {
            return 0;
        }

        return Order::query()
            ->where('coupon_code', $coupon->code)
            ->whereNotIn('status', ['incomplete', 'cancelled', 'refunded'])
            ->where(function ($query) use ($customer, $normalizedPhone, $normalizedEmail): void {
                if ($customer) {
                    $query->orWhere('user_id', $customer->id);
                }

                if ($normalizedPhone !== '') {
                    $query
                        ->orWhere('normalized_phone', $normalizedPhone)
                        ->orWhere('phone', $normalizedPhone);
                }

                if ($normalizedEmail !== '') {
                    $query->orWhereRaw('LOWER(email) = ?', [$normalizedEmail]);
                }
            })
            ->count();
    }

    protected function landingPackageHasFreeDelivery(array $payload): bool
    {
        $offer = $payload['landing_checkout_offer'] ?? null;
        $slug = $payload['landing_checkout_slug'] ?? null;
        $item = $payload['items'][0] ?? null;
        if (! $offer || ! $slug || ! $item ||
            ! in_array($payload['shipping_method'], ['inside-dhaka', 'outside-dhaka'], true)) {
            return false;
        }

        $page = \App\Models\StorefrontPage::query()
            ->where('slug', $slug)->where('template', 'landing')->where('status', 'published')->first();
        $blocks = $page?->builder_json ?? [];
        $index = (int) ($offer['package_index'] ?? 0);
        while ($blocks !== []) {
            $block = array_pop($blocks);
            foreach ($block['columns'] ?? [] as $column) {
                array_push($blocks, ...($column['blocks'] ?? []));
            }
            if (($block['id'] ?? null) !== $offer['block_id'] || ($block['type'] ?? null) !== 'landing-checkout') {
                continue;
            }
            $content = $block['content'] ?? [];
            if ((int) ($content['productId'] ?? 0) !== (int) $item['product_id']) {
                return false;
            }
            $product = Product::query()->find($item['product_id']);
            if (! empty($item['variant_id']) && ! $product?->activeVariations()->whereKey($item['variant_id'])->exists()) {
                return false;
            }
            if (($content['quantityFreeDeliveryEnabled'] ?? false) === true
                && (int) $item['quantity'] >= max(1, (int) round((float) ($content['freeDeliveryMinQuantity'] ?? 2)))) {
                return true;
            }
            if ($index < 1 || ! empty($item['variant_id'])) {
                return false;
            }
            $quantity = max(1, (int) round((float) ($content["packageQuantity{$index}"] ?? $index)));

            return ($content["packageFreeDelivery{$index}"] ?? false) === true
                && $index <= min(10, max(1, (int) ($content['packageCount'] ?? 3)))
                && (int) ($content['productId'] ?? 0) === (int) $item['product_id']
                && $quantity === (int) $item['quantity']
                && ! Product::query()->whereKey($item['product_id'])->whereHas('activeVariations')->exists();
        }

        return false;
    }

    protected function resolveShippingTotal(string $shippingMethod, float $subtotal, ?float $customShippingTotal = null): float
    {
        if ($subtotal <= 0) {
            return 0;
        }

        if ($customShippingTotal !== null && $customShippingTotal >= 0) {
            return $customShippingTotal;
        }

        $productPageSettings = $this->settings->getGroup('product_page');

        // 1. Check dynamic free shipping
        $freeShippingEnabled = filter_var($productPageSettings['freeShippingEnabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $freeShippingThreshold = (float) ($productPageSettings['freeShippingThreshold'] ?? 0);
        if ($freeShippingEnabled && $freeShippingThreshold > 0 && $subtotal >= $freeShippingThreshold) {
            return 0.0;
        }

        // 2. Look up in dynamic shipping methods
        $shippingMethods = $productPageSettings['shippingMethods'] ?? [];
        if (is_array($shippingMethods) && ! empty($shippingMethods)) {
            $methodKey = strtolower(trim($shippingMethod));
            foreach ($shippingMethods as $method) {
                if (! ($method['isActive'] ?? true)) {
                    continue;
                }
                $id = (string) ($method['id'] ?? '');
                $name = strtolower(trim((string) ($method['name'] ?? '')));
                $slug = Str::slug($name);

                if ($methodKey === $id || $methodKey === $name || $methodKey === $slug) {
                    return (float) ($method['cost'] ?? 0);
                }
            }
        }

        return match ($shippingMethod) {
            'outside-dhaka', 'Outside Dhaka' => 120.0,
            'sub-dhaka', 'Sub Dhaka' => 100.0,
            default => 80.0,
        };
    }

    protected function resolveFraudCheck(string $phone): ?array
    {
        $fraudSettings = $this->settings->getGroup('fraud_checker');
        $provider = (string) ($fraudSettings['provider'] ?? 'onesoftcode');
        $apiKey = $provider === 'bd_courier'
            ? trim((string) ($fraudSettings['bd_courier_api_key'] ?? ''))
            : trim((string) ($fraudSettings['onesoftcode_api_key'] ?? $fraudSettings['api_key'] ?? ''));

        if (! ($fraudSettings['enabled'] ?? false) || $apiKey === '') {
            return null;
        }

        try {
            return $this->fraudCheckerService->check($phone);
        } catch (Throwable $exception) {
            return [
                'phone' => $phone,
                'status' => 'Unavailable',
                'score' => 0,
                'total_parcel' => 0,
                'success_parcel' => 0,
                'cancel_parcel' => 0,
                'source' => 'ERROR',
                'couriers' => [],
                'error' => $exception->getMessage(),
            ];
        }
    }

    protected function resolveCheckoutGuardBlock(
        string $phone,
        ?string $clientIp,
        ?string $deviceId,
        ?string $cartSessionId = null,
        bool $forceCustomerSignals = false,
    ): ?array {
        $settings = $this->settings->getGroup('checkout_guard');

        if (! ($settings['enabled'] ?? false)) {
            return null;
        }

        $cooldownMinutes = max(1, (int) ($settings['cooldown_minutes'] ?? 180));
        $cutoff = Carbon::now()->subMinutes($cooldownMinutes);
        $matches = [];
        $normalizedDeviceId = $deviceId ? trim($deviceId) : null;
        $normalizedCartSessionId = $cartSessionId ? trim($cartSessionId) : null;
        $normalizedClientIp = $clientIp ? trim($clientIp) : null;
        $shouldMatchPhone = (($settings['block_by_phone'] ?? true) || $forceCustomerSignals) && trim($phone) !== '';

        if ($shouldMatchPhone) {
            $matches['phone'] = trim($phone);
            $matches['normalized_phone'] = $this->normalizePhoneForMatch($phone);
            $matches['phone_variants'] = $this->phoneVariantsForMatch($phone);
        }

        if ((($settings['block_by_ip'] ?? true) || $forceCustomerSignals) && $normalizedClientIp) {
            $matches['ip'] = $normalizedClientIp;
        }

        if ((($settings['block_by_device'] ?? true) || $forceCustomerSignals) && $normalizedDeviceId) {
            $matches['device'] = $normalizedDeviceId;
        }

        if ((($settings['block_by_device'] ?? true) || $forceCustomerSignals) && $normalizedCartSessionId) {
            $matches['cart_session'] = $normalizedCartSessionId;
        }

        if ($matches === []) {
            return null;
        }

        $recentOrder = Order::query()
            ->where(DB::raw('COALESCE(placed_at, completed_at, created_at)'), '>=', $cutoff)
            ->whereNotIn('status', ['cancelled', 'refunded', 'incomplete'])
            ->where(function ($query) use ($matches): void {
                if (! empty($matches['phone_variants'])) {
                    $query->orWhereIn('phone', $matches['phone_variants']);
                }

                if (isset($matches['normalized_phone'])) {
                    $query->orWhere('normalized_phone', $matches['normalized_phone']);
                }

                if (isset($matches['ip'])) {
                    $query->orWhere('client_ip', $matches['ip']);
                }

                if (isset($matches['device'])) {
                    $query->orWhere('device_id', $matches['device']);
                }

                if (isset($matches['cart_session'])) {
                    $query->orWhere('cart_session_id', $matches['cart_session']);
                }
            })
            ->orderByDesc(DB::raw('COALESCE(placed_at, completed_at, created_at)'))
            ->first();

        $recentOrderAt = $recentOrder?->placed_at ?? $recentOrder?->completed_at ?? $recentOrder?->created_at;

        if (! $recentOrder || ! $recentOrderAt) {
            return null;
        }

        $availableAt = $recentOrderAt->copy()->addMinutes($cooldownMinutes);

        if ($availableAt->isPast()) {
            return null;
        }

        $remainingSeconds = max(1, Carbon::now()->diffInSeconds($availableAt, false));
        $messageTemplate = $settings['message'] ?: 'You can place another order after {{time}}.';
        $readableTime = $this->formatCheckoutGuardDuration($remainingSeconds);
        $matchedBy = [];

        if (
            in_array($recentOrder->phone, $matches['phone_variants'] ?? [], true) ||
            (($matches['normalized_phone'] ?? null) && ($matches['normalized_phone'] ?? null) === $recentOrder->normalized_phone)
        ) {
            $matchedBy[] = 'phone';
        }

        if (($matches['ip'] ?? null) === $recentOrder->client_ip) {
            $matchedBy[] = 'ip';
        }

        if (
            ($matches['device'] ?? null) === $recentOrder->device_id ||
            (($matches['cart_session'] ?? null) && ($matches['cart_session'] ?? null) === $recentOrder->cart_session_id)
        ) {
            $matchedBy[] = 'device';
        }

        return [
            'blocked' => true,
            'message' => str_replace('{{time}}', $readableTime, $messageTemplate),
            'available_at' => $availableAt->toIso8601String(),
            'remaining_seconds' => $remainingSeconds,
            'matched_by' => $matchedBy,
        ];
    }

    protected function resolveIncompleteOrderGuardBlock(
        string $phone,
        ?string $clientIp,
        ?string $deviceId,
        ?string $cartSessionId = null,
    ): ?array {
        $settings = $this->settings->getGroup('checkout_guard');

        if (! ($settings['enabled'] ?? false)) {
            return null;
        }

        return $this->resolveCheckoutGuardBlock($phone, $clientIp, $deviceId, $cartSessionId, true);
    }

    /**
     * Return the matched signals that may be cleared with OTP. A null return
     * means the normal hard checkout guard remains in force.
     *
     * @return array<int, string>|null
     */
    protected function resolveConditionalOtpReasons(?array $checkoutGuard): ?array
    {
        if (! $checkoutGuard || ! $this->smsOtpService->isEnabled('order')) {
            return null;
        }

        $settings = $this->settings->getGroup('checkout_guard');

        if (! ($settings['suspicious_otp_enabled'] ?? false) || ! ($settings['allow_repeat_with_otp'] ?? false)) {
            return null;
        }

        $matchedBy = array_values(array_unique(array_filter(
            $checkoutGuard['matched_by'] ?? [],
            fn ($signal) => in_array($signal, ['phone', 'ip', 'device'], true),
        )));

        if ($matchedBy === []) {
            return null;
        }

        $allowedSignals = array_values(array_filter([
            ($settings['suspicious_otp_by_phone'] ?? true) ? 'phone' : null,
            ($settings['suspicious_otp_by_ip'] ?? true) ? 'ip' : null,
            ($settings['suspicious_otp_by_device'] ?? true) ? 'device' : null,
        ]));

        return array_diff($matchedBy, $allowedSignals) === [] ? $matchedBy : null;
    }

    protected function resolveLocalFraudProtectionBlock(string $phone, ?string $clientIp): ?array
    {
        $settings = $this->settings->getGroup('fraud_checker');

        if (! ($settings['local_rules_enabled'] ?? true)) {
            return null;
        }

        $normalizedPhone = $this->normalizePhoneForMatch($phone);
        $normalizedClientIp = trim((string) $clientIp);
        $blacklistedPhones = collect($settings['blacklist_phones'] ?? [])
            ->map(fn ($value) => $this->normalizePhoneForMatch((string) $value))
            ->filter()
            ->unique();
        $blacklistedIps = collect($settings['blacklist_ips'] ?? [])
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique();

        if ($normalizedPhone !== '' && $blacklistedPhones->contains($normalizedPhone)) {
            return $this->localFraudProtectionResponse(
                'This phone number cannot place an order. Please contact support.',
                ['phone'],
            );
        }

        if ($normalizedClientIp !== '' && $blacklistedIps->contains($normalizedClientIp)) {
            return $this->localFraudProtectionResponse(
                'Orders from this network are currently blocked. Please contact support.',
                ['ip'],
            );
        }

        $businessTimezone = (string) $this->settings->getSetting('general.timezone', 'Asia/Dhaka');

        try {
            $businessNow = Carbon::now($businessTimezone);
        } catch (Throwable) {
            $businessNow = Carbon::now('Asia/Dhaka');
        }

        $today = $businessNow->copy()->startOfDay()->utc();
        $nextBusinessDay = $businessNow->copy()->addDay()->startOfDay();
        $eligibleOrders = fn () => Order::query()
            ->where(DB::raw('COALESCE(placed_at, completed_at, created_at)'), '>=', $today)
            ->whereNotIn('status', ['incomplete', 'cancelled', 'refunded']);
        $maxOrdersPerPhone = max(1, (int) ($settings['max_orders_per_phone_per_day'] ?? 5));
        $maxOrdersPerIp = max(1, (int) ($settings['max_orders_per_ip_per_day'] ?? 7));

        if (
            $normalizedPhone !== '' &&
            $eligibleOrders()->where('normalized_phone', $normalizedPhone)->count() >= $maxOrdersPerPhone
        ) {
            return $this->localFraudProtectionResponse(
                'The daily order limit for this phone number has been reached.',
                ['phone'],
                $nextBusinessDay,
            );
        }

        if (
            $normalizedClientIp !== '' &&
            $eligibleOrders()->where('client_ip', $normalizedClientIp)->count() >= $maxOrdersPerIp
        ) {
            return $this->localFraudProtectionResponse(
                'The daily order limit for this network has been reached.',
                ['ip'],
                $nextBusinessDay,
            );
        }

        return null;
    }

    protected function resolveOrderSurgeProtection(bool $registerAttempt = false): ?array
    {
        $settings = $this->settings->getGroup('checkout_guard');

        if (! ($settings['surge_protection_enabled'] ?? true)) {
            return null;
        }

        $windowMinutes = max(1, (int) ($settings['surge_window_minutes'] ?? 10));
        $threshold = max(2, (int) ($settings['surge_order_threshold'] ?? 10));
        $rateLimitKey = 'checkout-surge:global';

        if ($registerAttempt) {
            RateLimiter::hit($rateLimitKey, $windowMinutes * 60);
        }

        $recentAttempts = RateLimiter::attempts($rateLimitKey);
        $recentOrders = Order::query()
            ->where('created_at', '>=', Carbon::now()->subMinutes($windowMinutes))
            ->whereNotIn('status', ['incomplete', 'cancelled', 'refunded'])
            ->count();

        if (max($recentAttempts, $recentOrders) <= $threshold) {
            return null;
        }

        $otpAvailable = ($settings['surge_action'] ?? 'otp_or_block') === 'otp_or_block'
            && $this->smsOtpService->isEnabled('order');
        $availableAt = Carbon::now()->addMinutes($windowMinutes);

        return [
            'blocked' => ! $otpAvailable,
            'message' => (string) ($settings['surge_message'] ?? 'Order verification is temporarily required because unusual checkout activity was detected.'),
            'available_at' => $availableAt->toIso8601String(),
            'remaining_seconds' => $windowMinutes * 60,
            'matched_by' => ['store_velocity'],
            'otp_available' => $otpAvailable,
        ];
    }

    protected function resolveMinimumFormTimeBlock(?string $token, bool $authenticated): ?array
    {
        $settings = $this->settings->getGroup('checkout_guard');

        if (
            ! ($settings['minimum_form_time_enabled'] ?? true) ||
            ($authenticated && ! ($settings['minimum_form_time_for_authenticated'] ?? false))
        ) {
            return null;
        }

        $message = (string) ($settings['minimum_form_time_message'] ?? 'Please take a moment to review your order before submitting.');
        $minimumSeconds = max(1, min(60, (int) ($settings['minimum_form_seconds'] ?? 3)));
        $parts = explode('.', trim((string) $token), 2);

        if (count($parts) !== 2) {
            return ['status' => 422, 'message' => $message, 'retry_after_seconds' => $minimumSeconds];
        }

        [$encodedPayload, $signature] = $parts;
        $expectedSignature = hash_hmac('sha256', $encodedPayload, (string) config('app.key'));
        $decodedPayload = base64_decode(strtr($encodedPayload, '-_', '+/'), true);

        if (! hash_equals($expectedSignature, $signature) || ! is_string($decodedPayload)) {
            return ['status' => 422, 'message' => $message, 'retry_after_seconds' => $minimumSeconds];
        }

        [$issuedAt] = array_pad(explode('|', $decodedPayload, 2), 2, null);

        if (! ctype_digit((string) $issuedAt)) {
            return ['status' => 422, 'message' => $message, 'retry_after_seconds' => $minimumSeconds];
        }

        $age = Carbon::now()->timestamp - (int) $issuedAt;

        if ($age < 0 || $age > 7200) {
            return ['status' => 422, 'message' => $message, 'retry_after_seconds' => $minimumSeconds];
        }

        if ($age < $minimumSeconds) {
            return [
                'status' => 425,
                'message' => $message,
                'retry_after_seconds' => $minimumSeconds - $age,
            ];
        }

        return null;
    }

    protected function localFraudProtectionResponse(
        string $message,
        array $matchedBy,
        ?Carbon $availableAt = null,
    ): array {
        return [
            'blocked' => true,
            'message' => $message,
            'available_at' => $availableAt?->toIso8601String(),
            'remaining_seconds' => $availableAt
                ? max(1, Carbon::now()->diffInSeconds($availableAt, false))
                : null,
            'matched_by' => $matchedBy,
        ];
    }

    protected function resolveNextCheckoutGuardState(Order $order): ?array
    {
        $settings = $this->settings->getGroup('checkout_guard');

        $orderPlacedAt = $order->placed_at ?? $order->completed_at ?? $order->created_at;

        if (! ($settings['enabled'] ?? false) || ! $orderPlacedAt) {
            return null;
        }

        $cooldownMinutes = max(1, (int) ($settings['cooldown_minutes'] ?? 180));
        $availableAt = $orderPlacedAt->copy()->addMinutes($cooldownMinutes);
        $remainingSeconds = max(1, Carbon::now()->diffInSeconds($availableAt, false));

        return [
            'blocked' => false,
            'available_at' => $availableAt->toIso8601String(),
            'remaining_seconds' => $remainingSeconds,
        ];
    }

    protected function resolveClientIp(Request $request): ?string
    {
        return ClientIp::resolve($request);
    }

    protected function formatCheckoutGuardDuration(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        if ($hours > 0) {
            return sprintf('%d hour%s %d minute%s', $hours, $hours === 1 ? '' : 's', $minutes, $minutes === 1 ? '' : 's');
        }

        return sprintf('%d minute%s', max(1, $minutes), $minutes === 1 ? '' : 's');
    }

    protected function buildGuestEmail(string $phone): string
    {
        $normalizedPhone = preg_replace('/[^0-9]/', '', $phone) ?: 'guest';

        return sprintf('%s-%s@guest.checkout', $normalizedPhone, strtolower((string) str()->random(6)));
    }

    protected function normalizeOrderSource(?string $source, ?string $utmSource, ?string $referrerUrl): string
    {
        $value = strtolower(trim((string) ($utmSource ?: $source)));

        if ($value !== '') {
            return match (true) {
                str_contains($value, 'facebook'), str_contains($value, 'fb') => 'Facebook',
                str_contains($value, 'google'), str_contains($value, 'gads'), str_contains($value, 'adwords') => 'Google',
                str_contains($value, 'instagram'), str_contains($value, 'ig') => 'Instagram',
                str_contains($value, 'whatsapp') => 'WhatsApp',
                str_contains($value, 'youtube') => 'YouTube',
                str_contains($value, 'tiktok') => 'TikTok',
                str_contains($value, 'direct') => 'Direct',
                default => str($value)->replace(['-', '_'], ' ')->title()->toString(),
            };
        }

        $host = parse_url((string) $referrerUrl, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return 'Direct';
        }

        $host = strtolower($host);

        return match (true) {
            str_contains($host, 'facebook.com'), str_contains($host, 'fb.com') => 'Facebook',
            str_contains($host, 'google.') => 'Google',
            str_contains($host, 'instagram.com') => 'Instagram',
            str_contains($host, 'whatsapp.') || str_contains($host, 'wa.me') => 'WhatsApp',
            str_contains($host, 'youtube.com') || str_contains($host, 'youtu.be') => 'YouTube',
            str_contains($host, 'tiktok.com') => 'TikTok',
            default => 'Direct',
        };
    }

    protected function resolveAuthenticatedUser(Request $request): ?User
    {
        if ($request->user() instanceof User) {
            return $request->user();
        }

        $token = $request->bearerToken();

        if (! $token) {
            return null;
        }

        try {
            $payload = $this->jwtService->decode($token);
            $user = User::find($payload->sub);

            if (! $user || $user->role !== 'customer') {
                return null;
            }

            $request->setUserResolver(fn () => $user);

            return $user;
        } catch (Throwable) {
            return null;
        }
    }

    protected function sendOrderNotification(Order $order): void
    {
        $smsSettings = $this->settings->getGroup('sms_integration');

        if (
            ! ($smsSettings['enabled'] ?? false) ||
            ! ($smsSettings['enable_order_notification_sms'] ?? true) ||
            ! $order->phone
        ) {
            return;
        }

        try {
            $message = $this->smsOtpService->renderOrderTemplate([
                'order_number' => $order->order_number,
                'customer_name' => $order->customer_name,
                'total' => number_format((float) $order->grand_total, 0),
                'phone' => $order->phone,
            ]);

            $this->smsGatewayService->sendMessage($order->phone, $message);
        } catch (Throwable) {
            // Do not block successful order placement if SMS provider is unavailable.
        }
    }

    protected function dispatchPostResponseOrderWork(Order $order): void
    {
        $orderId = (int) $order->id;

        app()->terminating(function () use ($orderId): void {
            $order = Order::query()->find($orderId);

            if (! $order) {
                return;
            }

            $this->sendOrderNotification($order);
            $this->metaConversionsApi->sendPurchase($order->loadMissing('items'));
            $this->aiOrderCallingService->triggerForOrder($order);
            $this->sendOrderToOmniBarta($order->loadMissing('items'));

            if ($order->user_id) {
                $this->customerNotificationService->sendToUser(
                    (int) $order->user_id,
                    'Order placed successfully',
                    'Your order '.($order->order_number ?: '#'.$order->id).' has been placed.',
                    'order_status',
                    [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                        'grand_total' => (string) $order->grand_total,
                        'new_status' => $order->status,
                    ],
                );
            }

            $this->runPostResponseFraudCheck($order);
        });
    }

    protected function sendOrderToOmniBarta(Order $order): void
    {
        if (! $order->placed_at || $order->status !== 'processing' || ! config('omnibarta.webhook_url')) {
            return;
        }

        $address = is_array($order->shipping_address) ? $order->shipping_address : [];
        try {
            app(OmniBartaClient::class)->sendOrder([
                'order' => [
                    'id' => (string) $order->id,
                    'number' => (string) $order->order_number,
                    'status' => 'processing',
                    'currency' => 'BDT',
                    'created_at' => $order->created_at?->toIso8601String(),
                    'updated_at' => $order->updated_at?->toIso8601String(),
                    'subtotal' => (float) $order->subtotal,
                    'discount' => (float) $order->discount_total,
                    'shipping' => (float) $order->shipping_total,
                    'tax' => 0,
                    'total' => (float) $order->grand_total,
                    'payment_method' => (string) $order->payment_method,
                    'customer_note' => $order->notes,
                ],
                'customer' => [
                    'id' => $order->user_id ? (string) $order->user_id : null,
                    'first_name' => (string) $order->customer_name,
                    'last_name' => '',
                    'email' => (string) $order->email,
                    'phone' => (string) $order->phone,
                ],
                'billing_address' => [
                    'address_1' => $address['address'] ?? '',
                    'city' => $address['city'] ?? '',
                    'country' => $address['country'] ?? 'Bangladesh',
                ],
                'shipping_address' => [
                    'address_1' => $address['address'] ?? '',
                    'city' => $address['city'] ?? '',
                    'country' => $address['country'] ?? 'Bangladesh',
                ],
                'items' => $order->items->map(fn ($item): array => [
                    'external_line_id' => (string) $item->id,
                    'product_id' => $item->product_id ? (string) $item->product_id : null,
                    'name' => (string) $item->product_name,
                    'sku' => (string) ($item->sku ?? ''),
                    'quantity' => (float) $item->quantity,
                    'subtotal' => (float) $item->line_total,
                    'total' => (float) $item->line_total,
                    'tax' => 0,
                ])->all(),
            ], 'order.created', 'shirinfashion-order-'.$order->id.'-'.$order->updated_at->timestamp);
        } catch (Throwable $exception) {
            Log::warning('OmniBarta order synchronization failed.', [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'reason' => $exception->getMessage(),
            ]);
        }
    }

    protected function dispatchPostResponseFraudCheck(Order $order): void
    {
        $orderId = (int) $order->id;

        app()->terminating(function () use ($orderId): void {
            $order = Order::query()->find($orderId);

            if (! $order) {
                return;
            }

            $this->metaConversionsApi->sendPurchase($order->loadMissing('items'));
            $this->runPostResponseFraudCheck($order);
        });
    }

    protected function runPostResponseFraudCheck(Order $order): void
    {
        if (! $order->phone || $order->fraud_check !== null) {
            return;
        }

        $order->forceFill([
            'fraud_check' => $this->resolveFraudCheck($order->phone),
        ])->save();
    }
}
