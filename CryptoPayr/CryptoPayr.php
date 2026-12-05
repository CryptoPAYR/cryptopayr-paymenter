<?php

namespace Paymenter\Extensions\Gateways\CryptoPayr;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * CryptoPayr gateway for Paymenter.
 *
 * "Pay" creates a CryptoPayr payment for the invoice's remaining amount and
 * sends the client to the hosted checkout (110+ coins). CryptoPayr calls the
 * webhook when the payment is final; the webhook checks the signature
 * (HMAC-SHA256 of the raw body with your API key), confirms the payment with
 * CryptoPayr once more and records it on the invoice (a payment that came in
 * short is recorded at the amount received, so the rest stays due). A
 * repeated webhook updates the same transaction (keyed on the CryptoPayr
 * payment id), so an invoice is never paid twice.
 */
#[ExtensionMeta(
    name: 'CryptoPayr',
    description: 'Accept Bitcoin, USDT, Ethereum and 110+ cryptocurrencies with CryptoPayr.',
    version: '1.1.0',
    author: 'CryptoPayr',
    url: 'https://cryptopayr.com/plugin/paymenter',
    icon: 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAxMDAgMTAwIiBmaWxsPSJub25lIj4KICA8ZGVmcz4KICAgIDxsaW5lYXJHcmFkaWVudCBpZD0iZyIgeDE9IjAiIHkxPSIwIiB4Mj0iMTAwIiB5Mj0iMTAwIiBncmFkaWVudFVuaXRzPSJ1c2VyU3BhY2VPblVzZSI+CiAgICAgIDxzdG9wIG9mZnNldD0iMCIgc3RvcC1jb2xvcj0iIzQzQzU2RCI+PC9zdG9wPgogICAgICA8c3RvcCBvZmZzZXQ9IjEiIHN0b3AtY29sb3I9IiMwRkFEODUiPjwvc3RvcD4KICAgIDwvbGluZWFyR3JhZGllbnQ+CiAgPC9kZWZzPgogIDxyZWN0IHdpZHRoPSIxMDAiIGhlaWdodD0iMTAwIiByeD0iMjIuNSIgZmlsbD0idXJsKCNnKSI+PC9yZWN0PgogIDxnIHRyYW5zZm9ybT0idHJhbnNsYXRlKDIwIDIwKSBzY2FsZSgwLjYpIj4KICAgIDxwYXRoIGQ9Ik0gNzAgMTggTCAzNiAxOCBBIDE3IDE3IDAgMCAwIDM2IDUyIEwgNjIgNTIiIHN0cm9rZT0iI0ZGRkZGRiIgc3Ryb2tlLXdpZHRoPSIxNCIgc3Ryb2tlLWxpbmVjYXA9InJvdW5kIiBzdHJva2UtbGluZWpvaW49InJvdW5kIj48L3BhdGg+CiAgICA8cGF0aCBkPSJNIDQyIDM1IEwgNjIgMzUgQSAxNy41IDE3LjUgMCAwIDEgNjIgNzAgTCA0MiA3MCBMIDQyIDgxIiBzdHJva2U9IiNGRkZGRkYiIHN0cm9rZS13aWR0aD0iMTQiIHN0cm9rZS1saW5lY2FwPSJyb3VuZCIgc3Ryb2tlLWxpbmVqb2luPSJyb3VuZCI+PC9wYXRoPgogIDwvZz4KPC9zdmc+',
)]
class CryptoPayr extends Gateway
{
    private const DEFAULT_API = 'https://cryptopayr.com';

    public function boot()
    {
        require __DIR__ . '/routes.php';
    }

    public function getConfig($values = [])
    {
        return [
            [
                'name' => 'api_key',
                'label' => 'API key',
                'placeholder' => 'sk_live_…',
                'type' => 'text',
                'encrypted' => true,
                'description' => 'Your live API key from the CryptoPayr dashboard (Developers → API keys). It also verifies the payment notifications.',
                'required' => true,
            ],
            [
                'name' => 'api_base',
                'label' => 'API URL',
                'placeholder' => self::DEFAULT_API,
                'type' => 'text',
                'description' => 'Leave empty unless CryptoPayr support asks you to change it.',
                'required' => false,
            ],
        ];
    }

    /**
     * Create the CryptoPayr payment and return the checkout URL (Paymenter
     * redirects the client to it).
     */
    public function pay(Invoice $invoice, $total)
    {
        $amount = number_format((float) $total, 2, '.', '');
        $currency = strtoupper((string) $invoice->currency_code);
        $payload = [
            'amount' => $amount,
            'currency' => $currency,
            'metadata' => 'paymenter:' . $invoice->id,
            'success_url' => route('invoices.show', $invoice) . '?checkPayment=true',
            'cancel_url' => route('invoices.show', $invoice),
            'webhook_url' => route('extensions.gateways.cryptopayr.webhook'),
        ];

        try {
            $response = Http::withToken((string) $this->config('api_key'))
                ->acceptJson()
                ->timeout(30)
                ->withHeaders([
                    // The same invoice, amount and currency inside one ~50 minute
                    // window reuse the same payment, so a double click or a page
                    // reload doesn't open a second one. CryptoPayr payments last
                    // an hour, so a client coming back later gets a fresh one.
                    'Idempotency-Key' => 'paymenter-' . $invoice->id . '-' . $amount . '-' . $currency . '-' . intdiv(time(), 3000),
                ])
                ->post($this->apiBase() . '/api/v1/payment/create', $payload);
        } catch (\Throwable $e) {
            Log::error('CryptoPayr: could not reach the API', ['invoice' => $invoice->id, 'error' => $e->getMessage()]);

            throw new Exception('The crypto checkout could not be started. Please try again in a moment.');
        }

        $url = (string) $response->json('data.checkout_url', '');
        if (!$response->successful() || !preg_match('#^https://#i', $url)) {
            // CryptoPayr answers {"status":"failed","error":"…"}; the key is never in it.
            Log::error('CryptoPayr: payment/create failed', [
                'invoice' => $invoice->id,
                'http' => $response->status(),
                'error' => $response->json('error'),
            ]);

            throw new Exception('The crypto checkout could not be started. Please try again or choose another payment method.');
        }

        return $url;
    }

