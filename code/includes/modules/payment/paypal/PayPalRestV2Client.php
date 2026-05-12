<?php

/**
 * PayPal REST API v2 Client
 *
 * Uses native PHP curl to interact with PayPal REST API v2.
 * Pure Order v2 API client - returns ApiResponse wrapper compatible with paypal-server-sdk.
 * Type conversion and error handling should be done by the wrapper layer.
 */

/**
 * Simple ApiResponse wrapper to maintain compatibility with paypal-server-sdk
 */
class ApiResponse
{
    private $statusCode;
    private $headers;
    private $result;
    private $body;

    public function __construct($statusCode, $headers, $result, $body)
    {
        $this->statusCode = $statusCode;
        $this->headers = $headers;
        $this->result = $result;
        $this->body = $body;
    }

    public function getStatusCode()
    {
        return $this->statusCode;
    }

    public function getHeaders()
    {
        return $this->headers;
    }

    public function getResult()
    {
        return $this->result;
    }

    public function getBody()
    {
        return $this->body;
    }

    public function isSuccess()
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }
}

class PayPalRestV2Client
{
    // Default configuration
    private static $DEFAULT_CLIENT_ID = 'AaHYisFH90XGjmInOs215J_O5FuWJsbcs1gBSW-XEdf5IeqAc-14mVJnf0cR6OAYjWI_MbIIUkTrraU2';
    private static $DEFAULT_SECRET = 'EJiTEaF5Afb20EtydJP9gYkelogFjaYOnac9OMCUnVxlj69QFdXA3tx_P-B5je0-X-o9CELWyyJrijyf';
    private static $DEFAULT_ENV = 'sandbox'; # sandbox or live

    private $clientId;
    private $secret;
    private $env;
    private $baseUrl;
    private $accessToken;
    private $tokenExpiry;

    /**
     * Constructor - uses default placeholders for migration
     *
     * @param array $params Configuration parameters
     *   - client_id: PayPal client ID
     *   - secret: PayPal secret
     *   - env: 'sandbox' or 'live' (optional, defaults to 'sandbox')
     */
    public function __construct($params = array())
    {
        $this->clientId = isset($params['client_id']) ? $params['client_id'] : self::$DEFAULT_CLIENT_ID;
        $this->secret = isset($params['secret']) ? $params['secret'] : self::$DEFAULT_SECRET;
        $this->env = isset($params['env']) ? $params['env'] : self::$DEFAULT_ENV;

        // Determine base URL based on environment
        $this->baseUrl = (strtolower($this->env) === 'live')
            ? 'https://api-m.paypal.com'
            : 'https://api-m.sandbox.paypal.com';

        // Initialize token as null
        $this->accessToken = null;
        $this->tokenExpiry = 0;
    }

