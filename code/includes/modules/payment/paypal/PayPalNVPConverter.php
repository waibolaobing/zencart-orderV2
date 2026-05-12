<?php

/**
 * PayPal NVP to Order v2 Converter
 *
 * Converts NVP API requests to Order v2 API requests
 * and Order v2 API responses back to NVP format responses.
 */

class PayPalNVPConverter
{
    private $log_dir;
    private $debug;
    private $dualFormatConfig;

    /**
     * Constructor
     *
     * @param array $params Configuration parameters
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

        // Initialize dual format configuration (hardcoded)
        $this->dualFormatConfig = $this->getDefaultDualFormatConfig();
    }

    /**
     * Get default dual format configuration (fallback)
     *
     * Note: dual_format_fields are converted to associative arrays (field => true)
     * for O(1) lookup performance using isset() instead of O(n) in_array()
     */
    private function getDefaultDualFormatConfig()
    {
        $config = array(
            'rules' => array(
                'GetExpressCheckoutDetails' => array(
                    'response_prefix' => 'PAYMENTREQUEST_0_',
                    'dual_format_fields' => array(
                        'AMT', 'CURRENCYCODE', 'ITEMAMT', 'SHIPPINGAMT', 'HANDLINGAMT',
                        'TAXAMT', 'INSURANCEAMT', 'SHIPDISCAMT', 'DESC', 'CUSTOM',
                        'INVNUM', 'NOTIFYURL', 'NOTETEXT', 'SHIPTONAME', 'SHIPTOSTREET',
                        'SHIPTOSTREET2', 'SHIPTOCITY', 'SHIPTOSTATE', 'SHIPTOZIP',
                        'SHIPTOCOUNTRYCODE', 'SHIPTOCOUNTRY', 'SHIPTOCOUNTRYNAME', 'ADDRESSSTATUS', 'SHIPTOPHONENUM',
                        'SELLERPAYPALACCOUNTID', 'INSURANCEOPTIONOFFERED', 'ADDRESSNORMALIZATIONSTATUS'
                    )
                ),
                'DoExpressCheckoutPayment' => array(
                    'response_prefix' => 'PAYMENTINFO_0_',
                    'dual_format_fields' => array(
                        'TRANSACTIONID', 'TRANSACTIONTYPE', 'PAYMENTTYPE', 'ORDERTIME',
                        'AMT', 'FEEAMT', 'SETTLEAMT', 'TAXAMT', 'CURRENCYCODE',
                        'SHIPPINGAMT', 'HANDLINGAMT',
                        'SETTLEMENTFEEAMOUNT', 'SETTLEMENTFEECURRENCYCODE',
                        'SETTLEAMTCURRENCYCODE', 'PARENTTRANSACTIONID',
                        'PAYMENTSTATUS', 'PENDINGREASON', 'REASONCODE',
                        'PROTECTIONELIGIBILITY', 'PROTECTIONELIGIBILITYTYPE',
                        'SELLERPAYPALACCOUNTID', 'SECUREMERCHANTACCOUNTID',
                        'EXCHANGERATE',
                        'ERRORCODE', 'ACK'
                    )
                )
            )
        );

        // Convert dual_format_fields arrays to associative arrays for O(1) lookup
        foreach ($config['rules'] as $method => &$rule) {
            $rule['dual_format_fields'] = array_flip($rule['dual_format_fields']);
        }

        return $config;
    }

    /**
     * Apply dual format to NVP response
     *
     * For each field in the response that exists in the dual_format_fields list,
     * add a prefixed version of that field.
     *
     * Performance optimizations:
     * - Single regex match per field (combines isLineItemField + getPrefixedLineItemField)
     * - Early return for non-GetEC line items
     * - Cached prefix lookup
     *
     * @param array $nvpResponse The NVP response array (with unprefixed fields)
     * @param string $apiMethod The API method name (GetExpressCheckoutDetails or DoExpressCheckoutPayment)
     * @return array The NVP response with dual format fields added
     */
    private function applyDualFormat($nvpResponse, $apiMethod)
    {
        if (!isset($this->dualFormatConfig['rules'][$apiMethod])) {
            return $nvpResponse;
        }

        $config = $this->dualFormatConfig['rules'][$apiMethod];
        $prefix = $config['response_prefix'];
        $dualFormatFields = $config['dual_format_fields'];

        // Line items are only used in GetExpressCheckoutDetails
        $processLineItems = ($apiMethod === 'GetExpressCheckoutDetails');

        // Iterate through all fields in the response
        foreach ($nvpResponse as $field => $value) {
            // Try to match line item field first (L_NAME0, L_AMT1, etc.)
            // This combines isLineItemField + extractBaseFieldName + getPrefixedLineItemField into one regex
            if ($processLineItems && preg_match('/^L_([A-Z]+)(\d+)$/', $field, $matches)) {
                // Line item field: L_NAME0 -> L_PAYMENTREQUEST_0_NAME0
                $fieldName = $matches[1];  // NAME, AMT, QTY, etc.
                $index = $matches[2];       // 0, 1, 2, etc.
                $nvpResponse['L_PAYMENTREQUEST_0_' . $fieldName . $index] = $value;
                continue;
            }

            // Check if this is a regular field that should have dual format
            // For line item fields, extract base name: L_NAME0 -> L_NAME{n}
            // For regular fields, use as-is: AMT -> AMT
            if (preg_match('/^(L_[A-Z]+)\d+$/', $field, $matches)) {
                $baseField = $matches[1] . '{n}';
            } else {
                $baseField = $field;
            }

            // Use isset() for O(1) lookup
            if (isset($dualFormatFields[$baseField])) {
                $nvpResponse[$prefix . $field] = $value;
            }
        }

        return $nvpResponse;
    }

    /**
     * Convert SetExpressCheckout NVP request to CreateOrder v2 request
     *
     * @param array $nvpRequest NVP parameters
     * @return array Order v2 request structure
     */
    public function nvpToRestCreateOrderRequest($nvpRequest)
    {
        // Build Order v2 request structure
        $orderRequest = array(
            'intent' => 'CAPTURE',
            'purchase_units' => array(
                array()
            )
        );

        if (isset($nvpRequest['PAYMENTACTION']) && strcasecmp($nvpRequest['PAYMENTACTION'], 'Authorization') === 0) {
            $orderRequest['intent'] = 'AUTHORIZE';
        }

        // Get currency code and total amount
        $currency_code = isset($nvpRequest['CURRENCYCODE']) ? $nvpRequest['CURRENCYCODE'] : null;
        $total_amount = isset($nvpRequest['AMT']) ? $nvpRequest['AMT'] : null;
        $amount_data = array(
            'currency_code' => $currency_code,
            'value' => number_format((float)$total_amount, 2, '.', '')
        );

        // Build breakdown
        $breakdown = $this->buildAmountBreakdown($nvpRequest, $currency_code);
        if (!empty($breakdown)) {
            $amount_data['breakdown'] = $breakdown;
        }

        $orderRequest['purchase_units'][0]['amount'] = $amount_data;

        // Map reference_id - REMOVED to always use PayPal's default 'default' value
        // This ensures PATCH operations with @reference_id=='default' will always match
        // Note: PAYMENTREQUESTID is not mapped to reference_id, use custom_id instead for tracking
        // if (isset($nvpRequest['PAYMENTREQUESTID'])) {
        //     $orderRequest['purchase_units'][0]['reference_id'] = $nvpRequest['PAYMENTREQUESTID'];
        // }

        // Map custom_id
        if (isset($nvpRequest['CUSTOM'])) {
            $orderRequest['purchase_units'][0]['custom_id'] = $nvpRequest['CUSTOM'];
        }

        // Map description
        if (isset($nvpRequest['DESC'])) {
            $orderRequest['purchase_units'][0]['description'] = $nvpRequest['DESC'];
        }

        // Map invoice_id
        if (isset($nvpRequest['INVNUM'])) {
            $orderRequest['purchase_units'][0]['invoice_id'] = $nvpRequest['INVNUM'];
        }

        // Map soft_descriptor
        if (isset($nvpRequest['SOFTDESCRIPTOR'])) {
            $orderRequest['purchase_units'][0]['soft_descriptor'] = $nvpRequest['SOFTDESCRIPTOR'];
        }

        // Map payee (SELLERPAYPALACCOUNTID can be email or merchant_id)
        if (isset($nvpRequest['SELLERPAYPALACCOUNTID'])) {
            $sellerAccount = $nvpRequest['SELLERPAYPALACCOUNTID'];
            if (strpos($sellerAccount, '@') !== false) {
                $orderRequest['purchase_units'][0]['payee']['email_address'] = $sellerAccount;
            } else {
                $orderRequest['purchase_units'][0]['payee']['merchant_id'] = $sellerAccount;
            }
        }

        // Build shipping address
        $shipping = $this->buildShippingAddress($nvpRequest);
        if (!empty($shipping)) {
            $orderRequest['purchase_units'][0]['shipping'] = $shipping;
        }

        // Build items array
        $items = $this->buildItems($nvpRequest, $currency_code);
        if (!empty($items['items'])) {
            $orderRequest['purchase_units'][0]['items'] = $items['items'];

            // Update item_total if items are present
            if ($items['calculated_item_total'] > 0) {
                if (!isset($orderRequest['purchase_units'][0]['amount']['breakdown'])) {
                    $orderRequest['purchase_units'][0]['amount']['breakdown'] = array();
                }
                $orderRequest['purchase_units'][0]['amount']['breakdown']['item_total'] = array(
                    'currency_code' => $currency_code,
                    'value' => number_format($items['calculated_item_total'], 2, '.', '')
                );
            }

            // Add discount if present
            if ($items['total_discount'] > 0) {
                if (!isset($orderRequest['purchase_units'][0]['amount']['breakdown'])) {
                    $orderRequest['purchase_units'][0]['amount']['breakdown'] = array();
                }
                $orderRequest['purchase_units'][0]['amount']['breakdown']['discount'] = array(
                    'currency_code' => $currency_code,
                    'value' => number_format($items['total_discount'], 2, '.', '')
                );
            }
        }

        // Build payment_source.paypal
        $paypal_source = $this->buildPaypalPaymentSource($nvpRequest);
        if (!empty($paypal_source)) {
            $orderRequest['payment_source']['paypal'] = $paypal_source;
        }

        return $orderRequest;
    }

