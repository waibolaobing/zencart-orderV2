<?php

/**
 * PayPal REST API v2 Wrapper
 *
 * Unified interface for PayPal payments - accepts NVP or Order v2 requests, returns NVP responses.
 *
 * Request Formats:
 * - NVP methods: $nvpRequest string|array
 *     NVP string "RETURNURL=https://...&AMT=10.00&CURRENCYCODE=USD"
 *     array ['RETURNURL' => 'https://...', 'AMT' => '10.00', 'CURRENCYCODE' => 'USD']
 *
 * - Order v2 methods: array('intent' => 'CAPTURE', 'purchase_units' => [...])
 *
 * Response Format:
 * - All methods: array('ACK' => 'Success', 'TOKEN' => '...', ...)
 */

require_once __DIR__ . '/PayPalRestV2Client.php';
require_once __DIR__ . '/PayPalNVPConverter.php';

/**
 * PayPal API Response Exception
 * Thrown when API response is not successful
 */
class PayPalAPIException extends Exception
{
    private $statusCode;
    private $responseBody;

    public function __construct($message, $statusCode, $responseBody)
    {
        parent::__construct($message);
        $this->statusCode = $statusCode;
        $this->responseBody = $responseBody;
    }

    public function getStatusCode()
    {
        return $this->statusCode;
    }

    public function getResponseBody()
    {
        return $this->responseBody;
    }
}

class PayPalRestV2
{
    private $client;
    private $converter;
    private $log_dir;
    private $debug;

    /**
     * Constructor
     *
     * @param array $params Configuration parameters
     *   - client_id: PayPal client ID
     *   - secret: PayPal secret
     *   - env: 'sandbox' or 'live'
     *   - debug: Enable debug logging (optional, defaults to true)
     */
    public function __construct($params = array())
    {
        // Set log directory: use DIR_FS_CATALOG/logs/ if defined, otherwise use current directory logs/
        if (defined('DIR_FS_CATALOG')) {
            $this->log_dir = DIR_FS_CATALOG . 'logs/';
        } else {
            $this->log_dir = __DIR__ . '/logs/';
        }
        if (!is_dir($this->log_dir)) {
            mkdir($this->log_dir, 0755, true);
        }

        $this->debug = isset($params['debug']) ? $params['debug'] : true;

        $this->client = new PayPalRestV2Client($params);
        $this->converter = new PayPalNVPConverter(array(
            'debug' => $this->debug
        ));

        $this->debugLog('PayPalRestV2 construct', array(
            'env' => isset($params['env']) ? $params['env'] : 'sandbox',
        ));
    }

    // ===== NVP-Compatible Methods =====

    /**
     * SetExpressCheckout
     *
     * Flow: NVP Request -> REST v2 CreateOrder -> Call API -> REST v2 Response -> NVP Response
     *
     * @param string|array $nvpRequest NVP string "RETURNURL=https://...&AMT=10.00&CURRENCYCODE=USD" or array ['RETURNURL' => 'https://...', 'AMT' => '10.00', 'CURRENCYCODE' => 'USD']
     * @param array $headers Optional headers
     * @return array ['ACK' => 'Success', 'TOKEN' => '5XY...', 'REDIRECT_URL' => 'https://...']
     */
    public function setExpressCheckout($nvpRequest, $headers = array())
    {
        // Log 1: Original input parameters
        $this->debugLog('setExpressCheckout:input', array(
            'nvpRequestType' => is_array($nvpRequest) ? 'array' : 'string',
            'nvpRequest' => $nvpRequest,
            'headers' => $headers,
        ));

        $parsed = $this->processNvpRequest($nvpRequest);

        // Log 2: Parsed result
        $this->debugLog('setExpressCheckout:parsed', array(
            'hasPrefix' => $parsed['hasPrefix'],
            'nvpFormatArray' => $parsed['nvpFormatArray'],
        ));

        // Convert NVP request to Order v2 request
        $orderRequest = $this->converter->nvpToRestCreateOrderRequest($parsed['nvpFormatArray']);
        $this->debugLog('setExpressCheckout:orderRequest', $orderRequest);

        // Call Order v2 API (returns SDK response object)
        $apiResponse = $this->client->createOrder($orderRequest, $headers);

        // Convert to array (logs HTTP status/body, throws exception on error)
        $orderResponse = $this->convertResponseToArray($apiResponse, 'setExpressCheckout');

        // Convert Order v2 response to NVP format
        $nvpResponse = $this->converter->restToNvpSetExpressCheckoutResponse($orderResponse);
        $this->debugLog('setExpressCheckout:nvpResponse', $nvpResponse);
        return $nvpResponse;
    }