    /**
     * Get OAuth 2.0 access token
     * Uses client credentials flow to obtain access token
     * Caches token until expiry
     *
     * @return string Access token
     * @throws Exception If authentication fails
     */
    private function getAccessToken()
    {
        // Return cached token if still valid
        if ($this->accessToken && time() < $this->tokenExpiry) {
            return $this->accessToken;
        }

        $url = $this->baseUrl . '/v1/oauth2/token';

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, 'grant_type=client_credentials');
        curl_setopt($ch, CURLOPT_USERPWD, $this->clientId . ':' . $this->secret);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded'
        ));
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            throw new Exception('cURL error during authentication: ' . $error);
        }

        if ($httpCode !== 200) {
            throw new Exception('Authentication failed with HTTP code: ' . $httpCode . ', Response: ' . $response);
        }

        $data = json_decode($response, true);
        if (!isset($data['access_token'])) {
            throw new Exception('Access token not found in response: ' . $response);
        }

        // Cache token with 5 minutes buffer before expiry
        $this->accessToken = $data['access_token'];
        $expiresIn = isset($data['expires_in']) ? $data['expires_in'] : 3600;
        $this->tokenExpiry = time() + $expiresIn - 300;

        return $this->accessToken;
    }

    /**
     * Execute HTTP request using curl
     *
     * @param string $method HTTP method (GET, POST, PATCH, etc.)
     * @param string $endpoint API endpoint (relative to base URL)
     * @param array $body Request body (will be JSON encoded)
     * @param array $headers Additional headers
     * @return ApiResponse Response wrapped in ApiResponse object
     * @throws Exception If request fails
     */
    private function executeRequest($method, $endpoint, $body = null, $headers = array())
    {
        $url = $this->baseUrl . $endpoint;
        $token = $this->getAccessToken();

        // Build headers
        $clientIdPrefix = substr($this->clientId, 0, 20);
        $defaultHeaders = array(
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Custom-Meta: ' . $clientIdPrefix
        );

        // Merge custom headers
        $allHeaders = array_merge($defaultHeaders, $headers);

        // Initialize curl
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $allHeaders);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);
        curl_setopt($ch, CURLOPT_HEADER, true);

        // Set body for POST/PATCH/PUT
        if ($body !== null) {
            // Convert empty arrays to empty objects for JSON
            $jsonBody = json_encode($this->normalizeForJson($body));
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
        }

        // Execute request
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            throw new Exception('cURL error: ' . $error);
        }

        // Parse response
        $responseHeaders = substr($response, 0, $headerSize);
        $responseBody = substr($response, $headerSize);

        // Parse headers into associative array
        $parsedHeaders = array();
        $headerLines = explode("\r\n", $responseHeaders);
        foreach ($headerLines as $line) {
            if (strpos($line, ':') !== false) {
                list($key, $value) = explode(':', $line, 2);
                $parsedHeaders[trim($key)] = trim($value);
            }
        }

        // Decode JSON body
        $decodedBody = json_decode($responseBody, true);
        if ($decodedBody === null && $responseBody !== '') {
            // If JSON decode fails, return raw body
            $decodedBody = array('raw' => $responseBody);
        }

        // Convert result to object for SDK compatibility
        $resultObject = $this->arrayToObject($decodedBody);

        // Return ApiResponse wrapper
        return new ApiResponse($httpCode, $parsedHeaders, $resultObject, $responseBody);
    }

    /**
     * Convert associative array to stdClass object recursively
     *
     * @param mixed $data Data to convert
     * @return mixed Object or original value
     */
    private function arrayToObject($data)
    {
        if (is_array($data)) {
            $obj = new stdClass();
            foreach ($data as $key => $value) {
                $obj->$key = $this->arrayToObject($value);
            }
            return $obj;
        }
        return $data;
    }

    /**
     * Normalize data for JSON encoding
     * Converts empty arrays to stdClass to serialize as {} instead of []
     *
     * @param mixed $data Data to normalize
     * @return mixed Normalized data
     */
    private function normalizeForJson($data)
    {
        if (is_array($data)) {
            if (empty($data)) {
                return new stdClass();
            }
            $normalized = array();
            foreach ($data as $key => $value) {
                $normalized[$key] = $this->normalizeForJson($value);
            }
            return $normalized;
        }
        return $data;
    }

    /**
     * Create Order - POST /v2/checkout/orders
     *
     * @param array $orderRequest Order v2 request data
     * @param array $headers Optional headers
     * @return ApiResponse API response object
     */
    public function createOrder($orderRequest, $headers = array())
    {
        $customHeaders = array();

        // Add prefer header
        $prefer = isset($headers['prefer']) ? $headers['prefer'] : 'return=representation';
        $customHeaders[] = 'Prefer: ' . $prefer;

        // Add optional PayPal headers
        if (isset($headers['paypalRequestId'])) {
            $customHeaders[] = 'PayPal-Request-Id: ' . $headers['paypalRequestId'];
        }
        if (isset($headers['paypalPartnerAttributionId'])) {
            $customHeaders[] = 'PayPal-Partner-Attribution-Id: ' . $headers['paypalPartnerAttributionId'];
        }
        if (isset($headers['paypalClientMetadataId'])) {
            $customHeaders[] = 'PayPal-Client-Metadata-Id: ' . $headers['paypalClientMetadataId'];
        }

        return $this->executeRequest('POST', '/v2/checkout/orders', $orderRequest, $customHeaders);
    }

    /**
     * Get Order - GET /v2/checkout/orders/{id}
     *
     * @param string $orderId Order ID
     * @param array $options Optional parameters
     * @return ApiResponse API response object
     */
    public function getOrder($orderId)
    {
        return $this->executeRequest('GET', '/v2/checkout/orders/' . $orderId);
    }

    /**
     * Patch Order - PATCH /v2/checkout/orders/{id}
     *
     * @param string $orderId Order ID
     * @param array $patchOperations Array of patch operations
     * @return ApiResponse API response object
     */
    public function patchOrder($orderId, $patchOperations)
    {
        return $this->executeRequest('PATCH', '/v2/checkout/orders/' . $orderId, $patchOperations);
    }

    /**
     * Capture Order - POST /v2/checkout/orders/{id}/capture
     *
     * @param string $orderId Order ID
     * @param array $headers Optional headers
     * @return ApiResponse API response object
     */
    public function captureOrder($orderId, $headers = array())
    {
        $customHeaders = array();

        $prefer = isset($headers['prefer']) ? $headers['prefer'] : 'return=representation';
        $customHeaders[] = 'Prefer: ' . $prefer;

        if (isset($headers['paypalRequestId'])) {
            $customHeaders[] = 'PayPal-Request-Id: ' . $headers['paypalRequestId'];
        }

        return $this->executeRequest('POST', '/v2/checkout/orders/' . $orderId . '/capture', array(), $customHeaders);
    }

    /**
     * Authorize Order - POST /v2/checkout/orders/{id}/authorize
     *
     * @param string $orderId Order ID
     * @param array $headers Optional headers
     * @return ApiResponse API response object
     */
    public function authorizeOrder($orderId, $headers = array())
    {
        $customHeaders = array();

        $prefer = isset($headers['prefer']) ? $headers['prefer'] : 'return=representation';
        $customHeaders[] = 'Prefer: ' . $prefer;

        if (isset($headers['paypalRequestId'])) {
            $customHeaders[] = 'PayPal-Request-Id: ' . $headers['paypalRequestId'];
        }

        return $this->executeRequest('POST', '/v2/checkout/orders/' . $orderId . '/authorize', array(), $customHeaders);
    }

    /**
     * Get Captured Payment - GET /v2/payments/captures/{id}
     *
     * @param string $captureId Capture ID
     * @return ApiResponse API response object
     */
    public function getCapturedPayment($captureId)
    {
        return $this->executeRequest('GET', '/v2/payments/captures/' . $captureId);
    }

    /**
     * Refund Captured Payment - POST /v2/payments/captures/{id}/refund
     *
     * @param string $captureId Capture ID
     * @param array $refundRequest Optional refund request body
     * @return ApiResponse API response object
     */
    public function refundCapturedPayment($captureId, $refundRequest = array())
    {
        $customHeaders = array('Prefer: return=representation');

        return $this->executeRequest('POST', '/v2/payments/captures/' . $captureId . '/refund', $refundRequest, $customHeaders);
    }

    /**
     * Void Authorization - POST /v2/payments/authorizations/{id}/void
     *
     * @param string $authorizationId Authorization ID
     * @return ApiResponse API response object
     */
    public function voidAuthorization($authorizationId)
    {
        return $this->executeRequest('POST', '/v2/payments/authorizations/' . $authorizationId . '/void', array());
    }

    /**
     * Reauthorize Payment - POST /v2/payments/authorizations/{id}/reauthorize
     *
     * @param string $authorizationId Authorization ID
     * @param array $reauthorizeRequest Reauthorize request body
     * @return ApiResponse API response object
     */
    public function reauthorizePayment($authorizationId, $reauthorizeRequest)
    {
        $customHeaders = array('Prefer: return=representation');

        return $this->executeRequest('POST', '/v2/payments/authorizations/' . $authorizationId . '/reauthorize', $reauthorizeRequest, $customHeaders);
    }

    /**
     * Capture Authorized Payment - POST /v2/payments/authorizations/{id}/capture
     *
     * @param string $authorizationId Authorization ID
     * @param array $captureRequest Capture request body
     * @return ApiResponse API response object
     */
    public function captureAuthorizedPayment($authorizationId, $captureRequest)
    {
        $customHeaders = array('Prefer: return=representation');

        return $this->executeRequest('POST', '/v2/payments/authorizations/' . $authorizationId . '/capture', $captureRequest, $customHeaders);
    }

    /**
     * Get Authorized Payment - GET /v2/payments/authorizations/{id}
     *
     * @param string $authorizationId Authorization ID
     * @return ApiResponse API response object
     */
    public function getAuthorizedPayment($authorizationId)
    {
        return $this->executeRequest('GET', '/v2/payments/authorizations/' . $authorizationId);
    }

    /**
     * Get Refund Details - GET /v2/payments/refunds/{id}
     *
     * @param string $refundId Refund ID
     * @return ApiResponse API response object
     */
    public function getRefundedPayment($refundId)
    {
        return $this->executeRequest('GET', '/v2/payments/refunds/' . $refundId);
    }
}
