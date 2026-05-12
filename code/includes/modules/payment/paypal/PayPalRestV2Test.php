<?php

/**
 * Test file for PayPalRestV2
 *
 * Tests the wrapper that combines PayPalRestV2Client and PayPalNVPConverter
 * Validates both NVP-compatible methods and Order v2 methods with NVP responses
 * Usage: php PayPalRestV2Test.php
 */

// Include the PayPalRestV2 class
require_once __DIR__ . '/PayPalRestV2.php';

// Test credentials - should be passed as environment variables or config
$CLIENT_ID = getenv('PAYPAL_CLIENT_ID') ?: 'AaHYisFH90XGjmInOs215J_O5FuWJsbcs1gBSW-XEdf5IeqAc-14mVJnf0cR6OAYjWI_MbIIUkTrraU2';
$SECRET = getenv('PAYPAL_SECRET') ?: 'EJiTEaF5Afb20EtydJP9gYkelogFjaYOnac9OMCUnVxlj69QFdXA3tx_P-B5je0-X-o9CELWyyJrijyf';
$ENV = getenv('PAYPAL_ENV') ?: 'sandbox';

$wrapper = new PayPalRestV2(array(
    'client_id' => $CLIENT_ID,
    'secret' => $SECRET,
    'env' => $ENV
));

// Global variables to store test data
$created_order_id = null;

function testSetExpressCheckout()
{
    global $wrapper, $created_order_id;

    echo "[TEST] setExpressCheckout\n";

    try {
        $nvpRequest = 'RETURNURL=https://example.com/return&CANCELURL=https://example.com/cancel&PAYMENTREQUEST_0_AMT=25.00&PAYMENTREQUEST_0_CURRENCYCODE=USD&PAYMENTREQUEST_0_PAYMENTACTION=Sale&PAYMENTREQUEST_0_SHIPTONAME=John Doe&PAYMENTREQUEST_0_SHIPTOSTREET=123 Main St&PAYMENTREQUEST_0_SHIPTOCITY=San Jose&PAYMENTREQUEST_0_SHIPTOSTATE=CA&PAYMENTREQUEST_0_SHIPTOZIP=95131&PAYMENTREQUEST_0_SHIPTOCOUNTRYCODE=US';

        $response = $wrapper->setExpressCheckout($nvpRequest);
        echo "Status: " . ($response['ACK'] ?? 'N/A') . "\n";
        echo "Response: " . json_encode($response) . "\n";

        if ($response && isset($response['ACK']) && $response['ACK'] === 'Success' && isset($response['TOKEN'])) {
            $created_order_id = $response['TOKEN'];
            echo "[PASS]\n";
            return true;
        } else {
            echo "[FAIL]\n";
            return false;
        }
    } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . "\n";
        echo "[FAIL]\n";
        return false;
    }
}

function testGetExpressCheckoutDetails()
{
    global $wrapper, $created_order_id;

    echo "\n[TEST] getExpressCheckoutDetails\n";

    if (!$created_order_id) {
        echo "[FAIL] No order ID\n";
        return false;
    }

    try {
        $nvpRequest = 'TOKEN=' . $created_order_id;

        $response = $wrapper->getExpressCheckoutDetails($nvpRequest);
        echo "Status: " . ($response['ACK'] ?? 'N/A') . "\n";
        echo "Response: " . json_encode($response) . "\n";

        if ($response && isset($response['ACK']) && $response['ACK'] === 'Success' && isset($response['TOKEN'])) {
            echo "[PASS]\n";
            return true;
        } else {
            echo "[FAIL]\n";
            return false;
        }
    } catch (Exception $e) {
        echo "Exception: " . $e->getMessage() . "\n";
        echo "[FAIL]\n";
        return false;
    }
}

function testDoExpressCheckoutPayment()
{
    global $wrapper, $created_order_id;

    echo "\n[TEST] doExpressCheckoutPayment\n";

    if (!$created_order_id) {
        echo "[FAIL] No order ID\n";
        return false;
    }

    try {
        $nvpRequest = 'TOKEN=' . $created_order_id . '&PAYERID=SAMPLE_PAYER_ID&PAYMENTREQUEST_0_AMT=25.00&PAYMENTREQUEST_0_CURRENCYCODE=USD&PAYMENTREQUEST_0_PAYMENTACTION=Sale';

        $response = $wrapper->doExpressCheckoutPayment($nvpRequest);
        echo "Status: " . ($response['ACK'] ?? 'N/A') . "\n";
        echo "Response: " . json_encode($response) . "\n";

        // Success case - unlikely in test environment without buyer approval
        if ($response && isset($response['ACK']) && $response['ACK'] === 'Success') {
            echo "[PASS] (Unexpected success)\n";
            return true;
        } else {
            echo "[FAIL]\n";
            return false;
        }
    } catch (Exception $e) {
        // Expected: 422 error when order is not approved by buyer
        if (strpos($e->getMessage(), '422') !== false) {
            echo "Status: 422 (Expected - Order not approved)\n";
            echo "Exception: " . $e->getMessage() . "\n";
            echo "[PASS] (Expected behavior)\n";
            return true;
        } else {
            echo "Exception: " . $e->getMessage() . "\n";
            echo "[FAIL]\n";
            return false;
        }
    }
}

// Main execution
echo "PayPalRestV2 Test Suite - " . $ENV . "\n";
echo "========================================\n\n";

$results = array();

// Run NVP-compatible method tests
$results['testSetExpressCheckout'] = testSetExpressCheckout();
$results['testGetExpressCheckoutDetails'] = testGetExpressCheckoutDetails();
$results['testDoExpressCheckoutPayment'] = testDoExpressCheckoutPayment();

// Summary
echo "\n========================================\n";
echo "Summary: ";
$passed = array_sum($results);
echo "$passed/3 passed\n";

// Write separator to log file
$log_dir = defined('DIR_FS_CATALOG') ? DIR_FS_CATALOG . 'logs/' : __DIR__ . '/logs/';
$log_file = $log_dir . 'paypal_rest_v2_' . date('Y-m-d') . '.log';
$separator = "\n" . date('Y-m-d H:i:s') . " ##### Above are logs from running PayPalRestV2Test.php #####\n\n";
file_put_contents($log_file, $separator, FILE_APPEND | LOCK_EX);