    /**
     * GetExpressCheckoutDetails
     *
     * Flow: NVP Request -> REST v2 GetOrder -> Call API -> REST v2 Response -> NVP Response
     *
     * @param string|array $nvpRequest NVP string "TOKEN=5XY123456789" or array ['TOKEN' => '5XY123456789']
     * @param array $headers Optional headers
     * @return array ['ACK' => 'Success', 'TOKEN' => '...', 'EMAIL' => 'buyer@test.com', 'AMT' => '10.00']
     */
    public function getExpressCheckoutDetails($nvpRequest, $headers = array())
    {
        // Log 1: Original input parameters
        $this->debugLog('getExpressCheckoutDetails:input', array(
            'nvpRequestType' => is_array($nvpRequest) ? 'array' : 'string',
            'nvpRequest' => $nvpRequest,
            'headers' => $headers,
        ));

        $parsed = $this->processNvpRequest($nvpRequest);

        // Log 2: Parsed result
        $this->debugLog('getExpressCheckoutDetails:parsed', array(
            'hasPrefix' => $parsed['hasPrefix'],
            'nvpFormatArray' => $parsed['nvpFormatArray'],
        ));

        $token = isset($parsed['nvpFormatArray']['TOKEN']) ? $parsed['nvpFormatArray']['TOKEN'] : '';

        // Call Order v2 API (returns SDK response object)
        $apiResponse = $this->client->getOrder($token);

        // Convert to array (logs HTTP status/body, throws exception on error)
        $orderResponse = $this->convertResponseToArray($apiResponse, 'getExpressCheckoutDetails');

        // Convert Order v2 response to NVP format (dual format: always returns both prefixed and unprefixed)
        $nvpResponse = $this->converter->restToNvpGetExpressCheckoutDetailsResponse($orderResponse);
        $this->debugLog('getExpressCheckoutDetails:nvpResponse', $nvpResponse);
        return $nvpResponse;
    }