    /**
     * Convert Order v2 CreateOrder response to SetExpressCheckout NVP response
     */
    /**
     * Convert Order v2 CreateOrder response to SetExpressCheckout NVP response
     *
     * @param array $orderResponse Order v2 response
     * @return array NVP format response
     */
    public function restToNvpSetExpressCheckoutResponse($orderResponse)
    {
        $nvp_response = $this->initNvpResponse($orderResponse);

        // Extract approve URL
        if (isset($orderResponse['links'])) {
            foreach ($orderResponse['links'] as $link) {
                if ($link['rel'] === 'approve' || $link['rel'] === 'payer-action') {
                    $nvp_response['REDIRECT_URL'] = $link['href'];
                    break;
                }
            }
        }

        return $nvp_response;
    }

    /**
     * Convert Order v2 response to GetExpressCheckoutDetails NVP response
     *
     * IMPORTANT: Based on Ground Truth testing (2026-02-04), PayPal NVP API returns DUAL FORMAT:
     * - Returns BOTH no-prefix AND PAYMENTREQUEST_0_ prefix fields for backward compatibility
     * - This allows old code (reading no-prefix) and new code (reading prefix) to work
     *
     * Example response:
     * {
     *   "AMT": "100.00",                          // No prefix (for old code)
     *   "CURRENCYCODE": "USD",                    // No prefix
     *   "PAYMENTREQUEST_0_AMT": "100.00",        // With prefix (for new code)
     *   "PAYMENTREQUEST_0_CURRENCYCODE": "USD"   // With prefix
     * }
     *
     * @param array $orderResponse Order v2 response
     * @return array NVP format response with dual format
     */
    public function restToNvpGetExpressCheckoutDetailsResponse($orderResponse)
    {
        $nvp_response = $this->initNvpResponse($orderResponse);

        // CHECKOUTSTATUS → status
        // Match NVP API behavior:
        // GetExpressCheckoutDetails is called BEFORE user approves, so status should be PaymentActionNotInitiated
        // unless there are actual payments (captures/authorizations) in the order
        $hasPayments = isset($orderResponse['purchase_units'][0]['payments']) &&
                      (!empty($orderResponse['purchase_units'][0]['payments']['captures']) ||
                       !empty($orderResponse['purchase_units'][0]['payments']['authorizations']));

        if (isset($orderResponse['status'])) {
            // If there are no payments yet, always return PaymentActionNotInitiated
            // This matches NVP behavior where GetExpressCheckoutDetails returns NotInitiated before DoExpressCheckoutPayment
            if (!$hasPayments) {
                $nvp_response['CHECKOUTSTATUS'] = 'PaymentActionNotInitiated';
            } else {
                // If payments exist, use normal status mapping
                $nvp_response['CHECKOUTSTATUS'] = $this->mapOrderStatusToCheckoutStatus($orderResponse['status']);
            }
        }

        // Map payer information (pass payment_source for account_status)
        if (isset($orderResponse['payer'])) {
            $paymentSource = isset($orderResponse['payment_source']) ? $orderResponse['payment_source'] : null;
            $this->mapPayerInfo($orderResponse['payer'], $nvp_response, $paymentSource);
        }

        // Map purchase_units information WITHOUT prefix (base mapping)
        if (isset($orderResponse['purchase_units'][0])) {
            $purchase_unit = $orderResponse['purchase_units'][0];
            $payer = isset($orderResponse['payer']) ? $orderResponse['payer'] : null;
            $this->mapPurchaseUnitToNVP($purchase_unit, $nvp_response, $payer);

            // Add seller PayPal account ID
            if (isset($purchase_unit['payee']['email_address'])) {
                $nvp_response['SELLERPAYPALACCOUNTID'] = $purchase_unit['payee']['email_address'];
            }
        }

        // Add NVP-specific fields that don't map from REST API
        // These fields need to be added BEFORE applyDualFormat so they get dual-formatted
        if (!isset($nvp_response['INSURANCEOPTIONOFFERED'])) {
            $nvp_response['INSURANCEOPTIONOFFERED'] = 'false';
        }
        if (!isset($nvp_response['ADDRESSNORMALIZATIONSTATUS'])) {
            $nvp_response['ADDRESSNORMALIZATIONSTATUS'] = 'None';
        }

        // Add error code (always 0 for successful response)
        $nvp_response['PAYMENTREQUESTINFO_0_ERRORCODE'] = '0';

        // Apply dual format: automatically add PAYMENTREQUEST_0_ prefix to all configured fields
        $nvp_response = $this->applyDualFormat($nvp_response, 'GetExpressCheckoutDetails');

        return $nvp_response;
    }

    /**
     * Convert Order v2 Capture/Authorize response to DoExpressCheckoutPayment NVP response
     *
     * @param array $orderResponse Order v2 response
     * @param bool $is_authorize Whether this is an authorization or capture
     * @return array NVP format response
     */
    public function restToNvpDoExpressCheckoutPaymentResponse($orderResponse, $is_authorize = false)
    {
        $nvp_response = $this->initNvpResponse($orderResponse);

        // Add SUCCESSPAGEREDIRECTREQUESTED (NVP-specific field)
        $nvp_response['SUCCESSPAGEREDIRECTREQUESTED'] = 'false';

        // Map WITHOUT prefix (base mapping)
        if ($is_authorize) {
            $this->mapAuthorizationToNVP($orderResponse, $nvp_response);
        } else {
            $this->mapCaptureToNVP($orderResponse, $nvp_response);
        }

        // Map payee information (no prefix)
        if (isset($orderResponse['purchase_units'][0]['payee'])) {
            $nvp_response['SELLERPAYPALACCOUNTID'] = $orderResponse['purchase_units'][0]['payee']['email_address'];
        }

        // Add NVP-specific fields with default values
        if (!isset($nvp_response['PENDINGREASON'])) {
            $nvp_response['PENDINGREASON'] = 'None';
        }
        if (!isset($nvp_response['REASONCODE'])) {
            $nvp_response['REASONCODE'] = 'None';
        }
        if (!isset($nvp_response['PROTECTIONELIGIBILITY'])) {
            $nvp_response['PROTECTIONELIGIBILITY'] = 'Eligible';
        }
        if (!isset($nvp_response['INSURANCEOPTIONSELECTED'])) {
            $nvp_response['INSURANCEOPTIONSELECTED'] = 'false';
        }
        if (!isset($nvp_response['SHIPPINGOPTIONISDEFAULT'])) {
            $nvp_response['SHIPPINGOPTIONISDEFAULT'] = 'false';
        }

        // Apply dual format: automatically add PAYMENTINFO_0_ prefix to all configured fields
        $nvp_response = $this->applyDualFormat($nvp_response, 'DoExpressCheckoutPayment');

        // Add PAYMENTINFO_0_ specific fields after dual format
        if (!isset($nvp_response['PAYMENTINFO_0_PROTECTIONELIGIBILITYTYPE'])) {
            $nvp_response['PAYMENTINFO_0_PROTECTIONELIGIBILITYTYPE'] = 'ItemNotReceivedEligible,UnauthorizedPaymentEligible';
        }
        if (!isset($nvp_response['PAYMENTINFO_0_SECUREMERCHANTACCOUNTID'])) {
            // This is usually the merchant's PayPal account ID, default to payee
            if (isset($orderResponse['purchase_units'][0]['payee']['merchant_id'])) {
                $nvp_response['PAYMENTINFO_0_SECUREMERCHANTACCOUNTID'] = $orderResponse['purchase_units'][0]['payee']['merchant_id'];
            }
        }
        $nvp_response['PAYMENTINFO_0_ERRORCODE'] = '0';
        $nvp_response['PAYMENTINFO_0_ACK'] = 'Success';

        return $nvp_response;
    }

    /**
     * Convert Order v2 Authorize response to DoAuthorization NVP response
     *
     * DoAuthorization has NO deprecated fields - never uses prefix
     *
     * @param array $orderResponse Order v2 authorization response
     * @return array NVP format response
     */
    // public function restToNvpDoAuthorizationResponse($orderResponse)
    // {
    //     $nvp_response = $this->initNvpResponse($orderResponse);

    //     // Map authorization information without prefix
    //     $this->mapAuthorizationToNVP($orderResponse, $nvp_response);

    //     // Map payee information without prefix
    //     if (isset($orderResponse['purchase_units'][0]['payee'])) {
    //         $nvp_response['SELLERPAYPALACCOUNTID'] = $orderResponse['purchase_units'][0]['payee']['email_address'];
    //     }

    //     return $nvp_response;
    // }

