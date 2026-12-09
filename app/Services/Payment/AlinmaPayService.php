<?php

namespace App\Services\Payment;

use App\Models\DyPaymentLink;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * AlinmaPay Payment Gateway — Hosted Payment Page integration (AlinmaPay API Specification v3.7).
 *
 * Mirrors ClickPayService's "dy" pattern (dyCreateInvoice/queryPayment) as closely as the two gateways'
 * actual protocols allow: a DyPaymentLink row (payment_method='alinmapay') is the one local record of each
 * attempt, created here with the gateway's own paymentId/transactionId, then completed — same place, same
 * code — via DyPaymentLinkTransitions::complete(), exactly like ClickPay/Tabby/Tamara already do.
 *
 * Unlike ClickPay (a separate browser "return" redirect and a separate server "callback" webhook),
 * AlinmaPay has exactly one mechanism: the receiptUrl passed in additionalDetails.userData, which receives
 * the final, AES-encrypted response once (Section 7) — handled by AlinmaPayController::receipt().
 */
class AlinmaPayService
{
    protected string $baseUrl;
    protected string $terminalId;
    protected string $password;
    protected string $merchantKey;
    protected string $publicUrl;
    protected string $merchantIp;
    public function __construct()
    {
        $this->baseUrl     = rtrim((string) config('services.alinmapay.base_url', ''), '/');
        $this->terminalId  = (string) config('services.alinmapay.terminal_id', '');
        $this->password    = (string) config('services.alinmapay.password', '');
        $this->merchantKey = (string) config('services.alinmapay.merchant_key', '');
        $this->publicUrl   = rtrim((string) config('services.alinmapay.public_url', config('app.url')), '/');
        $this->merchantIp = Http::timeout(5)->get('https://api.ipify.org')->body();
        $this->merchantIp = trim($this->merchantIp);
    }

    /**
     * Builds an absolute callback/receipt URL using $this->publicUrl as the domain instead of route()'s
     * default host — same approach as ClickPayService::publicRoute().
     */
    protected function publicRoute(string $name, array $params = []): string
    {
        $path = route($name, $params, false);

        return $this->publicUrl . $path;
    }

    /**
     * Request signature (Section 6) — sha256(trackId|terminalId|password|merchantKey|amount|currency).
     * trackId is the merchant's own order.orderId (the spec's sample request uses a "_Track"-suffixed
     * value for it, but every actual request field in the spec is keyed by order.orderId, not a separate
     * "trackId" field — so this takes the same value that goes into the request's order.orderId).
     */
    public function signRequest(string $trackId, string $amount, string $currency): string
    {
        $pipeSeparated = implode('|', [$trackId, $this->terminalId, $this->password, $this->merchantKey, $amount, $currency]);

        return hash('sha256', $pipeSeparated);
    }

    /**
     * Response signature (Section 6) — sha256(paymentId|merchantKey|responseCode|amount). Used to validate
     * a response that itself carries a plaintext "signature" field (e.g. the Void/Inquiry/B2B samples) —
     * not the encrypted receipt response, which AlinmaPay doesn't sign this same way (see decryptResponse()).
     */
    public function signResponse(string $paymentId, string $responseCode, string $amount): string
    {
        $pipeSeparated = implode('|', [$paymentId, $this->merchantKey, $responseCode, $amount]);

        return hash('sha256', $pipeSeparated);
    }

    /**
     * Decrypts the receiptUrl's "data" parameter (Section 7): base64-decode, then AES-ECB-decrypt with the
     * merchant key's raw bytes (the key is given as a hex string) as the AES key — exactly what the spec's
     * Java sample does (Cipher.getInstance("AES") with no mode/padding specified defaults, in Java's SunJCE
     * provider, to AES/ECB/PKCS5Padding; PHP's OPENSSL_RAW_DATA + openssl_decrypt's automatic PKCS7-padding
     * removal is the equivalent here — PKCS5 and PKCS7 padding are identical for AES's 16-byte block size).
     * The AES variant (128/192/256) is picked from the actual decoded key length, not assumed, since a hex
     * merchant key can be any of the three.
     *
     * @throws \RuntimeException if the merchant key is misconfigured, the payload isn't valid base64, or
     *   decryption/padding fails (a wrong key produces garbage padding, which openssl_decrypt reports as
     *   failure rather than silently returning corrupted plaintext).
     */
    public function decryptResponse(string $encryptedData): string
    {
        $keyBytes = $this->hexToBytes($this->merchantKey);

        $cipher = match (strlen($keyBytes)) {
            16 => 'AES-128-ECB',
            24 => 'AES-192-ECB',
            32 => 'AES-256-ECB',
            default => throw new \RuntimeException(
                'ALINMAPAY_MERCHANT_KEY must decode to 16, 24, or 32 bytes (got ' . strlen($keyBytes) . '); check it is the exact hex string AlinmaPay issued.'
            ),
        };

        $decoded = base64_decode($encryptedData, true);

        if ($decoded === false) {
            throw new \RuntimeException('AlinmaPay receipt "data" parameter is not valid base64.');
        }

        $plaintext = openssl_decrypt($decoded, $cipher, $keyBytes, OPENSSL_RAW_DATA);

        if ($plaintext === false) {
            throw new \RuntimeException('Failed to decrypt AlinmaPay receipt response — wrong merchant key, or the payload was tampered with.');
        }

        return $plaintext;
    }