    /**
     * DoExpressCheckoutPayment
     *
     * Flow: NVP Request -> REST v2 PatchOrder + CaptureOrder/AuthorizeOrder -> Call API -> REST v2 Response -> NVP Response
     *
     * @param string|array $nvpRequest NVP string "TOKEN=5XY...&PAYERID=ABC...&AMT=10.00&PAYMENTACTION=Sale" or array ['TOKEN' => '5XY...', 'PAYERID' => 'ABC...', 'AMT' => '10.00', 'PAYMENTACTION' => 'Sale']
     * @param array $headers Optional headers
     * @return array ['ACK' => 'Success', 'TRANSACTIONID' => '...', 'PAYMENTSTATUS' => 'Completed', 'AMT' => '10.00']
     */
    public function doExpressCheckoutPayment($nvpRequest, $headers = array())
    {
        // Log 1: Original input parameters
        $this->debugLog('doExpressCheckoutPayment:input', array(
            'nvpRequestType' => is_array($nvpRequest) ? 'array' : 'string',
            'nvpRequest' => $nvpRequest,
            'headers' => $headers,
        ));

        $parsed = $this->processNvpRequest($nvpRequest);

        // Log 2: Parsed result
        $this->debugLog('doExpressCheckoutPayment:parsed', array(
            'hasPrefix' => $parsed['hasPrefix'],
            'nvpFormatArray' => $parsed['nvpFormatArray'],
        ));

        $token = isset($parsed['nvpFormatArray']['TOKEN']) ? $parsed['nvpFormatArray']['TOKEN'] : '';

        // Get payment action (case-insensitive)
        // Defaults to Sale when PAYMENTACTION is omitted
        $paymentAction = isset($parsed['nvpFormatArray']['PAYMENTACTION']) ? trim($parsed['nvpFormatArray']['PAYMENTACTION']) : '';
        if ($paymentAction === '') {
            $paymentAction = 'Sale';
        }

        // Only Authorization and Sale are supported (case-insensitive comparison)
        $isAuthorize = (strcasecmp($paymentAction, 'Authorization') === 0);
        $isSale = (strcasecmp($paymentAction, 'Sale') === 0);

        if (!$isAuthorize && !$isSale) {
            throw new Exception("PAYMENTACTION={$paymentAction} is not supported. Only 'Sale' and 'Authorization' are supported. Please contact the PayPal Integration Team for assistance.");
        }

        // Write resolved PAYMENTACTION back so nvpToPatchOperations always sees it.
        // This ensures intent is patched even when PAYMENTACTION was omitted in DoEC
        // (e.g., SetEC created AUTHORIZE order, DoEC omits PAYMENTACTION → default Sale → must patch intent to CAPTURE).
        $parsed['nvpFormatArray']['PAYMENTACTION'] = $paymentAction;

        // Step 1: ALWAYS patch order with NVP request data (for Authorization and Sale only)
        $this->patchOrderFromNvp($token, $parsed['nvpFormatArray']);

        // Step 2: Execute payment based on action type
        if ($isAuthorize) {
            // Authorization flow
            $this->debugLog('doExpressCheckoutPayment:authFlow', array(
                'action' => 'authorizeOrder',
                'token' => $token,
            ));

            $apiResponse = $this->client->authorizeOrder($token, $headers);
            $action = 'authorize';
        } else {
            // Sale flow
            $this->debugLog('doExpressCheckoutPayment:saleFlow', array(
                'action' => 'captureOrder',
                'token' => $token,
            ));

            $apiResponse = $this->client->captureOrder($token, $headers);
            $action = 'capture';
        }
        // Convert to array (logs HTTP status/body, throws exception on error)
        $orderResponse = $this->convertResponseToArray($apiResponse, 'doExpressCheckoutPayment:' . $action);

        // Convert Order v2 response to NVP format (dual format: always returns both prefixed and unprefixed)
        $nvpResponse = $this->converter->restToNvpDoExpressCheckoutPaymentResponse(
            $orderResponse,
            $isAuthorize
        );
        $this->debugLog('doExpressCheckoutPayment:nvpResponse', $nvpResponse);

        return $nvpResponse;
    }


    /**
     * RefundTransaction
     *
     * Flow: NVP Request -> REST v2 RefundCapturedPayment -> Call API -> REST v2 Response -> NVP Response
     *
     * @param string|array $nvpRequest NVP string "TRANSACTIONID=123ABC...&AMT=10.00&NOTE=refund reason" or array ['TRANSACTIONID' => '123ABC...', 'AMT' => '10.00', 'NOTE' => 'refund reason']
     * @param array $headers Optional headers
     * @return array ['ACK' => 'Success', 'REFUNDTRANSACTIONID' => '...', 'GROSSREFUNDAMT' => '10.00']
     */
    public function refundTransaction($nvpRequest, $headers = array())
    {
        // Log 1: Original input parameters
        $this->debugLog('refundTransaction:input', array(
            'nvpRequestType' => is_array($nvpRequest) ? 'array' : 'string',
            'nvpRequest' => $nvpRequest,
            'headers' => $headers,
        ));

        $parsed = $this->processNvpRequest($nvpRequest);

        // Log 2: Parsed result
        $this->debugLog('refundTransaction:parsed', array(
            'hasPrefix' => $parsed['hasPrefix'],
            'nvpFormatArray' => $parsed['nvpFormatArray'],
        ));

        // Extract TRANSACTIONID from NVP request
        $txnID = isset($parsed['nvpFormatArray']['TRANSACTIONID']) ? $parsed['nvpFormatArray']['TRANSACTIONID'] : '';

        // Convert NVP request to v2 refund request
        $refundRequest = $this->converter->nvpToRestRefundCaptureRequest($parsed['nvpFormatArray']);
        $this->debugLog('refundTransaction:refundRequest', $refundRequest);

        // Call v2 refund API (returns SDK response object)
        $apiResponse = $this->client->refundCapturedPayment($txnID, $refundRequest);

        // Convert to array (logs HTTP status/body, throws exception on error)
        $refundResponse = $this->convertResponseToArray($apiResponse, 'refundTransaction');

        // Get amount for response conversion
        $amount = isset($parsed['nvpFormatArray']['AMT']) ? $parsed['nvpFormatArray']['AMT'] : 'Full';

        // Convert to NVP format
        $nvpResponse = $this->converter->restToNvpRefundTransactionResponse($refundResponse, $amount);
        $this->debugLog('refundTransaction:nvpResponse', $nvpResponse);

        return $nvpResponse;
    }