    /**

    /**
     * Convert RefundTransaction NVP params to RefundCapturedPayment v2 request
     *
     * @param array $nvpArray NVP parameters array
     * @return array RefundCapturedPayment v2 request structure
     */
    public function nvpToRestRefundCaptureRequest($nvpArray)
    {
        $refundRequest = array();

        // Partial refund: add amount
        if (isset($nvpArray['REFUNDTYPE']) && $nvpArray['REFUNDTYPE'] === 'Partial' && isset($nvpArray['AMT'])) {
            $refundRequest['amount'] = array(
                'value' => number_format((float)$nvpArray['AMT'], 2, '.', ''),
                'currency_code' => isset($nvpArray['CURRENCYCODE']) ? $nvpArray['CURRENCYCODE'] : 'USD'
            );
        }

        // Add note if provided
        if (isset($nvpArray['NOTE'])) {
            $refundRequest['note_to_payer'] = $nvpArray['NOTE'];
        }

        // Add invoice_id if provided
        if (isset($nvpArray['INVOICEID'])) {
            $refundRequest['invoice_id'] = $nvpArray['INVOICEID'];
        }

        return $refundRequest;
    }

    /**
     * Convert Refund v2 response to RefundTransaction NVP response
     */
    public function restToNvpRefundTransactionResponse($refundResponse, $amount)
    {
        if ($refundResponse && isset($refundResponse['id'])) {
            $grossRefundAmt = isset($refundResponse['amount']['value']) ? $refundResponse['amount']['value'] : $amount;
            $currencyCode = isset($refundResponse['amount']['currency_code']) ? $refundResponse['amount']['currency_code'] : 'USD';

            // Calculate fee refund and net refund amounts
            // NVP API logic:
            // - GROSSREFUNDAMT: Amount refunded to buyer
            // - FEEREFUNDAMT: Fee refunded to merchant by PayPal
            // - NETREFUNDAMT: Net amount deducted from merchant account = GROSS - FEEREFUND
            // Example: If original transaction was $100 with $3.70 fee
            //   - GROSSREFUNDAMT = $100.00 (refunded to buyer)
            //   - FEEREFUNDAMT = $3.40 (PayPal refunds ~92% of original fee)
            //   - NETREFUNDAMT = $96.60 (merchant pays $100 - $3.40 = $96.60)

            $feeRefundAmt = '0.00';
            $netRefundAmt = $grossRefundAmt;

            if (!isset($refundResponse['seller_payable_breakdown'])) {
                return array(
                    'ACK' => 'Failure',
                    'L_ERRORCODE0' => '10001',
                    'L_SHORTMESSAGE0' => 'Refund Error',
                    'L_LONGMESSAGE0' => 'Missing seller_payable_breakdown in refund response',
                    'L_SEVERITYCODE0' => 'Error'
                );
            }

            $breakdown = $refundResponse['seller_payable_breakdown'];

            // Get the PayPal fee (negative value for refunds)
            if (isset($breakdown['paypal_fee']['value'])) {
                // Fee is negative in API response, convert to positive
                $feeRefundAmt = number_format(abs(floatval($breakdown['paypal_fee']['value'])), 2, '.', '');
            }

            // Get net refund amount
            if (isset($breakdown['net_amount']['value'])) {
                $netRefundAmt = $breakdown['net_amount']['value'];
            } elseif (isset($breakdown['total_refunded_amount']['value'])) {
                $netRefundAmt = $breakdown['total_refunded_amount']['value'];
            } else {
                // Calculate: NET = GROSS - FEE_REFUND
                $netRefundAmt = number_format(floatval($grossRefundAmt) - floatval($feeRefundAmt), 2, '.', '');
            }

            // Map refund status
            $refundStatus = 'Instant';
            if (isset($refundResponse['status'])) {
                $status = strtoupper($refundResponse['status']);
                if ($status === 'COMPLETED') {
                    $refundStatus = 'Instant';
                } elseif ($status === 'PENDING') {
                    $refundStatus = 'Pending';
                } elseif ($status === 'FAILED') {
                    $refundStatus = 'Failed';
                } elseif ($status === 'CANCELLED') {
                    $refundStatus = 'Cancelled';
                }
            }

            return array(
                'ACK' => 'Success',
                'REFUNDTRANSACTIONID' => $refundResponse['id'],
                'FEEREFUNDAMT' => $feeRefundAmt,
                'GROSSREFUNDAMT' => $grossRefundAmt,
                'NETREFUNDAMT' => $netRefundAmt,
                'CURRENCYCODE' => $currencyCode,
                'TOTALREFUNDEDAMOUNT' => $grossRefundAmt,
                'REFUNDSTATUS' => $refundStatus,
                'PENDINGREASON' => 'None'
            );
        }

        return array(
            'ACK' => 'Failure',
            'L_ERRORCODE0' => '10001',
            'L_SHORTMESSAGE0' => 'Refund Error',
            'L_LONGMESSAGE0' => 'Invalid response from PayPal API',
            'L_SEVERITYCODE0' => 'Error'
        );
    }

    /**
     * Convert DoCapture NVP params to CaptureAuthorizedPayment v2 request
     */
    public function nvpToRestCaptureAuthorizedPaymentRequest($amount, $currency, $captureType, $invNum, $note, $softDescriptor = '')
    {
        $captureRequest = array(
            'amount' => array(
                'value' => $amount,
                'currency_code' => $currency
            ),
            'final_capture' => ($captureType === 'Complete')
        );

        if ($invNum) {
            $captureRequest['invoice_id'] = $invNum;
        }
        if ($note) {
            $captureRequest['note_to_payer'] = $note;
        }
        if ($softDescriptor) {
            $captureRequest['soft_descriptor'] = $softDescriptor;
        }

        return $captureRequest;
    }

    /**
     * Convert CaptureAuthorizedPayment v2 response to DoCapture NVP response
     *
     * @param array $captureResponse Capture API response
     * @param string $authorizationId Authorization ID (PARENTTRANSACTIONID)
     */
    public function restToNvpDoCaptureResponse($captureResponse, $authorizationId = '')
    {
        if ($captureResponse && isset($captureResponse['id'])) {
            // Map capture status to NVP PAYMENTSTATUS
            // REST API statuses: COMPLETED, PENDING, DECLINED, PARTIALLY_REFUNDED, REFUNDED
            // NVP API statuses: Completed, Pending, Failed, Refunded, Processed, etc.
            $captureStatus = isset($captureResponse['status']) ? strtoupper($captureResponse['status']) : 'COMPLETED';

            switch ($captureStatus) {
                case 'COMPLETED':
                    $paymentStatus = 'Completed';
                    break;
                case 'PENDING':
                    $paymentStatus = 'Pending';
                    break;
                case 'DECLINED':
                case 'FAILED':
                    $paymentStatus = 'Failed';
                    break;
                case 'REFUNDED':
                    $paymentStatus = 'Refunded';
                    break;
                case 'PARTIALLY_REFUNDED':
                    $paymentStatus = 'Completed'; // Still completed, just partially refunded
                    break;
                default:
                    $paymentStatus = 'Completed';
                    break;
            }

            // Determine PAYMENTTYPE from disbursement_mode or default
            $paymentType = 'instant';
            if (isset($captureResponse['disbursement_mode'])) {
                $paymentType = strtolower($captureResponse['disbursement_mode']) === 'delayed' ? 'echeck' : 'instant';
            }

            $nvpResponse = array(
                'ACK' => 'Success',
                'TRANSACTIONID' => $captureResponse['id'],
                'TRANSACTIONTYPE' => 'express-checkout',
                'PAYMENTSTATUS' => $paymentStatus,
                'PAYMENTTYPE' => $paymentType,
                'AMT' => isset($captureResponse['amount']['value']) ? $captureResponse['amount']['value'] : '0.00',
                'CURRENCYCODE' => isset($captureResponse['amount']['currency_code']) ? $captureResponse['amount']['currency_code'] : 'USD',
                'FEEAMT' => isset($captureResponse['seller_receivable_breakdown']['paypal_fee']['value']) ?
                           $captureResponse['seller_receivable_breakdown']['paypal_fee']['value'] : '0.00',
                'ORDERTIME' => isset($captureResponse['create_time']) ? $captureResponse['create_time'] : date('c'),
                'CORRELATIONID' => isset($captureResponse['debug_id']) ?
                                  $captureResponse['debug_id'] :
                                  ('corr_' . time() . rand(1000, 9999))
            );

            // Map settlement/exchange fields from seller_receivable_breakdown
            if (isset($captureResponse['seller_receivable_breakdown'])) {
                $breakdown = $captureResponse['seller_receivable_breakdown'];

                // SETTLEAMT + SETTLEAMTCURRENCYCODE
                if (isset($breakdown['receivable_amount']['value'])) {
                    $nvpResponse['SETTLEAMT'] = $breakdown['receivable_amount']['value'];
                }
                if (isset($breakdown['receivable_amount']['currency_code'])) {
                    $nvpResponse['SETTLEAMTCURRENCYCODE'] = $breakdown['receivable_amount']['currency_code'];
                }

                // EXCHANGERATE
                if (isset($breakdown['exchange_rate']['value'])) {
                    $nvpResponse['EXCHANGERATE'] = $breakdown['exchange_rate']['value'];
                }

                // SETTLEMENTFEEAMOUNT + SETTLEMENTFEECURRENCYCODE
                if (isset($breakdown['paypal_fee_in_receivable_currency']['value'])) {
                    $nvpResponse['SETTLEMENTFEEAMOUNT'] = $breakdown['paypal_fee_in_receivable_currency']['value'];
                }
                if (isset($breakdown['paypal_fee_in_receivable_currency']['currency_code'])) {
                    $nvpResponse['SETTLEMENTFEECURRENCYCODE'] = $breakdown['paypal_fee_in_receivable_currency']['currency_code'];
                }
            }

            // Add PARENTTRANSACTIONID (authorization ID)
            if ($authorizationId) {
                $nvpResponse['PARENTTRANSACTIONID'] = $authorizationId;
                $nvpResponse['AUTHORIZATIONID'] = $authorizationId;
            }

            // Add NVP-specific fields with default values
            $nvpResponse['PENDINGREASON'] = 'None';
            $nvpResponse['REASONCODE'] = 'None';
            $nvpResponse['SHIPPINGMETHOD'] = 'Default';

            // Map seller protection
            if (isset($captureResponse['seller_protection']['status'])) {
                $protection_status = strtoupper($captureResponse['seller_protection']['status']);

                if ($protection_status === 'ELIGIBLE') {
                    $nvpResponse['PROTECTIONELIGIBILITY'] = 'Eligible';
                } elseif ($protection_status === 'PARTIALLY_ELIGIBLE') {
                    $nvpResponse['PROTECTIONELIGIBILITY'] = 'PartiallyEligible';
                } elseif ($protection_status === 'NOT_ELIGIBLE') {
                    $nvpResponse['PROTECTIONELIGIBILITY'] = 'Ineligible';
                }
            } else {
                $nvpResponse['PROTECTIONELIGIBILITY'] = 'Eligible';
            }

            // Map seller_protection dispute_categories
            if (isset($captureResponse['seller_protection']['dispute_categories']) &&
                is_array($captureResponse['seller_protection']['dispute_categories'])) {
                $nvpResponse['PROTECTIONELIGIBILITYTYPE'] = implode(',', $captureResponse['seller_protection']['dispute_categories']);
            } else {
                $nvpResponse['PROTECTIONELIGIBILITYTYPE'] = 'ItemNotReceivedEligible,UnauthorizedPaymentEligible';
            }

            return $nvpResponse;
        }

        return array(
            'ACK' => 'Failure',
            'L_ERRORCODE0' => '10001',
            'L_SHORTMESSAGE0' => 'Capture Error',
            'L_LONGMESSAGE0' => 'Invalid response from PayPal API'
        );
    }

