<?php
/**
 * ArvinPass Webhook Callback for WHMCS
 */

use WHMCS\Database\Capsule;

require __DIR__ . '/../../../init.php';
require __DIR__ . '/../../../includes/gatewayfunctions.php';
require __DIR__ . '/../../../includes/invoicefunctions.php';

$gatewayModuleName = 'arvinpass';
$gatewayParams = getGatewayVariables($gatewayModuleName);

if (!$gatewayParams['type']) {
    // Gateway not active
    http_response_code(400);
    echo 'Module not active';
    exit;
}

$webhookSecret = trim($gatewayParams['webhookSecret'] ?? '');
$debug         = ($gatewayParams['debug'] ?? '') === 'on';

// Read raw payload
$payload = file_get_contents('php://input');
$headers = array_change_key_case(getallheaders(), CASE_LOWER);

$incomingSig = $headers['x-arvinpass-signature'] ?? '';

// Verify signature if secret is set
if ($webhookSecret !== '') {
    $calc = hash_hmac('sha256', $payload, $webhookSecret);
    $valid = hash_equals($calc, $incomingSig);

    if (!$valid) {
        if ($debug) {
            logTransaction($gatewayModuleName, [
                'payload'   => $payload,
                'signature' => $incomingSig,
                'expected'  => $calc,
            ], 'Invalid Signature');
        }
        http_response_code(401);
        echo 'Invalid signature';
        exit;
    }
}

$data = json_decode($payload, true);
if (!is_array($data)) {
    http_response_code(400);
    echo 'Invalid JSON';
    exit;
}

// Expecting webhook per docs:
$event     = $data['event']     ?? '';
$status    = $data['status']    ?? '';
$invoiceId = (int)($data['order_id'] ?? 0);
$paymentId = $data['payment_id'] ?? '';
$txid      = $data['txid']      ?? $paymentId;
$amount    = isset($data['amount']) ? (float)$data['amount'] : 0.0;

if ($invoiceId <= 0) {
    http_response_code(400);
    echo 'Missing order_id';
    exit;
}

// Validate invoice exists
$invoiceId = checkCbInvoiceID($invoiceId, $gatewayModuleName);

if ($status === 'confirmed' || $event === 'payment.confirmed') {
    // Prevent duplicate application
    if ($txid) {
        checkCbTransID($txid);
    } else {
        // fallback: use payment_id if txid missing
        $txid = $paymentId ?: ('arvinpass_' . time());
        checkCbTransID($txid);
    }

    if ($amount <= 0) {
        $amount = Capsule::table('tblinvoices')->where('id', $invoiceId)->value('total');
    }

    // Apply payment
    addInvoicePayment(
        $invoiceId,
        $txid,
        $amount,
        0.0,
        $gatewayModuleName
    );

    logTransaction($gatewayModuleName, $data, 'Payment Confirmed');
    http_response_code(200);
    echo 'OK';
    exit;
}

// Handle other statuses for logging
if ($status === 'failed' || $event === 'payment.failed') {
    logTransaction($gatewayModuleName, $data, 'Payment Failed');
    http_response_code(200);
    echo 'OK';
    exit;
}

if ($status === 'expired') {
    logTransaction($gatewayModuleName, $data, 'Payment Expired');
    http_response_code(200);
    echo 'OK';
    exit;
}

// Any other event: log and ack
logTransaction($gatewayModuleName, $data, 'Webhook Received');
http_response_code(200);
echo 'OK';
exit;