    /**
     * DoVoid
     *
     * Flow: NVP Request -> REST v2 VoidAuthorization -> Call API -> REST v2 Response -> NVP Response
     *
     * @param string|array $nvpRequest NVP string "AUTHORIZATIONID=123ABC456&NOTE=void reason" or array ['AUTHORIZATIONID' => '123ABC456', 'NOTE' => 'void reason']
     * @param array $headers Optional headers
     * @return array ['ACK' => 'Success', 'AUTHORIZATIONID' => '123ABC456']
     */
    public function doVoid($nvpRequest, $headers = array())
    {
        // Log 1: Original input parameters
        $this->debugLog('doVoid:input', array(
            'nvpRequestType' => is_array($nvpRequest) ? 'array' : 'string',
            'nvpRequest' => $nvpRequest,
            'headers' => $headers,
        ));

        $parsed = $this->processNvpRequest($nvpRequest);

        // Log 2: Parsed result
        $this->debugLog('doVoid:parsed', array(
            'hasPrefix' => $parsed['hasPrefix'],
            'nvpFormatArray' => $parsed['nvpFormatArray'],
        ));

        // Extract AUTHORIZATIONID from NVP request
        $txnID = isset($parsed['nvpFormatArray']['AUTHORIZATIONID']) ? $parsed['nvpFormatArray']['AUTHORIZATIONID'] : '';
        $note = isset($parsed['nvpFormatArray']['NOTE']) ? $parsed['nvpFormatArray']['NOTE'] : '';

        // Call v2 void API (returns SDK response object)
        $apiResponse = $this->client->voidAuthorization($txnID);

        // Convert to array (logs HTTP status/body, throws exception on error)
        $voidResponse = $this->convertResponseToArray($apiResponse, 'doVoid');

        // Convert to NVP format
        $nvpResponse = $this->converter->restToNvpDoVoidResponse($txnID, true);
        $this->debugLog('doVoid:nvpResponse', $nvpResponse);

        return $nvpResponse;
    }