    /**
     * Convert DoReauthorization NVP params to Reauthorize v2 request
     */
    // public function nvpToRestReauthorizePaymentRequest($amount, $currency)
    // {
    //     return array(
    //         'amount' => array(
    //             'value' => $amount,
    //             'currency_code' => $currency
    //         )
    //     );
    // }

    /**
     * Convert Reauthorize v2 response to DoReauthorization NVP response
     */
    // public function restToNvpDoReauthorizationResponse($response)
    // {
    //     if ($response && isset($response['id'])) {
    //         return array(
    //             'ACK' => 'Success',
    //             'AUTHORIZATIONID' => $response['id'],
    //             'AMT' => isset($response['amount']['value']) ? $response['amount']['value'] : '0.00'
    //         );
    //     }

    //     return array(
    //         'ACK' => 'Failure',
    //         'L_ERRORCODE0' => '10001',
    //         'L_SHORTMESSAGE0' => 'Reauthorization Error',
    //         'L_LONGMESSAGE0' => 'Invalid response from PayPal API'
    //     );
    // }

    /**
     * Convert DoVoid response to NVP
     */
    public function restToNvpDoVoidResponse($txnID, $success = true)
    {
        if ($success) {
            return array(
                'ACK' => 'Success',
                'AUTHORIZATIONID' => $txnID
            );
        }

        return array(
            'ACK' => 'Failure',
            'L_ERRORCODE0' => '10001',
            'L_SHORTMESSAGE0' => 'Void Error',
            'L_LONGMESSAGE0' => 'Failed to void authorization'
        );
    }

    // ===== Helper Methods =====

    /**
     * Initialize standard NVP response fields
     *
     * @param array $orderResponse Order v2 response (optional)
     * @return array Base NVP response with common fields
     */
    private function initNvpResponse($orderResponse = null)
    {
        $nvp_response = array();

        // TOKEN → id
        if ($orderResponse && isset($orderResponse['id'])) {
            $nvp_response['TOKEN'] = $orderResponse['id'];
        }

        $nvp_response['ACK'] = 'Success';

        // TIMESTAMP → create_time or current time
        if ($orderResponse && isset($orderResponse['create_time'])) {
            $nvp_response['TIMESTAMP'] = $orderResponse['create_time'];
        } else {
            $nvp_response['TIMESTAMP'] = date('c');
        }

        // CORRELATIONID → debug_id or generated
        if ($orderResponse && isset($orderResponse['debug_id'])) {
            $nvp_response['CORRELATIONID'] = $orderResponse['debug_id'];
        } else {
            $nvp_response['CORRELATIONID'] = 'corr_' . time() . rand(1000, 9999);
        }

        $nvp_response['VERSION'] = '200';
        $nvp_response['BUILD'] = 'REST_API';
        return $nvp_response;
    }

    private function buildAmountBreakdown($nvpRequest, $currency_code)
    {
        $breakdown = array();

        // item_total
        if (isset($nvpRequest['ITEMAMT'])) {
            $breakdown['item_total'] = array(
                'currency_code' => $currency_code,
                'value' => number_format((float)$nvpRequest['ITEMAMT'], 2, '.', '')
            );
        }
        // shipping
        if (isset($nvpRequest['SHIPPINGAMT'])) {
            $breakdown['shipping'] = array(
                'currency_code' => $currency_code,
                'value' => number_format((float)$nvpRequest['SHIPPINGAMT'], 2, '.', '')
            );
        }
        // tax_total
        if (isset($nvpRequest['TAXAMT'])) {
            $breakdown['tax_total'] = array(
                'currency_code' => $currency_code,
                'value' => number_format((float)$nvpRequest['TAXAMT'], 2, '.', '')
            );
        }
        // handling
        if (isset($nvpRequest['HANDLINGAMT'])) {
            $breakdown['handling'] = array(
                'currency_code' => $currency_code,
                'value' => number_format((float)$nvpRequest['HANDLINGAMT'], 2, '.', '')
            );
        }

        // shipping_discount (NVP uses negative values, Order v2 uses positive)
        // Support both SHIPDISCAMT (official) and SHIPPINGDISCAMT (alias)
        $shippingDiscount = null;
        if (isset($nvpRequest['SHIPDISCAMT'])) {
            $shippingDiscount = (float)$nvpRequest['SHIPDISCAMT'];
        } elseif (isset($nvpRequest['SHIPPINGDISCAMT'])) {
            $shippingDiscount = (float)$nvpRequest['SHIPPINGDISCAMT'];
        }

        if ($shippingDiscount !== null && $shippingDiscount != 0) {
            $breakdown['shipping_discount'] = array(
                'currency_code' => $currency_code,
                'value' => number_format(abs($shippingDiscount), 2, '.', '')
            );
        }

        // insurance
        if (isset($nvpRequest['INSURANCEAMT'])) {
            $breakdown['insurance'] = array(
                'currency_code' => $currency_code,
                'value' => number_format((float)$nvpRequest['INSURANCEAMT'], 2, '.', '')
            );
        }

        // discount (generic discount, also uses negative in NVP, positive in Order v2)
        if (isset($nvpRequest['DISCOUNT'])) {
            $discount = (float)$nvpRequest['DISCOUNT'];
            if ($discount != 0) {
                $breakdown['discount'] = array(
                    'currency_code' => $currency_code,
                    'value' => number_format(abs($discount), 2, '.', '')
                );
            }
        }

        return $breakdown;
    }

    private function buildShippingAddress($nvpRequest)
    {
        $shipping = array();

        // shipping.name.full_name
        if (isset($nvpRequest['SHIPTONAME'])) {
            $shipping['name']['full_name'] = $nvpRequest['SHIPTONAME'];
        }

        // shipping.address
        $address = array();

        if (isset($nvpRequest['SHIPTOSTREET'])) {
            $address['address_line_1'] = $nvpRequest['SHIPTOSTREET'];
            // address_line_2: set to empty string first to clear old data, then override if provided
            $address['address_line_2'] = '';
        }

        if (isset($nvpRequest['SHIPTOSTREET2'])) {
            $address['address_line_2'] = $nvpRequest['SHIPTOSTREET2'];
        }

        if (isset($nvpRequest['SHIPTOCITY'])) {
            $address['admin_area_2'] = $nvpRequest['SHIPTOCITY'];
        }

        if (isset($nvpRequest['SHIPTOSTATE'])) {
            $address['admin_area_1'] = $nvpRequest['SHIPTOSTATE'];
        }

        if (isset($nvpRequest['SHIPTOZIP'])) {
            $address['postal_code'] = $nvpRequest['SHIPTOZIP'];
        }

        if (isset($nvpRequest['SHIPTOCOUNTRYCODE'])) {
            $address['country_code'] = $nvpRequest['SHIPTOCOUNTRYCODE'];
        } elseif (isset($nvpRequest['SHIPTOCOUNTRY'])) {
            $address['country_code'] = $nvpRequest['SHIPTOCOUNTRY'];
        }

        if (!empty($address)) {
            $shipping['address'] = $address;
        }

        // phone_number
        // Only set phone_number if SHIPTOPHONENUM is present and valid
        $formatted_phone = $this->formatPhoneNumber(isset($nvpRequest['SHIPTOPHONENUM']) ? $nvpRequest['SHIPTOPHONENUM'] : null);
        if ($formatted_phone) {
            $shipping['phone_number']['national_number'] = $formatted_phone;
        }

        return $shipping;
    }