    /**
     * Payment notification from CryptoPayr.
     */
    public function webhook(Request $request)
    {
        $raw = (string) $request->getContent();
        $key = (string) $this->config('api_key');
        $sig = (string) $request->header('X-CryptoPayr-Signature', '');

        if ($key === '' || $sig === '' || !hash_equals(hash_hmac('sha256', $raw, $key), $sig)) {
            return response('Invalid signature', 400);
        }

        $event = json_decode($raw, true);
        if (!is_array($event)) {
            return response('Invalid payload', 400);
        }

        // Only a completed payment pays an invoice; other events are acknowledged.
        if (strtoupper((string) ($event['status'] ?? '')) !== 'COMPLETED') {
            return response('OK', 200);
        }

        $tid = (string) ($event['tid'] ?? '');
        if ($tid === '' || !preg_match('/^paymenter:(\d+)$/', (string) ($event['metadata'] ?? ''), $m)) {
            // Not a payment this extension created.
            return response('OK', 200);
        }

        $invoice = Invoice::find((int) $m[1]);
        if (!$invoice) {
            Log::warning('CryptoPayr: webhook for an unknown invoice', ['invoice' => $m[1], 'tid' => $tid]);

            return response('Unknown invoice', 404);
        }

        // Ask CryptoPayr once more before money is recorded.
        try {
            $lookup = Http::acceptJson()->timeout(20)->get($this->apiBase() . '/api/v1/payment/lookup', ['tid' => $tid]);
            $payment = (array) $lookup->json('data', []);
        } catch (\Throwable $e) {
            Log::error('CryptoPayr: payment lookup failed', ['tid' => $tid, 'error' => $e->getMessage()]);

            return response('Lookup failed, retry later', 503);
        }

        if (!$lookup->successful() || ($payment['tid'] ?? '') !== $tid || strtoupper((string) ($payment['status'] ?? '')) !== 'COMPLETED') {
            Log::warning('CryptoPayr: payment not confirmed', ['tid' => $tid, 'http' => $lookup->status(), 'status' => $payment['status'] ?? null]);

            return response('Payment not confirmed', 409);
        }

        $currency = strtoupper((string) ($payment['currency'] ?? ''));
        if ($currency !== strtoupper((string) $invoice->currency_code)) {
            Log::error('CryptoPayr: currency does not match the invoice', ['tid' => $tid, 'invoice' => $invoice->id, 'paid' => $currency, 'invoice_currency' => $invoice->currency_code]);

            return response('Currency mismatch', 422);
        }

        // Paid short (within the merchant's CryptoPayr tolerance) → record what
        // arrived, so the invoice keeps the rest as remaining.
        [$amount, $underpaid, $orderAmount] = self::received($payment, $event);
        if ($orderAmount <= 0) {
            return response('Invalid amount', 422);
        }
        if ($amount <= 0) {
            Log::warning('CryptoPayr: paid short and the amount received is unknown, nothing recorded', ['tid' => $tid, 'invoice' => $invoice->id]);

            return response('Paid short, amount unknown', 422);
        }
        if ($underpaid) {
            Log::warning('CryptoPayr: paid short. Received ' . number_format($amount, 2, '.', '') . ' of ' . number_format($orderAmount, 2, '.', '') . ' ' . $currency . ' (' . $tid . '). Recorded as a part payment: the rest is still due on the invoice.', ['invoice' => $invoice->id]);
        }

        // Keyed on the CryptoPayr payment id: a repeated webhook updates the
        // same transaction instead of adding a second one.
        ExtensionHelper::addPayment($invoice->id, 'CryptoPayr', $amount, null, $tid);

        return response('OK', 200);
    }

    /**
     * What a completed payment pays: [float $record, bool $underpaid, float $orderAmount].
     *
     * A payment CryptoPayr accepted under the merchant's underpayment
     * tolerance is still COMPLETED with `amount` = the full order;
     * `amount_paid` (order currency) is what the buyer really paid and
     * `underpaid` says it was short. The lookup answer wins over the webhook
     * body; neither carrying the fields (older payments) means paid in full.
     * Never more than the order amount; paid short with no readable amount
     * gives 0, so nothing is recorded.
     */
    public static function received(array $payment, array $event = []): array
    {
        $order = round((float) ($payment['amount'] ?? 0), 2);
        $src = (array_key_exists('underpaid', $payment) || array_key_exists('amount_paid', $payment)) ? $payment : $event;

        $underpaid = isset($src['underpaid']) && filter_var($src['underpaid'], FILTER_VALIDATE_BOOLEAN);
        if (!$underpaid) {
            return [$order, false, $order];
        }

        $paid = isset($src['amount_paid']) && is_numeric($src['amount_paid']) ? round((float) $src['amount_paid'], 2) : 0.0;

        return [max(0.0, min($paid, $order)), true, $order];
    }

    /** The API host: the configured one when it is a valid https URL, CryptoPayr otherwise. */
    private function apiBase(): string
    {
        $base = rtrim(trim((string) $this->config('api_base')), '/');

        return preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $base) ? $base : self::DEFAULT_API;
    }
}