    /**
     * Hex string ("A1B2...") to its raw bytes — PHP's own equivalent of the spec's Java
     * hexStringToByteArray(), used both here and wherever the merchant key is needed as raw AES key bytes.
     */
    private function hexToBytes(string $hex): string
    {
        if ($hex === '' || ! ctype_xdigit($hex) || strlen($hex) % 2 !== 0) {
            throw new \RuntimeException('ALINMAPAY_MERCHANT_KEY is not configured as a valid hex string.');
        }

        return hex2bin($hex);
    }

    /**
     * Leg 1 (Section 4.1): POSTs to {{domain}}/{{pg.context.path}}/v2/payments/pay-request, creating a
     * DyPaymentLink row (payment_method='alinmapay') the same moment AlinmaPay hands back a paymentId —
     * mirroring ClickPayService::dyCreateInvoice()'s own "create the local row right after the gateway
     * accepts the request" sequencing. Returns the hosted payment page URL (Leg 2's target) for the caller
     * to redirect the customer to.
     *
     * $data: book_id, phone, name, email, street1, city, state, zip (all optional — see the per-field
     * fallbacks below, matching ClickPayService::dyCreateInvoice()'s own style).
     *
     * @return array{success: bool, redirect_url?: string, payment_id?: string, transaction_id?: string, message?: string, response?: mixed}
     */
    public function createPayment(array $data, float $amount, string $orderId, array $items = []): array
    {
        $amountStr = number_format($amount, 2, '.', '');
        $currency  = 'SAR';
        $signature = $this->signRequest($orderId, $amountStr, $currency);

        $receiptUrl = $this->publicRoute('alinmapay.receipt');

        $payload = [
            'terminalId'  => $this->terminalId,
            'password'    => $this->password,
            'signature'   => $signature,
            'paymentType' => self::PAYMENT_TYPE_LINK,
            'amount'      => $amountStr,
            'currency'    => $currency,
            'order'       => [
                'orderId'     => $orderId,
                'description' => $data['description'] ?? 'Purchase',
            ],
            'customer' => $this->linkCustomer(
                $data['name'] ?? null,
                $data['email'] ?? null,
                $data['phone'] ?? null,
                $data['city'] ?? null,
                $data['zip'] ?? null
            ),
            'paymentLink' => $this->paymentLinkBlock(),
            // Not in AlinmaPay's sample, but documented (optional): the only way AlinmaPay knows where to
            // post the payment result — AlinmaPayController::receipt() depends on it.
            'additionalDetails' => [
                'userData' => json_encode(['receiptUrl' => $receiptUrl], JSON_UNESCAPED_SLASHES),
            ],
        ];

        try {
            $response = Http::post("{$this->baseUrl}/v2/payments/pay-request", $payload);
            $json = $response->json();

            $paymentId = $this->extractPaymentId($json);

            $linkUrl = $this->extractLinkUrl($json);

            if ($response->successful() && ! empty($json['transactionId']) && $paymentId !== null && $linkUrl !== null) {
                $link = DyPaymentLink::create([
                    'payment_method'   => 'alinmapay',
                    'payment_reference_id' => $json['transactionId'],
                    'payment_id'       => $paymentId,
                    'dy_reference_id'  => $orderId,
                    'checkout_url'     => $linkUrl,
                    'status'           => 'created',
                    'amount'           => $amount,
                    'phone'            => $data['phone'] ?? null,
                    'customer_account' => $data['custAccount'] ?? null,
                    'book_id'          => $data['book_id'] ?? null,
                ]);

                if (! empty($items)) {
                    $link->lines()->createMany($items);
                }

                return [
                    'success'         => true,
                    'redirect_url'    => $link->checkout_url,
                    'payment_id'      => $paymentId,
                    'transaction_id'  => $json['transactionId'],
                    'response'        => $json,
                ];
            }


            return [
                'success'  => false,
                'message'  => $json['responseDescription'] ?? 'Payment initiation failed',
                'response' => $json,
            ];
        } catch (\Throwable $e) {

            return [
                'success' => false,
                'message' => 'Exception: ' . $e->getMessage(),
            ];
        }
    }