    /**
     * Format phone number to E.164 national_number format:
     * - Removes all non-digit characters (e.g., +, -, spaces)
     * - Truncates to 14 digits maximum from the end (keeping the last 14 digits)
     *
     * Examples:
     * - "+1" -> "1"
     * - "+8617807263627" -> "8617807263627"
     * - "011862212345678" -> "11862212345678" (from end: keeps last 14)
     * - "8617807263627" -> "8617807263627"
     *
     * @param string|null $phone_number Raw phone number string from NVP (e.g., SHIPTOPHONENUM)
     * @return string|null Formatted national_number or null if invalid/empty
     */
    private function formatPhoneNumber($phone_number)
    {
        if (!$phone_number || trim($phone_number) === '') {
            return null;
        }

        // Remove all non-digit characters (including +, -, spaces, parentheses, etc.)
        $digits_only = preg_replace('/\D/', '', $phone_number);

        if (strlen($digits_only) === 0) {
            return null;
        }

        // Truncate to 14 digits from the end (E.164 max length)
        // This keeps the last 14 digits if the number is longer
        if (strlen($digits_only) > 14) {
            return substr($digits_only, -14);
        }

        return $digits_only;
    }

    private function buildItems($nvpRequest, $currency_code)
    {
        $items = array();
        $item_index = 0;
        $calculated_item_total = 0;
        $total_discount = 0;

        // Process items
        while (isset($nvpRequest["L_NAME$item_index"])) {
            $item = array();

            // Get item name
            if (isset($nvpRequest["L_NAME$item_index"])) {
                $item['name'] = $nvpRequest["L_NAME$item_index"];
            }

            // Get quantity
            $quantity = 1;
            if (isset($nvpRequest["L_QTY$item_index"])) {
                $quantity = (int)$nvpRequest["L_QTY$item_index"];
            }
            $item['quantity'] = (string)$quantity;

            // Get unit amount
            $unit_amount = 0;
            if (isset($nvpRequest["L_AMT$item_index"])) {
                $unit_amount = (float)$nvpRequest["L_AMT$item_index"];
            }

            // Handle negative amounts as discounts
            if ($unit_amount < 0) {
                $total_discount += abs($unit_amount * $quantity);
                $item_index++;
                continue;
            }

            $item['unit_amount'] = array(
                'currency_code' => $currency_code,
                'value' => number_format($unit_amount, 2, '.', '')
            );

            $calculated_item_total += round($unit_amount * $quantity, 2);

            // Get SKU
            if (isset($nvpRequest["L_NUMBER$item_index"])) {
                $item['sku'] = $nvpRequest["L_NUMBER$item_index"];
            }

            // Get description
            if (isset($nvpRequest["L_DESC$item_index"])) {
                $item['description'] = $nvpRequest["L_DESC$item_index"];
            }

            // NOTE: L_TAXAMT (item-level tax) is intentionally NOT mapped to item.tax.
            // In v2, when items have individual tax AND breakdown.tax_total exists,
            // PayPal enforces: tax_total = sum(qty * item.tax). To avoid this validation
            // complexity, we only migrate transaction-level TAXAMT → breakdown.tax_total.

            // Get category
            if (isset($nvpRequest["L_ITEMCATEGORY$item_index"])) {
                $category = strtoupper($nvpRequest["L_ITEMCATEGORY$item_index"]);
                // Map NVP category to REST API category
                if ($category === 'PHYSICAL') {
                    $item['category'] = 'PHYSICAL_GOODS';
                } elseif ($category === 'DIGITAL') {
                    $item['category'] = 'DIGITAL_GOODS';
                } elseif ($category === 'DONATION') {
                    $item['category'] = 'DONATION';
                } else {
                    // Pass through for other values or already correct format
                    $item['category'] = $category;
                }
            }

            if (!empty($item['name'])) {
                $items[] = $item;
            }
            $item_index++;
        }

        return array(
            'items' => $items,
            'calculated_item_total' => $calculated_item_total,
            'total_discount' => $total_discount
        );
    }

    private function buildPaypalPaymentSource($nvpRequest)
    {
        $returnUrl = isset($nvpRequest['RETURNURL']) ? $nvpRequest['RETURNURL'] : '';
        $cancelUrl = isset($nvpRequest['CANCELURL']) ? $nvpRequest['CANCELURL'] : '';

        $paypal_source = array();

        // experience_context
        $experience_context = array(
            'return_url' => $returnUrl,
            'cancel_url' => $cancelUrl
        );

        // brand_name
        if (isset($nvpRequest['BRANDNAME'])) {
            $experience_context['brand_name'] = $nvpRequest['BRANDNAME'];
        }

        // landing_page
        if (isset($nvpRequest['LANDINGPAGE'])) {
            $landing_page_value = strtolower($nvpRequest['LANDINGPAGE']);
            if ($landing_page_value === 'billing') {
                $experience_context['landing_page'] = 'GUEST_CHECKOUT';
            } elseif ($landing_page_value === 'login') {
                $experience_context['landing_page'] = 'LOGIN';
            } else {
                $experience_context['landing_page'] = 'NO_PREFERENCE';
            }
        }

        // shipping_preference
        if (isset($nvpRequest['ADDROVERRIDE'])) {
            if ($nvpRequest['ADDROVERRIDE'] == '1') {
                $experience_context['shipping_preference'] = 'SET_PROVIDED_ADDRESS';
            } else {
                $experience_context['shipping_preference'] = 'GET_FROM_FILE';
            }
        } elseif (isset($nvpRequest['NOSHIPPING'])) {
            if ($nvpRequest['NOSHIPPING'] == '1') {
                $experience_context['shipping_preference'] = 'NO_SHIPPING';
            } else {
                $experience_context['shipping_preference'] = 'GET_FROM_FILE';
            }
        }

        $paypal_source['experience_context'] = $experience_context;

        // email_address
        if (isset($nvpRequest['EMAIL'])) {
            $paypal_source['email_address'] = $nvpRequest['EMAIL'];
        }

        return $paypal_source;
    }

