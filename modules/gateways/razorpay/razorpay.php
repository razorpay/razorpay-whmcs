<?php
/**
 * WHMCS Razorpay Payment Callback File
 *
 * Verifying that the payment gateway module is active,
 * Validating an Invoice ID, Checking for the existence of a Transaction ID,
 * Logging the Transaction for debugging and Adding Payment to an Invoice.
 */

// Require libraries needed for gateway module functions.
require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/razorpay-sdk/Razorpay.php';
require_once __DIR__ . '/rzpordermapping.php';
require_once __DIR__ . '/rzppaymentlock.php';

use Razorpay\Api\Api;
use Razorpay\Api\Errors;

// Detect module name from filename.
$gatewayModuleName = 'razorpay';

// Fetch gateway configuration parameters.
$gatewayParams = getGatewayVariables($gatewayModuleName);

// Die if module is not active.
if (!$gatewayParams['type'])
{
    die("Module Not Activated");
}

// An empty key secret would make HMAC signatures forgeable, so never verify with one.
if ((empty($gatewayParams['keyId']) === true) or
    (empty($gatewayParams['keySecret']) === true))
{
    logTransaction($gatewayParams['name'], "Razorpay Key Id / Key Secret is not configured", "Configuration Error");
    die("Gateway Not Configured");
}

// Retrieve data returned in payment gateway callback
$merchant_order_id   = (isset($_POST['merchant_order_id']) === true) ? $_POST['merchant_order_id'] : ($_GET['merchant_order_id'] ?? null);
$razorpay_payment_id = $_POST[RAZORPAY_PAYMENT_ID] ?? null;
$razorpay_signature  = $_POST[RAZORPAY_SIGNATURE] ?? null;

if ((is_string($merchant_order_id) === false) or
    (ctype_digit($merchant_order_id) === false))
{
    header('HTTP/1.1 400 Bad Request', true, 400);
    die("Invalid Request");
}

$invoiceUrl = $gatewayParams['systemurl'] . "/viewinvoice.php?id=" . (int) $merchant_order_id;

if ((is_string($razorpay_payment_id) === false) or
    (preg_match('/^pay_[a-zA-Z0-9]+$/', $razorpay_payment_id) !== 1) or
    (is_string($razorpay_signature) === false) or
    ($razorpay_signature === ''))
{
    redirectToInvoice($invoiceUrl);
}

// Verify the signature before touching the invoice, so unauthenticated requests
// learn nothing about which invoices exist or are paid.
try
{
    $razorpayOrderId = verifySignature((int) $merchant_order_id, $razorpay_payment_id, $razorpay_signature, $gatewayParams);
}
catch (Errors\SignatureVerificationError $e)
{
    $error = 'WHMCS_ERROR: Payment to Razorpay Failed. ' . $e->getMessage();

    # Unsuccessful
    # Save to Gateway Log: name, data array, status
    logTransaction($gatewayParams["name"], $_POST, "Unsuccessful-" . $error . ". Please check razorpay dashboard for Payment id: " . $razorpay_payment_id);

    redirectToInvoice($invoiceUrl);
}

// Validate Callback Invoice ID.
$merchant_order_id = checkCbInvoiceID($merchant_order_id, $gatewayParams['name']);

// Fast path: an already-paid invoice needs no Razorpay API call or lock.
// Not race-safe on its own; the same check under the payment lock below is authoritative.
if (isInvoicePaid($merchant_order_id) === true)
{
    // A replay of the payment that paid it is expected; only log a different payment.
    if (RZPPaymentLock::isRecorded($razorpay_payment_id) === false)
    {
        logTransaction($gatewayParams["name"], $_POST, "Invoice already paid - payment not recorded. Please check razorpay dashboard for Payment id: " . $razorpay_payment_id);
    }

    redirectToInvoice($invoiceUrl);
}

// Credit what Razorpay actually holds for this payment, not the invoice total.
// Fetched before taking the payment lock, so a slow Razorpay API call never holds it.
$payment = fetchPaymentWithRetry($gatewayParams, $razorpay_payment_id);

if ($payment === null)
{
    logTransaction($gatewayParams["name"], $razorpay_payment_id, "Unsuccessful - Could not fetch payment from Razorpay. Payment NOT recorded: the order.paid webhook will record it if enabled, otherwise add it manually. Payment id: " . $razorpay_payment_id);
    redirectToInvoice($invoiceUrl);
}

if (($payment['order_id'] !== $razorpayOrderId) or
    (in_array($payment['status'], array('authorized', 'captured'), true) === false))
{
    $log = array(
        'razorpay_payment_id' => $razorpay_payment_id,
        'payment_order_id'    => $payment['order_id'],
        'expected_order_id'   => $razorpayOrderId,
        'payment_status'      => $payment['status'],
    );
    logTransaction($gatewayParams["name"], $log, "Unsuccessful - Payment does not match order or is not authorized/captured");
    redirectToInvoice($invoiceUrl);
}

$amountPaid = round(((int) $payment['amount']) / 100, 2);