    /** paymentType for "Payment Link Creation" (AlinmaPay API spec, Section 5.7). */
    public const PAYMENT_TYPE_LINK = '15';

    /** How long a link is meant to stay open after it is sent. */
    public const LINK_VALID_MINUTES = 3;

    /**
     * The paymentLink block (Section 5.7). expiryDate is the date 3 minutes from now in Riyadh time.
     *
     * AlinmaPay only accepts a DATE here ("YYYYMMDD" — no hours/minutes), so the gateway itself cannot
     * expire a link after 3 minutes: the link stays payable for the rest of that calendar day (or the next
     * one, when sent within 3 minutes of midnight).
     */
    private function paymentLinkBlock(): array
    {
        return [
            'purpose'             => 'shopping',
            'expiryDate'          => now('Asia/Riyadh')->addMinutes(self::LINK_VALID_MINUTES)->format('Ymd'),
            'allowPartialPayment' => 'N',
            'linkType'            => 'A',
            'language'            => 'en',
        ];
    }

    /**
     * customer block for a payment link. cardHolderName and mobileNumber are Mandatory per the spec's field
     * table (even though its sample omits mobileNumber), so the phone is sent whenever it is known.
     */
    private function linkCustomer(?string $name, ?string $email, ?string $phone, ?string $city = null, ?string $zip = null): array
    {
        $customer = [
            'cardHolderName'           => $name ?: 'Naqi Customer',
            'customerEmail'            => $email ?: 'customer@naqi.sa',
            'billingAddressCity'       => $city ?: 'Riyadh',
            'billingAddressPostalCode' => $zip ?: '00000',
            'billingAddressCountry'    => 'SA',
        ];

        $mobile = $phone ? preg_replace('/\D+/', '', $phone) : '';

        if ($mobile !== '') {
            // Field limit is 12 characters: 9665XXXXXXXX fits exactly.
            $customer['mobileNumber'] = substr($mobile, -12);
        }

        return $customer;
    }