    /**
     * Convert NVP DoExpressCheckoutPayment request to Order v2 PATCH operations
     *
     * Strategy: Trust the NVP request directly, build complete patch operations including:
     * - /purchase_units/@reference_id=='default'/amount (with breakdown)
     * - /purchase_units/@reference_id=='default'/items
     * - /purchase_units/@reference_id=='default'/description
     *
     * Handles negative line items by converting them to discount field
     *
     * When NVP request doesn't provide breakdown fields (ITEMAMT, SHIPPINGAMT, etc.)
     * and doesn't include items, the existing order's breakdown is used as fallback.
     * This prevents ITEM_TOTAL_MISMATCH errors when the order already has items
     * from setExpressCheckout with a different item_total than the total AMT.
     *
     * @param array $nvpRequest NVP request array
     * @param array|null $existingOrder Existing order response from GET /v2/checkout/orders/{id} (optional)
     * @return array Array of patch operations
     */
    public function nvpToPatchOperations($nvpRequest, $existingOrder = null)
    {
        $patch_operations = array();

        $currency_code = isset($nvpRequest['CURRENCYCODE']) ? $nvpRequest['CURRENCYCODE'] : 'USD';
        $total_amount = isset($nvpRequest['AMT']) ? $nvpRequest['AMT'] : null;

        if ($total_amount === null) {
            return $patch_operations;  // No amount to patch
        }

        // Build items from NVP request (handles negative items as discount)
        $items_result = $this->buildItems($nvpRequest, $currency_code);

        // Build amount with breakdown
        $amount_data = array(
            'currency_code' => $currency_code,
            'value' => number_format((float)$total_amount, 2, '.', '')
        );

        $breakdown = array();

        // Add item_total and discount from buildItems
        if (!empty($items_result['items'])) {
            if ($items_result['calculated_item_total'] > 0) {
                $breakdown['item_total'] = array(
                    'currency_code' => $currency_code,
                    'value' => number_format($items_result['calculated_item_total'], 2, '.', '')
                );
            }
            if ($items_result['total_discount'] > 0) {
                $breakdown['discount'] = array(
                    'currency_code' => $currency_code,
                    'value' => number_format($items_result['total_discount'], 2, '.', '')
                );
            }
        }

        // Add other breakdown fields from NVP request
        // When buildItems converted negative items to discount, calculated_item_total
        // is the sum of positive items (matches the items we send). ITEMAMT from NVP
        // already includes the discount deduction. Using ITEMAMT as item_total + separate
        // discount would double-count and cause ITEM_TOTAL_MISMATCH (422).
        $nvpBreakdown = $this->buildAmountBreakdown($nvpRequest, $currency_code);
        if (isset($nvpBreakdown['item_total']) && $items_result['total_discount'] > 0) {
            unset($nvpBreakdown['item_total']);
        }
        $breakdown = array_merge($breakdown, $nvpBreakdown);

        // Fill in missing breakdown fields from existing order.
        // This handles both fully-empty and partial breakdown scenarios:
        //   - AMT-only patch: breakdown is empty → all fields from existing order
        //   - Partial breakdown (e.g. NVP has SHIPPINGAMT but no ITEMAMT):
        //     → item_total from existing order, shipping from NVP (already set)
        // NVP-provided values take precedence (isset check prevents override).
        if ($existingOrder !== null) {
            $existingBreakdown = isset($existingOrder['purchase_units'][0]['amount']['breakdown'])
                ? $existingOrder['purchase_units'][0]['amount']['breakdown']
                : null;

            if ($existingBreakdown) {
                foreach ($existingBreakdown as $key => $value) {
                    if (!isset($breakdown[$key])) {
                        $breakdown[$key] = $value;
                    }
                }
            }
        }

        // Final fallback: if still no breakdown (no existing order or empty breakdown),
        // set item_total = AMT as last resort.
        if (empty($breakdown)) {
            $breakdown['item_total'] = array(
                'currency_code' => $currency_code,
                'value' => number_format((float)$total_amount, 2, '.', '')
            );
        }

        if (!empty($breakdown)) {
            $amount_data['breakdown'] = $breakdown;
        }

        // Patch 1: Update amount
        $patch_operations[] = array(
            'op' => 'replace',
            'path' => "/purchase_units/@reference_id=='default'/amount",
            'value' => $amount_data
        );

        // Patch 2: Update items (if present)
        // Use 'add' op: acts as upsert — works whether items exist on order or not.
        // 'replace' would fail with 422 if SetEC didn't include items.
        if (!empty($items_result['items'])) {
            $patch_operations[] = array(
                'op' => 'add',
                'path' => "/purchase_units/@reference_id=='default'/items",
                'value' => $items_result['items']
            );
        }

        // Patch 3: Update description (if present)
        // Use 'add' op: acts as upsert — works whether description exists on order or not.
        // 'replace' would fail with 422 if SetEC didn't include DESC.
        if (isset($nvpRequest['DESC'])) {
            $patch_operations[] = array(
                'op' => 'add',
                'path' => "/purchase_units/@reference_id=='default'/description",
                'value' => $nvpRequest['DESC']
            );
        }

        // Patch 4: Update shipping sub-fields individually (if present)
        // Per PayPal's patchable attributes table, only shipping SUB-FIELDS are patchable:
        //   shipping.name, shipping.address, shipping.phone_number, shipping.type
        // The /shipping path itself is NOT patchable (returns NOT_PATCHABLE error).
        // Use 'add' op on each sub-field — acts as upsert per PayPal docs:
        //   works whether the sub-field exists or not.
        $shipping_data = $this->buildShippingAddress($nvpRequest);
        if (!empty($shipping_data)) {
            if (isset($shipping_data['name'])) {
                $patch_operations[] = array(
                    'op' => 'add',
                    'path' => "/purchase_units/@reference_id=='default'/shipping/name",
                    'value' => $shipping_data['name']
                );
            }
            if (isset($shipping_data['address'])) {
                $patch_operations[] = array(
                    'op' => 'add',
                    'path' => "/purchase_units/@reference_id=='default'/shipping/address",
                    'value' => $shipping_data['address']
                );
            }

        }

        // Patch 5: Update invoice_id (if present)
        // Use 'add' op: acts as upsert per RFC 6902 — works whether field exists or not
        if (isset($nvpRequest['INVNUM'])) {
            $patch_operations[] = array(
                'op' => 'add',
                'path' => "/purchase_units/@reference_id=='default'/invoice_id",
                'value' => $nvpRequest['INVNUM']
            );
        }

        // Patch 6: Update custom_id (if present)
        if (isset($nvpRequest['CUSTOM'])) {
            $patch_operations[] = array(
                'op' => 'add',
                'path' => "/purchase_units/@reference_id=='default'/custom_id",
                'value' => $nvpRequest['CUSTOM']
            );
        }

        // Patch 7: Update soft_descriptor (if present)
        // IMPORTANT: soft_descriptor only supports 'replace' and 'remove' in PayPal's
        // patchable attributes — it does NOT support 'add'. If SetEC didn't set
        // soft_descriptor and we send 'replace', the entire PATCH request fails
        // atomically (all other patches in the same request also fail).
        // Safety: only patch when existingOrder confirms the field already exists.
        // When existingOrder is null (not fetched), skip to avoid risking atomic failure.
        if (isset($nvpRequest['SOFTDESCRIPTOR'])) {
            $hasSoftDescriptor = ($existingOrder !== null)
                && isset($existingOrder['purchase_units'][0]['soft_descriptor']);
            if ($hasSoftDescriptor) {
                $patch_operations[] = array(
                    'op' => 'replace',
                    'path' => "/purchase_units/@reference_id=='default'/soft_descriptor",
                    'value' => $nvpRequest['SOFTDESCRIPTOR']
                );
            }
        }

        // Patch 8: Update intent (if PAYMENTACTION present in DoEC params)
        //
        // NVP PAYMENTACTION → REST intent mapping:
        //   'Authorization' → 'AUTHORIZE'
        //   'Sale' (or absent) → 'CAPTURE'
        //
        // Always patch intent when PAYMENTACTION is provided — let PayPal validate.
        // If the merchant sends an invalid direction (e.g. CAPTURE → AUTHORIZE),
        // PayPal will reject with a proper error, which is the correct behavior.
        if (isset($nvpRequest['PAYMENTACTION'])) {
            $newIntent = (strtolower(trim($nvpRequest['PAYMENTACTION'])) === 'authorization')
                ? 'AUTHORIZE'
                : 'CAPTURE';

            $patch_operations[] = array(
                'op'    => 'replace',
                'path'  => '/intent',
                'value' => $newIntent
            );
        }

        return $patch_operations;
    }

    private function mapOrderStatusToCheckoutStatus($orderStatus)
    {
        if (empty($orderStatus)) {
            return 'PaymentActionNotInitiated';
        }

        switch (strtoupper($orderStatus)) {
            case 'CREATED':
            case 'SAVED':
                return 'PaymentActionNotInitiated';
            case 'APPROVED':
            case 'PAYER_ACTION_REQUIRED':
                return 'PaymentActionInProgress';
            case 'COMPLETED':
                return 'PaymentActionCompleted';
            case 'VOIDED':
                return 'PaymentActionFailed';
            default:
                return 'PaymentActionNotInitiated';
        }
    }

    private function mapPayerInfo($payer, &$nvp_response, $paymentSource = null)
    {
        if (isset($payer['email_address'])) {
            $nvp_response['EMAIL'] = $payer['email_address'];
            $nvp_response['BUYERMARKETINGEMAIL'] = $payer['email_address'];
        }

        if (isset($payer['payer_id'])) {
            $nvp_response['PAYERID'] = $payer['payer_id'];
        }

        // Try to get account_status from payment_source.paypal first, then fall back to payer
        // Fix for blank_address issue: REST API v2 returns account_status in payment_source.paypal
        $accountStatus = '';
        if ($paymentSource && isset($paymentSource['paypal']['account_status'])) {
            $accountStatus = $paymentSource['paypal']['account_status'];
        } elseif (isset($payer['account_status'])) {
            $accountStatus = $payer['account_status'];
        }
        $nvp_response['PAYERSTATUS'] = $accountStatus;

        if (isset($payer['name']['given_name'])) {
            $nvp_response['FIRSTNAME'] = $payer['name']['given_name'];
        }
        if (isset($payer['name']['surname'])) {
            $nvp_response['LASTNAME'] = $payer['name']['surname'];
        }

        if (isset($payer['address']['country_code'])) {
            $nvp_response['COUNTRYCODE'] = $payer['address']['country_code'];
        }

        // Map payer phone number
        if (isset($payer['phone']['phone_number']['national_number'])) {
            $nvp_response['PHONENUM'] = $payer['phone']['phone_number']['national_number'];
        }

        // Map payer tax information
        if (isset($payer['tax_info']['tax_id_type'])) {
            $nvp_response['TAXIDTYPE'] = $payer['tax_info']['tax_id_type'];
        }
        if (isset($payer['tax_info']['tax_id'])) {
            $nvp_response['TAXID'] = $payer['tax_info']['tax_id'];
        }
    }

    private function mapPurchaseUnitToNVP($purchase_unit, &$nvp_response, $payer = null)
    {
        if (isset($purchase_unit['id'])) {
            $nvp_response['TRANSACTIONID'] = $purchase_unit['id'];
        }

        if (isset($purchase_unit['description'])) {
            $nvp_response['DESC'] = $purchase_unit['description'];
        }

        if (isset($purchase_unit['invoice_id'])) {
            $nvp_response['INVNUM'] = $purchase_unit['invoice_id'];
        }

        if (isset($purchase_unit['custom_id'])) {
            $nvp_response['CUSTOM'] = $purchase_unit['custom_id'];
        }

        // Extract discount from breakdown before mapping amount
        // This will be added as negative line item
        $discountAmount = null;
        if (isset($purchase_unit['amount']['breakdown']['discount']['value'])) {
            $discountValue = $purchase_unit['amount']['breakdown']['discount']['value'];
            if (floatval($discountValue) > 0) {
                $discountAmount = $discountValue;
            }
        }

        // Map amount information (sets ITEMAMT = item_total initially)
        if (isset($purchase_unit['amount'])) {
            $this->mapAmountToNVP($purchase_unit['amount'], $nvp_response, $discountAmount);
        }

        // Map shipping information
        if (isset($purchase_unit['shipping'])) {
            $this->mapShippingToNVP($purchase_unit['shipping'], $nvp_response, $payer);
        }
        if (!isset($nvp_response['SHIPTONAME']) && $payer !== null) {
            $firstName = isset($payer['name']['given_name']) ? trim($payer['name']['given_name']) : '';
            $lastName = isset($payer['name']['surname']) ? trim($payer['name']['surname']) : '';
            $fallbackName = trim($firstName . ' ' . $lastName);
            if ($fallbackName !== '') {
                $nvp_response['SHIPTONAME'] = $fallbackName;
            }
        }
        if (!isset($nvp_response['SHIPTOCOUNTRYCODE']) && $payer !== null && isset($payer['address']['country_code'])) {
            $nvp_response['SHIPTOCOUNTRYCODE'] = $payer['address']['country_code'];
            $nvp_response['SHIPTOCOUNTRY'] = $payer['address']['country_code'];
            $nvp_response['SHIPTOCOUNTRYNAME'] = $payer['address']['country_code'];
        }

        // Map items (includes discount as negative item)
        if (isset($purchase_unit['items'])) {
            $this->mapItemsToNVP($purchase_unit['items'], $nvp_response, $discountAmount);
        }

        // Recalculate ITEMAMT to match original NVP request
        // ITEMAMT should include discount (as negative item price)
        if (isset($nvp_response['ITEMAMT']) && $discountAmount !== null) {
            $original_itemamt = floatval($nvp_response['ITEMAMT']);
            $discount_value = floatval($discountAmount);

            // Subtract discount from item_total to get the actual ITEMAMT
            $corrected_itemamt = $original_itemamt - $discount_value;

            $nvp_response['ITEMAMT'] = number_format($corrected_itemamt, 2, '.', '');
        }
    }