// When "Convert To For Processing" is set, the Razorpay order is in the gateway
// currency; convert back to the client's (invoice) currency before crediting.
// Both convertto and tblclients.currency are currency ids.
if (empty($gatewayParams['convertto']) === false)
{
    $invoiceOwner = mysql_fetch_assoc(select_query('tblinvoices', 'userid', array("id" => $merchant_order_id)));
    $client       = mysql_fetch_assoc(select_query('tblclients', 'currency', array("id" => $invoiceOwner['userid'])));

    if ((int) $client['currency'] !== (int) $gatewayParams['convertto'])
    {
        $amountPaid = convertCurrency($amountPaid, $gatewayParams['convertto'], $client['currency']);
    }
}

// Serialise concurrent callbacks/webhooks for this payment; the checks below and
// addInvoicePayment() must run as one unit or a replayed callback credits twice.
if (RZPPaymentLock::acquire($razorpay_payment_id) === false)
{
    logTransaction($gatewayParams["name"], $razorpay_payment_id, "Unsuccessful - Could not acquire payment lock");
    redirectToInvoice($invoiceUrl);
}

if (RZPPaymentLock::isRecorded($razorpay_payment_id) === true)
{
    redirectToInvoice($invoiceUrl);
}

if (isInvoicePaid($merchant_order_id) === true)
{
    logTransaction($gatewayParams["name"], $_POST, "Invoice already paid - payment not recorded. Please check razorpay dashboard for Payment id: " . $razorpay_payment_id);
    redirectToInvoice($invoiceUrl);
}

# Successful
# Apply Payment to Invoice: invoiceid, transactionid, amount paid, fees, modulename
addInvoicePayment($merchant_order_id, $razorpay_payment_id, $amountPaid, 0, $gatewayParams["name"]);

logTransaction($gatewayParams["name"], $_POST, "Successful"); # Save to Gateway Log: name, data array, status

redirectToInvoice($invoiceUrl);

/**
 * @codeCoverageIgnore
 */
function redirectToInvoice($invoiceUrl)
{
    header("Location: " . $invoiceUrl); // nosemgrep : php.lang.security.non-literal-header.non-literal-header
    exit;
}

/**
 * Single definition of "already paid", shared by the fast path and the locked check.
 * @param  int $invoiceId
 * @return bool
 */
function isInvoicePaid($invoiceId)
{
    $invoice = mysql_fetch_assoc(select_query('tblinvoices', 'status', array("id" => $invoiceId)));

    return $invoice['status'] === 'Paid';
}

/**
* @codeCoverageIgnore
*/
function getApiInstance($key,$keySecret)
{
    return new Api($key, $keySecret);
}

/**
 * Fetch a payment from Razorpay, retrying transient failures. Razorpay does not
 * retry the browser callback, so one failed fetch would otherwise leave a paid
 * invoice unpaid until the webhook (if enabled) arrives.
 * @return \Razorpay\Api\Payment|null null when every attempt failed
 */
function fetchPaymentWithRetry($gatewayParams, $paymentId, $attempts = 3)
{
    $api = getApiInstance($gatewayParams['keyId'], $gatewayParams['keySecret']);

    for ($attempt = 1; $attempt <= $attempts; $attempt++)
    {
        try
        {
            return $api->payment->fetch($paymentId);
        }
        catch (Exception $e)
        {
            logTransaction($gatewayParams["name"], $e->getMessage(), "Fetch payment attempt " . $attempt . "/" . $attempts . " failed for Payment id: " . $paymentId);

            if ($attempt < $attempts)
            {
                sleep(1);
            }
        }
    }

    return null;
}

/**
 * Verify the signature on payment success
 * @param  int    $order_no
 * @param  string $paymentId
 * @param  string $signature
 * @param  array  $gatewayParams
 * @return string Razorpay order id the signature was verified against
 * @throws Errors\SignatureVerificationError
 */
function verifySignature(int $order_no, string $paymentId, string $signature, $gatewayParams)
{
    $api = getApiInstance($gatewayParams['keyId'], $gatewayParams['keySecret']);

    $sessionKey = getOrderSessionKey($order_no);
    $razorpayOrderId = "";

    if (isset($_SESSION[$sessionKey]) === true)
    {
        $razorpayOrderId = $_SESSION[$sessionKey];
    }
    else
    {
        try
        {
            $rzpOrderMapping = new RZPOrderMapping($gatewayParams['name']);
            $razorpayOrderId = (string) $rzpOrderMapping->getRazorpayOrderID($order_no);
        }
        catch (Exception $e)
        {
            logTransaction($gatewayParams['name'], $e->getMessage(), "Unsuccessful - Fetch Order");
        }
    }

    if ($razorpayOrderId === '')
    {
        throw new Errors\SignatureVerificationError('Razorpay order not found for invoice');
    }

    $api->utility->verifyPaymentSignature(array(
        RAZORPAY_ORDER_ID   => $razorpayOrderId,
        RAZORPAY_PAYMENT_ID => $paymentId,
        RAZORPAY_SIGNATURE  => $signature,
    ));

    return $razorpayOrderId;
}