    /**
     * DoCapture
     *
     * Flow: NVP Request -> REST v2 CaptureAuthorizedPayment -> Call API -> REST v2 Response -> NVP Response
     *
     * @param string|array $nvpRequest NVP string "AUTHORIZATIONID=123ABC...&AMT=10.00&COMPLETETYPE=Complete" or array ['AUTHORIZATIONID' => '123ABC...', 'AMT' => '10.00', 'COMPLETETYPE' => 'Complete']
     * @param array $headers Optional headers
     * @return array ['ACK' => 'Success', 'TRANSACTIONID' => '...', 'AMT' => '10.00']
     */
    public function doCapture($nvpRequest, $headers = array())
    {
        // Log 1: Original input parameters
        $this->debugLog('doCapture:input', array(
            'nvpRequestType' => is_array($nvpRequest) ? 'array' : 'string',
            'nvpRequest' => $nvpRequest,
            'headers' => $headers,
        ));

        $parsed = $this->processNvpRequest($nvpRequest);

        // Log 2: Parsed result
        $this->debugLog('doCapture:parsed', array(
            'hasPrefix' => $parsed['hasPrefix'],
            'nvpFormatArray' => $parsed['nvpFormatArray'],
        ));

        // Extract parameters from NVP request
        $txnID = isset($parsed['nvpFormatArray']['AUTHORIZATIONID']) ? $parsed['nvpFormatArray']['AUTHORIZATIONID'] : '';
        $amount = isset($parsed['nvpFormatArray']['AMT']) ? $parsed['nvpFormatArray']['AMT'] : 0;
        $currency = isset($parsed['nvpFormatArray']['CURRENCYCODE']) ? $parsed['nvpFormatArray']['CURRENCYCODE'] : 'USD';
        $captureType = isset($parsed['nvpFormatArray']['COMPLETETYPE']) ? $parsed['nvpFormatArray']['COMPLETETYPE'] : 'Complete';
        $invNum = isset($parsed['nvpFormatArray']['INVNUM']) ? $parsed['nvpFormatArray']['INVNUM'] : '';
        $note = isset($parsed['nvpFormatArray']['NOTE']) ? $parsed['nvpFormatArray']['NOTE'] : '';
        $softDescriptor = isset($parsed['nvpFormatArray']['SOFTDESCRIPTOR']) ? $parsed['nvpFormatArray']['SOFTDESCRIPTOR'] : '';

        // Convert NVP request to v2 capture request
        $captureRequest = $this->converter->nvpToRestCaptureAuthorizedPaymentRequest(
            $amount,
            $currency,
            $captureType,
            $invNum,
            $note,
            $softDescriptor
        );
        $this->debugLog('doCapture:captureRequest', $captureRequest);

        // Call v2 capture API (returns SDK response object)
        $apiResponse = $this->client->captureAuthorizedPayment($txnID, $captureRequest);

        // Convert to array (logs HTTP status/body, throws exception on error)
        $captureResponse = $this->convertResponseToArray($apiResponse, 'doCapture');

        // Convert to NVP format
        $nvpResponse = $this->converter->restToNvpDoCaptureResponse($captureResponse, $txnID);
        $this->debugLog('doCapture:nvpResponse', $nvpResponse);

        return $nvpResponse;
    }

    /**
     * DoAuthorization
     *
     * Flow: NVP Request -> REST v2 AuthorizeOrder -> Call API -> REST v2 Response -> NVP Response
     *
     * @param string $nvpRequest "TRANSACTIONID=5XY...&AMT=10.00&CURRENCYCODE=USD"
     * @param array $headers Optional headers
     * @return array ['ACK' => 'Success', 'TRANSACTIONID' => '...', 'PAYMENTSTATUS' => 'Pending', 'AMT' => '10.00']
     */
    // ===== Order v2 Methods with NVP Response =====

    /**
     * Create Order
     *
     * Flow: Order v2 Request -> Call REST v2 CreateOrder API -> REST v2 Response -> NVP Response
     *
     * @param array $orderRequest ['intent' => 'CAPTURE', 'purchase_units' => [...]]
     * @param array $headers Optional headers
     * @return array ['ACK' => 'Success', 'TOKEN' => '5XY...', 'REDIRECT_URL' => 'https://...']
     */
    public function createOrderWithNVPResponse($orderRequest, $headers = array())
    {
        $this->debugLog('createOrderWithNVPResponse:orderRequest', $orderRequest);

        // Call Order v2 API directly (returns SDK response object)
        $apiResponse = $this->client->createOrder($orderRequest, $headers);

        // Convert to array (logs HTTP status/body, throws exception on error)
        $orderResponse = $this->convertResponseToArray($apiResponse, 'createOrderWithNVPResponse');

        // Convert Order v2 response to NVP format
        $nvpResponse = $this->converter->restToNvpSetExpressCheckoutResponse($orderResponse);
        $this->debugLog('createOrderWithNVPResponse:nvpResponse', $nvpResponse);

        return $nvpResponse;
    }

    /**
     * Get Order
     *
     * Flow: Order ID -> Call REST v2 GetOrder API -> REST v2 Response -> NVP Response
     *
     * @param string $orderId "5XY123456789"
     * @param array $options Optional parameters
     * @return array ['ACK' => 'Success', 'TOKEN' => '...', 'EMAIL' => 'buyer@test.com', 'AMT' => '10.00']
     */
    public function getOrderWithNVPResponse($orderId, $options = array())
    {
        $this->debugLog('getOrderWithNVPResponse:orderId', array('orderId' => $orderId));

        // Call Order v2 API directly (returns SDK response object)
        $apiResponse = $this->client->getOrder($orderId, $options);

        // Convert to array (logs HTTP status/body, throws exception on error)
        $orderResponse = $this->convertResponseToArray($apiResponse, 'getOrderWithNVPResponse');

        // Convert Order v2 response to NVP format (dual format: always returns both prefixed and unprefixed)
        $nvpResponse = $this->converter->restToNvpGetExpressCheckoutDetailsResponse($orderResponse);
        $this->debugLog('getOrderWithNVPResponse:nvpResponse', $nvpResponse);

        return $nvpResponse;
    }

