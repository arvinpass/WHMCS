<?php
/**
 * ArvinPass Payment Gateway for WHMCS
 * Sends USD amount with currency=ALL to ArvinPass.
 * Customer chooses coin/network on ArvinPass payment page.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Meta Data
 */
function arvinpass_MetaData()
{
    return [
        'DisplayName' => 'ArvinPass (Crypto via ArvinPass)',
        'APIVersion'  => '1.1', // WHMCS API Version
    ];
}

/**
 * Config Options
 */
function arvinpass_Config()
{
    return [
        'FriendlyName' => [
            'Type'  => 'System',
            'Value' => 'ArvinPass (Crypto Gateway)',
        ],
        'apiKey' => [
            'FriendlyName' => 'API Key',
            'Type'         => 'text',
            'Size'         => '80',
            'Description'  => 'Your ArvinPass API key (Settings → API Keys).',
        ],
        'webhookSecret' => [
            'FriendlyName' => 'Webhook Secret',
            'Type'         => 'text',
            'Size'         => '80',
            'Description'  => 'Secret used to verify webhooks (HMAC-SHA256).',
        ],
        'forceUSD' => [
            'FriendlyName' => 'Require USD Invoices',
            'Type'         => 'yesno',
            'Description'  => 'If enabled, gateway is only available when invoice currency is USD.',
            'Default'      => 'on',
        ],
        'debug' => [
            'FriendlyName' => 'Debug Log',
            'Type'         => 'yesno',
            'Description'  => 'Log requests/responses to WHMCS Gateway Log.',
        ],
    ];
}

/**
 * Payment Link
 *
 * Called when viewing the invoice to generate "Pay Now" button / redirect.
 */
function arvinpass_Link(array $params)
{
    // Required config
    $apiKey        = trim($params['apiKey'] ?? '');
    $webhookSecret = trim($params['webhookSecret'] ?? '');
    $debug         = ($params['debug'] ?? '') === 'on';
    $forceUSD      = ($params['forceUSD'] ?? '') === 'on';

    $invoiceId     = (int) $params['invoiceid'];
    $amount        = (float) $params['amount'];        // Invoice amount (in invoice currency)
    $currencyCode  = $params['currency'];              // Invoice currency code (e.g. USD)
    $systemUrl     = rtrim($params['systemurl'], '/');
    $returnUrl     = $params['returnurl'];

    $moduleName    = $params['paymentmethod'];         // 'arvinpass'

    // Hard guard: require config
    if ($apiKey === '') {
        return '<div class="alert alert-danger">ArvinPass gateway is not configured. Missing API Key.</div>';
    }

    // Currency policy:
    if ($forceUSD && strtoupper($currencyCode) !== 'USD') {
        return '<div class="alert alert-warning">This payment method is only available for USD invoices.</div>';
    }

    // Amount in USD
    $amountUsd = number_format($amount, 2, '.', '');
    if ($amountUsd <= 0) {
        return '<div class="alert alert-warning">Invalid invoice amount for ArvinPass.</div>';
    }

    // Build create payment request
    $endpoint = 'https://api.arvinpass.com/v1/payments';

    $body = [
        'amount'       => (string) $amountUsd,
        'currency'     => 'ALL', // User selects crypto on ArvinPass page
        'order_id'     => (string) $invoiceId,
        'callback_url' => $systemUrl . '/modules/gateways/callback/arvinpass.php',
        'return_url'   => $returnUrl,
        'txn_desc'     => 'WHMCS Invoice #' . $invoiceId,
    ];

    $payload = json_encode($body);

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST           => 1,
        CURLOPT_RETURNTRANSFER => 1,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_TIMEOUT        => 30,
    ]);

    $response  = curl_exec($ch);
    $curlErrNo = curl_errno($ch);
    $curlError = curl_error($ch);
    $status    = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $result = [
        'request'  => $body,
        'response' => $response,
        'httpcode' => $status,
        'curlErr'  => $curlError,
    ];

    if ($debug) {
        logTransaction($moduleName, $result, 'Create Payment (ArvinPass)');
    }

    if ($curlErrNo !== 0 || $response === false) {
        return '<div class="alert alert-danger">Error connecting to ArvinPass. Please try again later.</div>';
    }

    $json = json_decode($response, true);

    if (
        $status >= 200 && $status < 300 &&
        isset($json['success']) && $json['success'] &&
        isset($json['data']['payment_url'])
    ) {
        $paymentUrl = $json['data']['payment_url'];

        // Simple button (WHMCS style)
        $html = '<form method="get" action="' . htmlspecialchars($paymentUrl, ENT_QUOTES, 'UTF-8') . '">';
        $html .= '<input type="submit" value="Pay with ArvinPass" class="btn btn-primary" />';
        $html .= '</form>';

        return $html;
    }

    $errorMsg = $json['message'] ?? 'Unknown error from ArvinPass';
    return '<div class="alert alert-danger">ArvinPass error: ' . htmlspecialchars($errorMsg) . '</div>';
}