    private function mapAmountToNVP($amount, &$nvp_response, $discountAmount = null)
    {
        if (isset($amount['value'])) {
            $nvp_response['AMT'] = $amount['value'];
        }

        if (isset($amount['currency_code'])) {
            $nvp_response['CURRENCYCODE'] = $amount['currency_code'];
        }

        // Always set default values for breakdown fields (NVP API behavior)
        // These will be overwritten if actual values exist in breakdown
        if (!isset($nvp_response['SHIPPINGAMT'])) {
            $nvp_response['SHIPPINGAMT'] = '0.00';
        }
        if (!isset($nvp_response['HANDLINGAMT'])) {
            $nvp_response['HANDLINGAMT'] = '0.00';
        }
        if (!isset($nvp_response['INSURANCEAMT'])) {
            $nvp_response['INSURANCEAMT'] = '0.00';
        }
        if (!isset($nvp_response['SHIPDISCAMT'])) {
            $nvp_response['SHIPDISCAMT'] = '0.00';
        }

        if (isset($amount['breakdown'])) {
            $breakdown = $amount['breakdown'];

            // Set ITEMAMT = item_total (will be recalculated later if discount exists)
            if (isset($breakdown['item_total']['value'])) {
                $nvp_response['ITEMAMT'] = $breakdown['item_total']['value'];
            }

            if (isset($breakdown['shipping']['value'])) {
                $nvp_response['SHIPPINGAMT'] = $breakdown['shipping']['value'];
            }

            if (isset($breakdown['tax_total']['value'])) {
                $nvp_response['TAXAMT'] = $breakdown['tax_total']['value'];
            }

            if (isset($breakdown['handling']['value'])) {
                $nvp_response['HANDLINGAMT'] = $breakdown['handling']['value'];
            }

            if (isset($breakdown['insurance']['value'])) {
                $nvp_response['INSURANCEAMT'] = $breakdown['insurance']['value'];
            }

            if (isset($breakdown['shipping_discount']['value'])) {
                // NVP API expects SHIPDISCAMT as negative value (discount reduces total)
                // REST API shipping_discount is positive, so negate it
                $discountValue = $breakdown['shipping_discount']['value'];
                $nvp_response['SHIPDISCAMT'] = '-' . ltrim($discountValue, '-');
            }
        }
    }

    private function mapShippingToNVP($shipping, &$nvp_response, $payer = null)
    {
        if (isset($shipping['name']['full_name'])) {
            $nvp_response['SHIPTONAME'] = $shipping['name']['full_name'];
        } elseif ($payer !== null) {
            $firstName = isset($payer['name']['given_name']) ? trim($payer['name']['given_name']) : '';
            $lastName = isset($payer['name']['surname']) ? trim($payer['name']['surname']) : '';
            $fallbackName = trim($firstName . ' ' . $lastName);
            if ($fallbackName !== '') {
                $nvp_response['SHIPTONAME'] = $fallbackName;
            }
        }

        if (isset($shipping['address'])) {
            $address = $shipping['address'];

            if (isset($address['address_line_1'])) {
                $nvp_response['SHIPTOSTREET'] = $address['address_line_1'];
            }

            if (isset($address['address_line_2'])) {
                $nvp_response['SHIPTOSTREET2'] = $address['address_line_2'];
            }

            if (isset($address['admin_area_2'])) {
                $nvp_response['SHIPTOCITY'] = $address['admin_area_2'];
            }

            if (isset($address['admin_area_1'])) {
                $nvp_response['SHIPTOSTATE'] = $address['admin_area_1'];
            }

            if (isset($address['postal_code'])) {
                $nvp_response['SHIPTOZIP'] = $address['postal_code'];
            }

            if (isset($address['country_code'])) {
                $nvp_response['SHIPTOCOUNTRYCODE'] = $address['country_code'];
                $nvp_response['SHIPTOCOUNTRY'] = $address['country_code'];
                $nvp_response['SHIPTOCOUNTRYNAME'] = $address['country_code'];
            }

            if (!isset($nvp_response['ADDRESSSTATUS'])) {
                $nvp_response['ADDRESSSTATUS'] = 'Confirmed';
            }
        }

        // Map shipping phone number
        if (isset($shipping['phone_number']['national_number'])) {
            $nvp_response['SHIPTOPHONENUM'] = $shipping['phone_number']['national_number'];
        }
    }

    private function mapItemsToNVP($items, &$nvp_response, $discountAmount = null)
    {
        $index = 0;
        foreach ($items as $item) {
            if (isset($item['name'])) {
                $nvp_response["L_NAME$index"] = $item['name'];

                // Add item dimension fields to match NVP API format
                // NVP API only includes these when line items are present
                $nvp_response["L_ITEMWEIGHTVALUE$index"] = '   0.00000';
                $nvp_response["L_ITEMLENGTHVALUE$index"] = '   0.00000';
                $nvp_response["L_ITEMWIDTHVALUE$index"] = '   0.00000';
                $nvp_response["L_ITEMHEIGHTVALUE$index"] = '   0.00000';
            }

            if (isset($item['unit_amount']['value'])) {
                $nvp_response["L_AMT$index"] = $item['unit_amount']['value'];
            }

            if (isset($item['quantity'])) {
                $nvp_response["L_QTY$index"] = $item['quantity'];
            }

            if (isset($item['sku'])) {
                $nvp_response["L_NUMBER$index"] = $item['sku'];
            }

            if (isset($item['description'])) {
                $nvp_response["L_DESC$index"] = $item['description'];
            }

            // NOTE: item tax is intentionally NOT mapped back to L_TAXAMT.
            // Only transaction-level tax_total is used to avoid v2 validation issues.

            // Map category
            if (isset($item['category'])) {
                $category = strtoupper($item['category']);
                // Map REST API category to NVP category
                if ($category === 'PHYSICAL_GOODS') {
                    $nvp_response["L_ITEMCATEGORY$index"] = 'Physical';
                } elseif ($category === 'DIGITAL_GOODS') {
                    $nvp_response["L_ITEMCATEGORY$index"] = 'Digital';
                } elseif ($category === 'DONATION') {
                    $nvp_response["L_ITEMCATEGORY$index"] = 'Donation';
                } else {
                    // Pass through for other values
                    $nvp_response["L_ITEMCATEGORY$index"] = $category;
                }
            }

            $index++;
        }

        // Add discount as a negative price item (NVP format compatibility)
        if ($discountAmount !== null) {
            $nvp_response["L_NAME$index"] = 'Discount';
            $nvp_response["L_DESC$index"] = 'v2 discount converted to nvp compatible item';
            $nvp_response["L_AMT$index"] = '-' . $discountAmount;
            $nvp_response["L_QTY$index"] = '1';

            // Add dimension fields for discount item too
            $nvp_response["L_ITEMWEIGHTVALUE$index"] = '   0.00000';
            $nvp_response["L_ITEMLENGTHVALUE$index"] = '   0.00000';
            $nvp_response["L_ITEMWIDTHVALUE$index"] = '   0.00000';
            $nvp_response["L_ITEMHEIGHTVALUE$index"] = '   0.00000';
        }
    }