    /**
     * Capture Order
     *
     * Flow: Order ID -> Call REST v2 CaptureOrder API -> REST v2 Response -> NVP Response
     *
     * @param string $orderId "5XY123456789"
     * @param array $headers Optional headers
     * @return array ['ACK' => 'Success', 'TRANSACTIONID' => '...', 'PAYMENTSTATUS' => 'Completed', 'AMT' => '10.00']
     */
    public function captureOrderWithNVPResponse($orderId, $headers = array())
    {
        $this->debugLog('captureOrderWithNVPResponse:orderId', array('orderId' => $orderId));

        // Call Order v2 API directly (returns SDK response object)
        $apiResponse = $this->client->captureOrder($orderId, $headers);

        // Convert to array (logs HTTP status/body, throws exception on error)
        $orderResponse = $this->convertResponseToArray($apiResponse, 'captureOrderWithNVPResponse');

        // Convert Order v2 response to NVP format (dual format: always returns both prefixed and unprefixed)
        $nvpResponse = $this->converter->restToNvpDoExpressCheckoutPaymentResponse($orderResponse, false);
        $this->debugLog('captureOrderWithNVPResponse:nvpResponse', $nvpResponse);

        return $nvpResponse;
    }

    /**
     * Authorize Order
     *
     * Flow: Order ID -> Call REST v2 AuthorizeOrder API -> REST v2 Response -> NVP Response
     *
     * @param string $orderId "5XY123456789"
     * @param array $headers Optional headers
     * @return array ['ACK' => 'Success', 'TRANSACTIONID' => '...', 'PAYMENTSTATUS' => 'Pending', 'AMT' => '10.00']
     */
    public function authorizeOrderWithNVPResponse($orderId, $headers = array())
    {
        $this->debugLog('authorizeOrderWithNVPResponse:orderId', array('orderId' => $orderId));

        // Call Order v2 API directly (returns SDK response object)
        $apiResponse = $this->client->authorizeOrder($orderId, $headers);

        // Convert to array (logs HTTP status/body, throws exception on error)
        $orderResponse = $this->convertResponseToArray($apiResponse, 'authorizeOrderWithNVPResponse');

        // Convert Order v2 response to NVP format (dual format: always returns both prefixed and unprefixed)
        $nvpResponse = $this->converter->restToNvpDoExpressCheckoutPaymentResponse($orderResponse, true);
        $this->debugLog('authorizeOrderWithNVPResponse:nvpResponse', $nvpResponse);

        return $nvpResponse;
    }