    /** A payment link's URL is returned ready-made in paymentLink.linkUrl (Section 5.7 sample response). */
    private function extractLinkUrl(?array $json): ?string
    {
        $url = $json['paymentLink']['linkUrl'] ?? $json['paymentLink']['LinkUrl'] ?? null;

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * AlinmaPay's own pay-request response doesn't carry a distinct "paymentId" field by that name (Section
     * 4.1's sample response has only paymentLink.linkUrl, which is the un-filled template
     * ".../direct.htm?paymentId=" — the actual id is appended server-side when the merchant is redirected,
     * per Leg 2's instructions). transactionId (the gateway's own unique id for this attempt) is used as
     * the paymentId in that case, since it is the only identifier AlinmaPay's create response actually
     * provides; if a future AlinmaPay response ever includes a distinct paymentId value, that takes
     * precedence here.
     */
    private function extractPaymentId(?array $json): ?string
    {
        if ($json === null) {
            return null;
        }

        if (! empty($json['paymentId'])) {
            return (string) $json['paymentId'];
        }

        $linkUrl = $json['paymentLink']['linkUrl'] ?? null;

        if (is_string($linkUrl) && preg_match('/paymentId=([^&]+)/', $linkUrl, $m) && $m[1] !== '') {
            return $m[1];
        }

        return ! empty($json['transactionId']) ? (string) $json['transactionId'] : null;
    }

    /**
     * The DirectAppointmentPayment ("send payment links") flow — mirrors
     * ClickPayService::createInvoiceNew() exactly: takes the already-created $payment row (reference_id
     * already set by the caller) and amount/phone/sales_order_id, initiates the AlinmaPay purchase, and
     * returns a redirect_url for NewDirectIntegrationController::sendPaymentLinks() to SMS to the customer
     * (via TaqnyatSmsService::sendPaymentLink(), the same way every other payment type in that dispatch
     * does) — no DyPaymentLink row here at all, unlike createPayment()/dyCreateInvoice()'s equivalent,
     * since this flow's one local record is the $payment row itself.
     *
     * order.orderId is a freshly generated value every single call, deliberately never $payment->reference_id
     * itself — confirmed in production that AlinmaPay rejects a pay-request outright ("A transaction is
     * already in progress") when order.orderId repeats an earlier, still-open attempt's value, which
     * reference_id would if reused across retries/resends of the same local row. Mirrors
     * ClickPayService::createInvoiceNew()'s own 'cart_id' => 'ORDER-' . Str::uuid() — a fresh id per call,
     * regardless of how many times this method runs for the same $payment. The generated value is saved to
     * $payment->gateway_order_id so AlinmaPayPaymentSyncService::syncPayment() can query AlinmaPay with the
     * exact same id its own records are keyed by; reference_id itself stays untouched, since the callback
     * and the duplicate-payment check both key off that one, stable value instead.
     *
     * @return array{success: bool, redirect_url?: string, payment_id?: string, message?: string, response?: mixed}
     */
    public function createInvoiceNew($payment, float $price, string $phone, $salesOrderId): array
    {
        $amountStr = number_format($price, 2, '.', '');
        $currency  = 'SAR';
        $orderId   = (string) $payment->reference_id . '-' . Str::upper(Str::random(10));

        $payment->gateway_order_id = $orderId;
        $payment->save();

        $payload = [
            'terminalId'  => $this->terminalId,
            'password'    => $this->password,
            'signature'   => $this->signRequest($orderId, $amountStr, $currency),
            'paymentType' => self::PAYMENT_TYPE_LINK,
            'amount'      => $amountStr,
            'currency'    => $currency,
            'order'       => [
                'orderId'     => $orderId,
                'description' => "Appointment #{$salesOrderId}",
            ],
            'customer'    => $this->linkCustomer(null, null, $phone),
            'paymentLink' => $this->paymentLinkBlock(),
            // Not in AlinmaPay's sample, but documented (optional): the only way AlinmaPay knows where to
            // post the payment result — newHandleCallback() depends on it.
            'additionalDetails' => [
                'userData' => json_encode([
                    'receiptUrl' => $this->publicRoute('new.alinmapay.callback', [
                        'reference_id' => $payment->reference_id,
                        'book_id'      => $payment->book_id,
                    ]),
                ], JSON_UNESCAPED_SLASHES),
            ],
        ];

        try {
            $response = Http::post("{$this->baseUrl}/v2/payments/pay-request", $payload);
            $json = $response->json();

            $paymentId = $this->extractPaymentId($json);

            $checkoutUrl = $this->extractLinkUrl($json);

            if ($response->successful() && ! empty($json['transactionId']) && $paymentId !== null && $checkoutUrl !== null) {

                return [
                    'success'      => true,
                    'redirect_url' => $checkoutUrl,
                    'payment_id'   => $paymentId,
                    'response'     => $json,
                ];
            }

            return [
                'success'  => false,
                'message'  => $json['responseDescription'] ?? 'Payment initiation failed',
                'response' => $json,
            ];
        } catch (\Throwable $e) {

            return [
                'success' => false,
                'message' => 'Exception: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Server-side verification independent of the receipt callback (Section 5.2, paymentType "10") —
     * queries AlinmaPay directly for a transaction's real, current status. Used the same way
     * ClickPayService::queryPayment() is: a plain query method, with all status-interpreting/DB-updating
     * logic left to the caller.
     *
     * $referenceId must be AlinmaPay's OWN original transaction id (what this method's own earlier version
     * stored as $payment->payment_id — see createInvoiceNew()/extractPaymentId()) — confirmed in production
     * as "Invalid tran message id" when this was instead given our own order.orderId (gateway_order_id):
     * the spec's own field table for referenceId says plainly "Original transaction Id to be pass as
     * reference Id" (Section 5.1, shared by Inquiry/Void/Capture/Refund alike), and its Inquiry sample
     * request's own referenceId value ("2411016209313643227") is in exactly that same long-numeric shape as
     * a transactionId/paymentId, not an orderId. $orderId (gateway_order_id/reference_id, whichever this
     * transaction was actually created with) is still what the signature and order.orderId are built from —
     * that part was already correct and stays unchanged.
     */
    public function inquiry(string $referenceId, string $orderId, float $amount): array
    {
        $amountStr = number_format($amount, 2, '.', '');
        $currency  = 'SAR';
        $payload = [
            'referenceId' => $referenceId,
            'terminalId'  => $this->terminalId,
            'password'    => $this->password,
            'signature'   => $this->signRequest($orderId, $amountStr, $currency),
            'paymentType' => '10',
            'amount'      => $amountStr,
            'currency'    => $currency,
            'order'       => ['orderId' => $orderId],
            'merchantIp' => $this->merchantIp,
            'customer' => [
                'billingAddressStreet'     => 'N/A',
                'billingAddressCity'       => 'Riyadh',
                'billingAddressState'      => 'Riyadh',
                'billingAddressPostalCode' => '00000',
                'billingAddressCountry'    => 'SA',
            ],

        ];
        $response = Http::post("{$this->baseUrl}/v2/payments/pay-request", $payload);

        if (! $response->successful()) {
            throw new \RuntimeException('AlinmaPay inquiry failed. HTTP ' . $response->status() . ': ' . $response->body());
        }

        return $response->json();
    }
}