    private function mapAuthorizationToNVP($orderResponse, &$nvp_response)
    {
        if (isset($orderResponse['purchase_units'][0]['payments']['authorizations'][0])) {
            $authorization = $orderResponse['purchase_units'][0]['payments']['authorizations'][0];

            $nvp_response['TRANSACTIONID'] = $authorization['id'];
            // Add PARENTTRANSACTIONID (order.id) - same as capture flow
            if (isset($orderResponse['id'])) {
                $nvp_response['PARENTTRANSACTIONID'] = $orderResponse['id'];
            }
            // NVP API returns 'expresscheckout' for DoExpressCheckoutPayment with Authorization, not 'authorization'
            $nvp_response['TRANSACTIONTYPE'] = 'expresscheckout';
            $nvp_response['PAYMENTTYPE'] = 'instant';

            $ordertime = isset($authorization['create_time']) ? $authorization['create_time'] : date('c');
            $nvp_response['ORDERTIME'] = $ordertime;

            if (isset($authorization['amount']['value'])) {
                $nvp_response['AMT'] = $authorization['amount']['value'];
            }

            if (isset($authorization['amount']['currency_code'])) {
                $nvp_response['CURRENCYCODE'] = $authorization['amount']['currency_code'];
            }

            $auth_status = isset($authorization['status']) ? strtoupper($authorization['status']) : 'CREATED';
            if ($auth_status === 'PENDING' || $auth_status === 'CREATED') {
                $nvp_response['PAYMENTSTATUS'] = 'Pending';
                $nvp_response['PENDINGREASON'] = 'authorization';
            } elseif ($auth_status === 'CAPTURED' || $auth_status === 'PARTIALLY_CAPTURED') {
                $nvp_response['PAYMENTSTATUS'] = 'Completed';
            } elseif ($auth_status === 'VOIDED') {
                $nvp_response['PAYMENTSTATUS'] = 'Voided';
            } elseif ($auth_status === 'DENIED') {
                $nvp_response['PAYMENTSTATUS'] = 'Denied';
            } else {
                // Default to Pending for unknown statuses (safer for authorization)
                $nvp_response['PAYMENTSTATUS'] = 'Pending';
                $nvp_response['PENDINGREASON'] = 'authorization';
            }

            // Add expiration time if present
            if (isset($authorization['expiration_time'])) {
                $nvp_response['AUTHORIZATIONEXPIRES'] = $authorization['expiration_time'];
            }

            // Map seller protection
            if (isset($authorization['seller_protection']['status'])) {
                $protection_status = strtoupper($authorization['seller_protection']['status']);
                if ($protection_status === 'ELIGIBLE') {
                    $nvp_response['PROTECTIONELIGIBILITY'] = 'Eligible';
                } elseif ($protection_status === 'PARTIALLY_ELIGIBLE') {
                    $nvp_response['PROTECTIONELIGIBILITY'] = 'PartiallyEligible';
                } elseif ($protection_status === 'NOT_ELIGIBLE') {
                    $nvp_response['PROTECTIONELIGIBILITY'] = 'Ineligible';
                }
            }

            // Map seller_protection dispute_categories
            if (isset($authorization['seller_protection']['dispute_categories']) &&
                is_array($authorization['seller_protection']['dispute_categories'])) {
                $nvp_response['PROTECTIONELIGIBILITYTYPE'] = implode(',', $authorization['seller_protection']['dispute_categories']);
            }
        }

        // Map purchase_units level information (amount breakdown, items, etc.)
        if (isset($orderResponse['purchase_units'][0])) {
            $purchase_unit = $orderResponse['purchase_units'][0];

            // Map amount breakdown (includes tax, shipping, etc.)
            if (isset($purchase_unit['amount']['breakdown'])) {
                $breakdown = $purchase_unit['amount']['breakdown'];

                // Map tax_total
                if (isset($breakdown['tax_total']['value'])) {
                    $nvp_response['TAXAMT'] = $breakdown['tax_total']['value'];
                }

                // Map shipping
                if (isset($breakdown['shipping']['value'])) {
                    $nvp_response['SHIPPINGAMT'] = $breakdown['shipping']['value'];
                }

                // Map handling
                if (isset($breakdown['handling']['value'])) {
                    $nvp_response['HANDLINGAMT'] = $breakdown['handling']['value'];
                }

                // Map insurance
                if (isset($breakdown['insurance']['value'])) {
                    $nvp_response['INSURANCEAMT'] = $breakdown['insurance']['value'];
                }

                // Map item_total
                if (isset($breakdown['item_total']['value'])) {
                    $nvp_response['ITEMAMT'] = $breakdown['item_total']['value'];
                }
            }

            // Map custom_id and invoice_id from purchase_unit
            if (isset($purchase_unit['custom_id'])) {
                $nvp_response['CUSTOM'] = $purchase_unit['custom_id'];
            }

            if (isset($purchase_unit['invoice_id'])) {
                $nvp_response['INVNUM'] = $purchase_unit['invoice_id'];
            }

            // Map description
            if (isset($purchase_unit['description'])) {
                $nvp_response['DESC'] = $purchase_unit['description'];
            }
        }
    }

    private function mapCaptureToNVP($orderResponse, &$nvp_response)
    {
        if (isset($orderResponse['purchase_units'][0]['payments']['captures'][0])) {
            $capture = $orderResponse['purchase_units'][0]['payments']['captures'][0];

            $nvp_response['TRANSACTIONID'] = $capture['id'];
            $nvp_response['TRANSACTIONTYPE'] = 'expresscheckout';

            // Determine PAYMENTTYPE from disbursement_mode or default
            $paymentType = 'instant';
            if (isset($capture['disbursement_mode'])) {
                $paymentType = strtolower($capture['disbursement_mode']) === 'delayed' ? 'echeck' : 'instant';
            }
            $nvp_response['PAYMENTTYPE'] = $paymentType;

            $ordertime = isset($capture['create_time']) ? $capture['create_time'] : date('c');
            $nvp_response['ORDERTIME'] = $ordertime;

            if (isset($capture['amount']['value'])) {
                $nvp_response['AMT'] = $capture['amount']['value'];
            }

            if (isset($capture['seller_receivable_breakdown']['paypal_fee']['value'])) {
                $nvp_response['FEEAMT'] = $capture['seller_receivable_breakdown']['paypal_fee']['value'];
            }

            if (isset($capture['amount']['currency_code'])) {
                $nvp_response['CURRENCYCODE'] = $capture['amount']['currency_code'];
            }

            $capture_status = isset($capture['status']) ? strtoupper($capture['status']) : 'COMPLETED';
            if ($capture_status === 'PENDING') {
                $nvp_response['PAYMENTSTATUS'] = 'Pending';
                $nvp_response['PENDINGREASON'] = 'paymentreview';
            } elseif ($capture_status === 'DECLINED' || $capture_status === 'FAILED') {
                $nvp_response['PAYMENTSTATUS'] = 'Failed';
            } elseif ($capture_status === 'REFUNDED') {
                $nvp_response['PAYMENTSTATUS'] = 'Refunded';
            } elseif ($capture_status === 'PARTIALLY_REFUNDED') {
                $nvp_response['PAYMENTSTATUS'] = 'PartiallyRefunded';
            } elseif ($capture_status === 'COMPLETED') {
                $nvp_response['PAYMENTSTATUS'] = 'Completed';
            } else {
                // Default to Completed for unknown statuses
                $nvp_response['PAYMENTSTATUS'] = 'Completed';
            }

            // Map exchange rate (for multi-currency transactions)
            if (isset($capture['seller_receivable_breakdown']['exchange_rate']['value'])) {
                $nvp_response['EXCHANGERATE'] = $capture['seller_receivable_breakdown']['exchange_rate']['value'];
            }

            // Map receivable amount (the amount credited to merchant's account after currency conversion)
            if (isset($capture['seller_receivable_breakdown']['receivable_amount']['value'])) {
                $nvp_response['SETTLEAMT'] = $capture['seller_receivable_breakdown']['receivable_amount']['value'];

                // Add SETTLEAMTCURRENCYCODE (same as receivable_amount currency)
                if (isset($capture['seller_receivable_breakdown']['receivable_amount']['currency_code'])) {
                    $nvp_response['SETTLEAMTCURRENCYCODE'] = $capture['seller_receivable_breakdown']['receivable_amount']['currency_code'];
                }
            }

            // Map PayPal fee in receivable/settlement currency
            if (isset($capture['seller_receivable_breakdown']['paypal_fee_in_receivable_currency']['value'])) {
                $nvp_response['SETTLEMENTFEEAMOUNT'] = $capture['seller_receivable_breakdown']['paypal_fee_in_receivable_currency']['value'];
            }
            if (isset($capture['seller_receivable_breakdown']['paypal_fee_in_receivable_currency']['currency_code'])) {
                $nvp_response['SETTLEMENTFEECURRENCYCODE'] = $capture['seller_receivable_breakdown']['paypal_fee_in_receivable_currency']['currency_code'];
            }

            // Map seller_protection
            if (isset($capture['seller_protection']['status'])) {
                $protection_status = strtoupper($capture['seller_protection']['status']);
                if ($protection_status === 'ELIGIBLE') {
                    $nvp_response['PROTECTIONELIGIBILITY'] = 'Eligible';
                } elseif ($protection_status === 'PARTIALLY_ELIGIBLE') {
                    $nvp_response['PROTECTIONELIGIBILITY'] = 'PartiallyEligible';
                } else {
                    $nvp_response['PROTECTIONELIGIBILITY'] = 'Ineligible';
                }
            } else {
                $nvp_response['PROTECTIONELIGIBILITY'] = 'Eligible';
            }
            if (isset($capture['seller_protection']['dispute_categories']) &&
                is_array($capture['seller_protection']['dispute_categories'])) {
                $nvp_response['PROTECTIONELIGIBILITYTYPE'] = implode(',', $capture['seller_protection']['dispute_categories']);
            } else {
                $nvp_response['PROTECTIONELIGIBILITYTYPE'] = 'ItemNotReceivedEligible,UnauthorizedPaymentEligible';
            }
        }

        // Map purchase_units level information (amount breakdown, etc.)
        // Consistent with mapAuthorizationToNVP behavior
        if (isset($orderResponse['purchase_units'][0])) {
            $purchase_unit = $orderResponse['purchase_units'][0];

            // Map amount breakdown (tax, shipping, handling, insurance, item_total)
            if (isset($purchase_unit['amount']['breakdown'])) {
                $breakdown = $purchase_unit['amount']['breakdown'];

                if (isset($breakdown['tax_total']['value'])) {
                    $nvp_response['TAXAMT'] = $breakdown['tax_total']['value'];
                }
                if (isset($breakdown['shipping']['value'])) {
                    $nvp_response['SHIPPINGAMT'] = $breakdown['shipping']['value'];
                }
                if (isset($breakdown['handling']['value'])) {
                    $nvp_response['HANDLINGAMT'] = $breakdown['handling']['value'];
                }
                if (isset($breakdown['insurance']['value'])) {
                    $nvp_response['INSURANCEAMT'] = $breakdown['insurance']['value'];
                }
                if (isset($breakdown['item_total']['value'])) {
                    $nvp_response['ITEMAMT'] = $breakdown['item_total']['value'];
                }
            }

            // Set PARENTTRANSACTIONID to order ID
            if (isset($orderResponse['id'])) {
                $nvp_response['PARENTTRANSACTIONID'] = $orderResponse['id'];
            }
        }
    }

    private function debugLog($function_name, $data)
    {
        if (!$this->debug) {
            return;
        }

        $log_file = $this->log_dir . 'paypal_nvp_converter_' . date('Y-m-d') . '.log';
        $log_line = date('Y-m-d H:i:s') . ' [' . $function_name . '] ' . json_encode($data) . "\n";
        file_put_contents($log_file, $log_line, FILE_APPEND | LOCK_EX);
    }
}
