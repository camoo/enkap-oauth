<?php

declare(strict_types=1);

/**
 * Receive Payment status with Automatic notification Url
 * CAMOO SARL: https://www.camoo.cm
 *
 * @copyright (Camoo SARL) camoo.cm
 * @license GPL-2.0-or-later
 * File: payment_receive_status_example.php
 * Created by: Camoo Sarl (e-commerce@camoo.sarl)
 * Description: ENKAP SDK
 *
 * @link http://www.camoo.cm
 */

/**
 * IMPORTANT: It is required that you store Payment order data when submitting Payment as well as the unique id
 *   returned to the response of your Order submission.
 */

// Receive STATUS Information.
// E-nkap sends a PUT request with JSON body {"status":"[txStatus]"} to /notify/{merchantReferenceId}.

use Enkap\OAuth\Enum\PaymentStatus;
use Enkap\OAuth\Lib\Helper;
use Enkap\OAuth\Lib\Json;
use Enkap\OAuth\Model\Payment;
use Enkap\OAuth\Services\PaymentService;
use Enkap\OAuth\Services\StatusService;

const BAD_REQUEST = 'HTTP/1.1 400 Bad Request';
const UNAUTHORIZED = 'HTTP/1.1 401 Unauthorized';
const METHOD_NOT_ALLOWED = 'HTTP/1.1 405 Method Not Allowed';

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'PUT') {
    header(METHOD_NOT_ALLOWED, true, 405);
    die();
}

// Verify high-entropy shared webhook secret configured in your notification URL query/header
$expectedSecret = (string)($_ENV['ENKAP_WEBHOOK_SECRET'] ?? '');
$providedSecret = (string)($_SERVER['HTTP_X_ENKAP_WEBHOOK_SECRET'] ?? ($_GET['token'] ?? ''));
if ($expectedSecret === '' || $providedSecret === '' || !hash_equals($expectedSecret, $providedSecret)) {
    header(UNAUTHORIZED, true, 401);
    die();
}

$referenceId = Helper::getOderMerchantIdFromUrl();
$rawBody = (string)file_get_contents('php://input');

if ($referenceId === '' || $rawBody === '') {
    header(BAD_REQUEST, true, 400);
    die();
}

try {
    $payload = (new Json($rawBody))->decode();
} catch (Throwable) {
    header(BAD_REQUEST, true, 400);
    die();
}

$reportedStatus = is_string($payload['status'] ?? null) ? $payload['status'] : '';
if ($reportedStatus === '' || !PaymentStatus::isValidStatus($reportedStatus)) {
    header(BAD_REQUEST, true, 400);
    die();
}

/**
 * IMPORTANT: Never trust the status reported by an incoming webhook request directly.
 * Always verify the authoritative payment status, amount, and currency server-to-server against E-nkap
 * before updating your database.
 */
$consumerKey = (string)($_ENV['ENKAP_CONSUMER_KEY'] ?? '');
$consumerSecret = (string)($_ENV['ENKAP_CONSUMER_SECRET'] ?? '');
$sandbox = filter_var($_ENV['ENKAP_SANDBOX'] ?? false, FILTER_VALIDATE_BOOLEAN);

if ($consumerKey === '' || $consumerSecret === '') {
    header('HTTP/1.1 500 Internal Server Error', true, 500);
    die();
}

try {
    $statusService = new StatusService($consumerKey, $consumerSecret, $sandbox);
    $verifiedStatus = $statusService->getByOrderMerchantId($referenceId)->getCurrent();

    $paymentService = new PaymentService($consumerKey, $consumerSecret, $sandbox);
    /** @var Payment $verifiedPayment */
    $verifiedPayment = $paymentService->getByOrderMerchantId($referenceId);
    $verifiedOrder = $verifiedPayment->getOrder();
} catch (Throwable) {
    header('HTTP/1.1 502 Bad Gateway', true, 502);
    die();
}

if ($verifiedStatus === PaymentStatus::UNKNOWN_STATUS || $verifiedOrder === null) {
    header(BAD_REQUEST, true, 400);
    die();
}

$terminalStatuses = [
    PaymentStatus::CONFIRMED_STATUS->value,
    PaymentStatus::REFUNDED_STATUS->value,
    PaymentStatus::CANCELED_STATUS->value,
    PaymentStatus::FAILED_STATUS->value,
    PaymentStatus::EXPIRED_STATUS->value,
];

/* Cross-check verified status, amount, and currency with stored payment order inside a transaction */
/** @var PDO $pdo */
$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare(
        'SELECT `id`, `status`, `total_amount`, `currency` FROM `enkap_payments` WHERE `merchant_reference_id` = ? FOR UPDATE'
    );
    $stmt->execute([$referenceId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row === false) {
        $pdo->rollBack();
        header(BAD_REQUEST, true, 400);
        die();
    }

    // Verify amount and currency match the stored order before accepting any status update
    $expectedAmount = (float)$row['total_amount'];
    $expectedCurrency = strtoupper((string)$row['currency']);
    $actualAmount = (float)$verifiedOrder->getTotalAmount();
    $actualCurrency = strtoupper((string)$verifiedOrder->getCurrency());

    if (abs($expectedAmount - $actualAmount) > 0.01 || $expectedCurrency !== $actualCurrency) {
        $pdo->rollBack();
        header(BAD_REQUEST, true, 400);
        die();
    }

    // Idempotency guard: do not overwrite terminal payment statuses
    if (in_array((string)$row['status'], $terminalStatuses, true)) {
        $pdo->commit();
        header('HTTP/1.1 200 OK', true, 200);
        die();
    }

    $update = $pdo->prepare('UPDATE `enkap_payments` SET `status` = ?, `status_date` = NOW() WHERE `id` = ?');
    if (!$update->execute([$verifiedStatus->value, $row['id']])) {
        $pdo->rollBack();
        header(BAD_REQUEST, true, 400);
        die();
    }

    $pdo->commit();
    header('HTTP/1.1 200 OK', true, 200);
} catch (Throwable) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    header('HTTP/1.1 500 Internal Server Error', true, 500);
}
die();