    /**
     * Patch order from NVP request
     *
     * Converts NVP DoExpressCheckoutPayment request to Order v2 patch operations
     * and patches the order before authorize/capture.
     *
     * Strategy: Fetch existing order for breakdown fallback, then build patch from NVP.
     * This prevents ITEM_TOTAL_MISMATCH errors when doEC doesn't include items/breakdown
     * but the order already has items from setExpressCheckout.
     *
     * @param string $token Order token
     * @param array $nvpArray NVP request array
     */
    private function patchOrderFromNvp($token, $nvpArray)
    {
        try {
            // Fetch existing order when needed for safe patch generation.
            // Case 1: NVP request lacks an item_total source.
            //   - ITEMAMT explicitly sets item_total; L_NAME0 means items exist to calculate it.
            //   - Other breakdown fields (SHIPPINGAMT, TAXAMT, etc.) alone are NOT enough
            //     because the order may already have items requiring a matching item_total.
            // Case 2: SOFTDESCRIPTOR is present.
            //   - Converter must check whether purchase_unit.soft_descriptor already exists,
            //     because PayPal supports replace/remove for soft_descriptor but not add.
            $existingOrder = null;
            $hasItemTotalSource = isset($nvpArray['ITEMAMT']) || isset($nvpArray['L_NAME0']);
            $needsSoftDescriptorCheck = isset($nvpArray['SOFTDESCRIPTOR']);

            if (!$hasItemTotalSource || $needsSoftDescriptorCheck) {
                try {
                    $apiResponse = $this->client->getOrder($token);
                    $existingOrder = $this->convertResponseToArray($apiResponse, 'patchOrderFromNvp:getOrder');
                } catch (Exception $e) {
                    $this->debugLog('patchOrderFromNvp:getOrderFailed', array(
                        'warning' => 'Failed to fetch existing order, continuing without it',
                        'error' => $e->getMessage(),
                    ));
                }
            }

            // Convert NVP to patch operations, passing existing order for breakdown fallback
            $patchOperations = $this->converter->nvpToPatchOperations($nvpArray, $existingOrder);
            if (empty($patchOperations)) {
                $this->debugLog('patchOrderFromNvp:skip', array(
                    'message' => 'No patch operations generated, skipping patch',
                ));
                return;
            }

            $this->debugLog('patchOrderFromNvp:patchOperations', $patchOperations);
            // Call Order v2 PATCH API
            $apiResponse = $this->client->patchOrder($token, $patchOperations);
            $this->convertResponseToArray($apiResponse, 'patchOrderFromNvp');
        } catch (Exception $e) {
            // Patch failed - log warning but continue
            // REST API will validate on capture/authorize
            $this->debugLog('patchOrderFromNvp:failed', array(
                'warning' => 'Patch failed, continuing with capture/authorize',
                'error' => $e->getMessage(),
            ));
        }
    }

    /**
     * Process NVP request: detect prefix, remove it, parse to array
     * Accepts both string and array formats
     *
     * @param string|array $nvpRequest NVP string "PAYMENTREQUEST_0_AMT=100&TOKEN=ABC" or array ['PAYMENTREQUEST_0_AMT' => '100', 'TOKEN' => 'ABC']
     * @return array ['hasPrefix' => bool, 'nvpFormatArray' => array]
     */
    private function processNvpRequest($nvpRequest)
    {
        if (is_array($nvpRequest)) {
            $result = $this->processNvpArray($nvpRequest);
        } else {
            $result = $this->processNvpString($nvpRequest);
        }

        // Check if PAYMENTACTION is 'Order' (not supported)
        if (isset($result['nvpFormatArray']['PAYMENTACTION']) &&
            strtolower($result['nvpFormatArray']['PAYMENTACTION']) === 'order') {
            throw new Exception('PAYMENTACTION=Order is not supported. Please contact the PayPal Integration Team for assistance.');
        }

        return $result;
    }

    /**
     * Process NVP array: detect prefix in keys, remove it, smart decode values
     *
     * @param array $nvpArray ['PAYMENTREQUEST_0_AMT' => '100', 'TOKEN' => 'ABC']
     * @return array ['hasPrefix' => bool, 'nvpFormatArray' => array]
     */
    public function processNvpArray($nvpArray)
    {
        // Check for multiple buyers (PAYMENTREQUEST_1_, PAYMENTREQUEST_2_)
        foreach (array_keys($nvpArray) as $key) {
            if (strpos($key, 'PAYMENTREQUEST_1_') !== false ||
                strpos($key, 'PAYMENTREQUEST_2_') !== false) {
                throw new Exception('Multiple PAYMENTREQUEST are not supported. PayPal Order v2 API does not support multiple buyers in a single order. Please contact the PayPal Integration Team for assistance.');
            }
        }

        // Detect if any key has PAYMENTREQUEST_0_ prefix
        $hasPrefix = false;
        foreach (array_keys($nvpArray) as $key) {
            if (strpos($key, 'PAYMENTREQUEST_0_') !== false) {
                $hasPrefix = true;
                break;
            }
        }

        // Remove prefix from keys and smart decode values
        $result = array();
        foreach ($nvpArray as $key => $value) {
            // Remove PAYMENTREQUEST_0_ prefix from key (handles both PAYMENTREQUEST_0_ and L_PAYMENTREQUEST_0_)
            $newKey = str_replace('PAYMENTREQUEST_0_', '', $key);
            // Smart decode value (only decode if URL-encoded)
            $result[$newKey] = $this->smartDecodeValue($value);
        }

        return array(
            'hasPrefix' => $hasPrefix,
            'nvpFormatArray' => $result
        );
    }

    /**
     * Process NVP string: detect prefix, remove it, smart decode, parse to array
     *
     * @param string $nvpString "PAYMENTREQUEST_0_AMT=100&TOKEN=ABC" or "AMT=100&TOKEN=ABC"
     * @return array ['hasPrefix' => bool, 'nvpFormatArray' => array]
     */
    public function processNvpString($nvpString)
    {
        // Check for multiple buyers (PAYMENTREQUEST_1_, PAYMENTREQUEST_2_)
        if (strpos($nvpString, 'PAYMENTREQUEST_1_') !== false ||
            strpos($nvpString, 'PAYMENTREQUEST_2_') !== false) {
            throw new Exception('Multiple PAYMENTREQUEST are not supported. PayPal Order v2 API does not support multiple buyers in a single order. Please contact the PayPal Integration Team for assistance.');
        }

        // Detect if string has PAYMENTREQUEST_0_ prefix
        $hasPrefix = (strpos($nvpString, 'PAYMENTREQUEST_0_') !== false);

        // Remove PAYMENTREQUEST_0_ prefix (handles both PAYMENTREQUEST_0_ and L_PAYMENTREQUEST_0_)
        if ($hasPrefix) {
            $nvpString = str_replace('PAYMENTREQUEST_0_', '', $nvpString);
        }

        // Smart decode: only decode if URL-encoded
        if (preg_match('/%[0-9A-Fa-f]{2}/', $nvpString)) {
            $nvpString = urldecode($nvpString);
        }

        // Parse to array
        $nvpArray = array();
        parse_str($nvpString, $nvpArray);
        return array(
            'hasPrefix' => $hasPrefix,
            'nvpFormatArray' => $nvpArray
        );
    }

    /**
     * Smart decode value: only decode if value is string and contains URL-encoded patterns
     *
     * @param mixed $value Value to decode
     * @return mixed Decoded value or original value
     */
    private function smartDecodeValue($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        // Only decode if string contains URL-encoded patterns (%XX)
        if (preg_match('/%[0-9A-Fa-f]{2}/', $value)) {
            return urldecode($value);
        }

        return $value;
    }


    /**
     * Debug logging (writes to paypal_rest_v2_YYYY-MM-DD.log)
     *
     * @param string $function_name Function name
     * @param array $data Data to log
     */
    private function debugLog($function_name, $data = array())
    {
        if (!$this->debug) {
            return;
        }

        $log_file = $this->log_dir . 'paypal_rest_v2_' . date('Y-m-d') . '.log';
        $log_line = date('Y-m-d H:i:s') . ' [' . $function_name . '] ' . json_encode($data) . PHP_EOL;

        // Add extra newline if function name contains 'nvpResponse'
        if (strpos($function_name, 'nvpResponse') !== false) {
            $log_line .= PHP_EOL;
        }

        file_put_contents($log_file, $log_line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Convert SDK response to array (throws PayPalAPIException on error)
     *
     * @param object $response SDK ApiResponse object
     * @param string $context Optional context for logging (e.g., 'setExpressCheckout')
     * @return array Response array
     * @throws PayPalAPIException if status code is not 2xx
     */
    private function convertResponseToArray($response, $context = '')
    {
        $statusCode = $response->getStatusCode();
        // Always use getResult() regardless of status code for consistent array conversion
        $body = $response->getResult();
        $bodyArray = json_decode(json_encode($body), true);
        $logKey = $context ? $context . ':restV2Response' : 'convertResponseToArray';
        $this->debugLog($logKey, array(
            'httpStatus' => $statusCode,
            'httpBody' => $bodyArray,
        ));

        if (!$response->isSuccess()) {
            $bodyString = is_scalar($body) ? (string)$body : json_encode($body);
            throw new PayPalAPIException(
                'PayPal API request failed with status code ' . $statusCode,
                $statusCode,
                $bodyString
            );
        }
        return $bodyArray;
    }
}
