<?php

trait HesabfaPaymentTrait
{
    public function getInvoiceNote($id_ppp)
    {
        $note = '';

        if (
            !Module::isInstalled('ssbpurchaseprocess')
            || !Module::isEnabled('ssbpurchaseprocess')
        ) {
            return $note;
        }

        $purchaseProcessModule = Module::getInstanceByName('ssbpurchaseprocess');
        if (
            !Validate::isLoadedObject($purchaseProcessModule)
            || !class_exists('PurchaseProcessFeatureValueModel')
            || !is_callable(array('PurchaseProcessFeatureValueModel', 'getProductFeaturesValue'))
        ) {
            return $note;
        }

        $features = PurchaseProcessFeatureValueModel::getProductFeaturesValue($id_ppp);
        if (!is_array($features)) {
            return $note;
        }

        foreach ($features as $feature) {
            if (!empty($feature['use_for_invoice_note'])) {
                $name = isset($feature['name']) ? (string) $feature['name'] : '';
                $value = isset($feature['value']) ? (string) $feature['value'] : '';
                $note .= $name . ': ' . $value . '
            ';
            }
        }

        return $note;
    }

    public function getPaymentMethodsName()
    {
        $payment_array = array();

        /*
         * Normal PrestaShop payment modules
         */
        $modules_list = Module::getPaymentModules();

        foreach ($modules_list as $module) {
            $module_obj = Module::getInstanceById((int) $module['id_module']);

            if (!Validate::isLoadedObject($module_obj)) {
                continue;
            }

            $moduleName = trim((string) $module_obj->name);
            $paymentName = $this->normalizePaymentName(
                $module_obj->displayName,
                $moduleName
            );

            if (empty($moduleName) || empty($paymentName)) {
                continue;
            }

            $payment_array[] = array(
                'name' => $paymentName,
                'module' => $moduleName,
                'id' => $this->getPaymentConfigName($moduleName, $paymentName),
            );
        }

        /*
         * Compatible with psy_paymenthelper methods
         */
        $paymentHelperModule = Module::getInstanceByName('psy_paymenthelper');

        if (
            Validate::isLoadedObject($paymentHelperModule)
            && method_exists($paymentHelperModule, 'getMethods')
        ) {
            $methods = $paymentHelperModule->getMethods(true);

            foreach ($methods as $key => $class) {
                if (!class_exists($class)) {
                    continue;
                }

                $method = new $class($paymentHelperModule);

                if (!method_exists($method, 'isActive') || !$method->isActive()) {
                    continue;
                }

                $displayName = null;

                $reflection = new ReflectionClass($method);

                if ($reflection->hasProperty('displayName')) {
                    $property = $reflection->getProperty('displayName');
                    $property->setAccessible(true);
                    $displayName = $property->getValue($method);
                }

                $moduleName = trim((string) $paymentHelperModule->name);
                $paymentName = $this->normalizePaymentName($displayName, $moduleName);

                if (empty($moduleName) || empty($paymentName)) {
                    continue;
                }

                $payment_array[] = array(
                    'name' => $paymentName,
                    'module' => $moduleName,
                    'id' => $this->getPaymentConfigName($moduleName, $paymentName),
                );
            }
        }

        /*
         * ssbpaymenthub owns multiple provider-level methods while PrestaShop
         * records the parent module name on the order. Replace its generic
         * module row with the provider catalog exposed by the hub.
         */
        $paymentHubMethods = $this->getSsbPaymentHubMethods();
        if (!empty($paymentHubMethods)) {
            $payment_array = array_values(array_filter(
                $payment_array,
                static function ($method) {
                    return empty($method['module'])
                        || (string) $method['module'] !== 'ssbpaymenthub';
                }
            ));

            foreach ($paymentHubMethods as $paymentHubMethod) {
                $payment_array[] = $paymentHubMethod;
            }
        }

        return $payment_array;
    }

    private function getSsbPaymentHubMethods()
    {
        try {
            $paymentHubModule = Module::getInstanceByName('ssbpaymenthub');
            if (
                !Validate::isLoadedObject($paymentHubModule)
                || !method_exists($paymentHubModule, 'getProviderPaymentMethods')
            ) {
                return array();
            }

            $methods = $paymentHubModule->getProviderPaymentMethods(false);
            if (!is_array($methods)) {
                return array();
            }

            $moduleName = trim((string) $paymentHubModule->name);
            if ($moduleName !== 'ssbpaymenthub') {
                return array();
            }
            $moduleDisplayName = $this->normalizePaymentName(
                isset($paymentHubModule->displayName) ? $paymentHubModule->displayName : '',
                $moduleName
            );
            if ($moduleDisplayName === '') {
                $moduleDisplayName = $moduleName;
            }

            $result = array();
            $seenCodes = array();

            foreach ($methods as $method) {
                if (!is_array($method)) {
                    continue;
                }

                $providerCode = isset($method['code'])
                    ? strtolower(trim((string) $method['code']))
                    : '';
                $providerName = $this->normalizePaymentName(
                    isset($method['name']) ? $method['name'] : '',
                    $moduleName
                );

                if (
                    !preg_match('/^[a-z0-9_-]{1,32}$/D', $providerCode)
                    || $providerName === ''
                    || isset($seenCodes[$providerCode])
                ) {
                    continue;
                }

                $seenCodes[$providerCode] = true;
                $result[] = array(
                    'name' => $providerName . ' (' . $moduleDisplayName . ')',
                    'provider_name' => $providerName,
                    'module' => $moduleName,
                    'gateway' => $providerCode,
                    'active' => !empty($method['active']),
                    'id' => $this->getProviderPaymentConfigName($moduleName, $providerCode),
                );
            }

            return $result;
        } catch (Throwable $e) {
            return array();
        }
    }

    private function getProviderPaymentConfigName($moduleName, $providerCode)
    {
        $moduleName = trim((string) $moduleName);
        $providerCode = strtolower(trim((string) $providerCode));

        if (
            $moduleName === ''
            || !preg_match('/^[a-z0-9_-]{1,32}$/D', $providerCode)
        ) {
            return '';
        }

        return $this->getPaymentConfigName($moduleName, '@provider:' . $providerCode);
    }

    private function getPaymentConfigName($moduleName, $paymentName)
    {
        $moduleName = trim((string) $moduleName);
        $paymentName = $this->normalizePaymentName($paymentName, $moduleName);

        return 'SSBHESABFA_PAYMENT_METHOD_' . md5($moduleName . '|' . $paymentName);
    }

    private function normalizePaymentName($paymentName, $moduleName = null)
    {
        $paymentName = trim((string) $paymentName);
        $moduleName = trim((string) $moduleName);

        if ($moduleName === 'psy_paymenthelper') {
            $paymentName = preg_replace('/^payment gateway\s*/i', '', $paymentName);
            $paymentName = trim($paymentName);
        }

        return $paymentName;
    }

    public function setOrder($id_order, $orderType = 0, $reference = null, $serials = null, $returnDate = null)
    {
        if (!HesabfaSecurity::isOperational() || !HesabfaLock::acquire('financial-order:' . (int)$id_order)) { return false; }
        try { return $this->setOrderUnlocked($id_order, $orderType, $reference, $serials, $returnDate); }
        finally { HesabfaOperationRepository::releaseOwned(); HesabfaLock::release('financial-order:' . (int)$id_order); }
    }

    private function setOrderUnlocked($id_order, $orderType = 0, $reference = null, $serials = null, $returnDate = null)
    {
        if (!isset($id_order)) {
            return false;
        }

        $number = $this->getInvoiceCodeByOrderId($id_order);

        //return if saleInvoice not set before
        if ($number == null && $orderType == 2) {
            return false;
        }

        $order = new Order($id_order);

        if ((int) $orderType === 2) {
            $result = $this->setInstallmentOrderReturn($order, (int) $number, $returnDate);
            if ($result !== null) {
                return $result;
            }
        }

        //set customer if not exists
        $contactCode = $this->getObjectId('customer', $order->id_customer);

        if ($contactCode == 0) {
            $this->setContact($order->id_customer);
            $this->setContactAddress($order->id_customer, $order->id_address_invoice);
        }

        // add Contact Address
        //ToDo: if customer define with export function, then need to set address
        if (Configuration::get('SSBHESABFA_CONTACT_ADDRESS_STATUS') == 2) {
            $this->setContactAddress($order->id_customer, $order->id_address_invoice);
        } elseif (Configuration::get('SSBHESABFA_CONTACT_ADDRESS_STATUS') == 3) {
            $this->setContactAddress($order->id_customer, $order->id_address_delivery);
        }

        // add product before insert invoice
        $items = array();
        $products = $order->getProducts();
        try {
            $websiteInstallmentPricing = $this->usesWebsiteInstallmentInvoicePricing($order, (int) $number);
        } catch (Throwable $e) {
            $this->normalizeHesabfaResponse((object) array('Success' => false, 'ErrorCode' => 'WEBSITE_INSTALLMENT_INVOICE_INVALID', 'ErrorMessage' => $e->getMessage()), 'invoiceSave', 'Order', $id_order);
            $this->addFollowUpIssue('website_installment_invoice_invalid', $e->getMessage(), 'Order', $id_order, null, 'ERROR');
            return false;
        }
        $installmentDetails = Module::isInstalled('wavendorpay')
            ? array_fill_keys(HesabfaPrestashopRepository::getInstallmentOrderDetailIds($id_order), true)
            : array();
        foreach ($products as $product) {
            $code = $this->getItemCodeByProductId($product['product_id'], $product['product_attribute_id']);
            if ($code == null) {
                $items[] = $product['product_id'];
            }
        }
        if (!empty($items)) {
            if (!$this->setItems($items)) {
                return false;
            }
        }

        //skip free shipping discount amount
        $order_total_discount = $this->getOrderPriceInHesabfaDefaultCurrency($order->total_discounts, $id_order);
        $shipping = $this->getOrderPriceInHesabfaDefaultCurrency($order->total_shipping_tax_incl, $id_order);

        if (HesabfaPrestashopRepository::orderHasFreeShippingCartRule($id_order)) {
            $order_total_discount = $this->getOrderPriceInHesabfaDefaultCurrency($order->total_discounts - $order->total_shipping_tax_incl, $id_order);
            $shipping = 0;
        }

        //calculate discount split
        $order_total_products = $this->getOrderPriceInHesabfaDefaultCurrency($order->total_products, $id_order);
        $split = 0;
        if ($order_total_discount > 0) {
            $split = $order_total_discount / $order_total_products;
        }

        //Splitting total discount to each item
        $i = 0;
        $note = array();
        $total_discounts = 0;
        foreach ($products as $key => $product) {
            $code = $this->getItemCodeByProductId($product['product_id'], $product['product_attribute_id']);

            //fix remaining discount amount on last item
            $array_key = array_keys($products);
            $installment = $websiteInstallmentPricing || isset($installmentDetails[(int) ($product['id_order_detail'] ?? $key)]);
            $basePrice = $installment ? $product['unit_price_tax_excl'] : $product['original_product_price'];
            $product_price = $this->getOrderPriceInHesabfaDefaultCurrency($basePrice, $id_order);

            if (end($array_key) == $key) {
                $discount = $order_total_discount - $total_discounts;
            } else {
                $discount = ($product_price * $split * $product['product_quantity']);
                $total_discounts += $discount;
            }

            $reduction_amount = $installment ? 0 : $this->getOrderPriceInHesabfaDefaultCurrency($product['original_product_price'] - $product['product_price'], $id_order);
            $discount += $reduction_amount * $product['product_quantity'];

            //fix if total discount greater than product price
            if ($discount > $product_price * $product['product_quantity']) {
                $discount = $product_price * $product['product_quantity'];
            }

            if ($discount < 0) {
                $discount = 0;
            }

            $item = array (
                'RowNumber' => $i,
                'ItemCode' => (int)$code,
                'Description' => mb_substr($product['product_name'], 0, 249),
                'Quantity' => (int)$product['product_quantity'],
                'UnitPrice' => (float)$product_price,
                'Discount' => (float)$discount,
                'Tax' => (float)$this->getOrderPriceInHesabfaDefaultCurrency(($product['unit_price_tax_incl'] - $product['unit_price_tax_excl']) * ($installment ? $product['product_quantity'] : 1), $id_order),
            );

            // compatibility with ssbserialorder module
            if (!empty($serials) && !empty($product['id_order_detail'])) {
                foreach ($serials as $serial) {
                    if ((int) $serial['id_order_detail'] !== (int) $product['id_order_detail']) {
                        continue;
                    }
            
                    $serialNumber = trim((string) $serial['serial_number']);
            
                    if ($serialNumber === '') {
                        break;
                    }
            
                    // $item['serialNumbers'] = array($serialNumber);
            
                    if (!empty($item['description'])) {
                        $item['description'] .= "\n";
                    } elseif (!empty($item['Description'])) {
                        $item['description'] = $item['Description'] . "\n";
                    } else {
                        $item['description'] = '';
                    }
            
                    $item['description'] .= sprintf(
                        $this->l('Serial number: %s'),
                        $serialNumber
                    );
            
                    // $note[] = sprintf(
                    //     $this->l('Product row %d serial number: %s'),
                    //     ((int) $item['RowNumber']) + 1,
                    //     $serialNumber
                    // );
            
                    break;
                }
            }
            // end compatibility with ssbserialorder module

            //compatibility with Ssbpurchaseprocess module
            if (Module::isInstalled('Ssbpurchaseprocess') && Module::isEnabled('Ssbpurchaseprocess')) {
                require_once (_PS_MODULE_DIR_ . 'ssbpurchaseprocess/ssbpurchaseprocess.php');

                $note[] = Ssbpurchaseprocess::getInvoiceNoteByProductPsID($product['product_id']);
            }
            //end with Ssbpurchaseprocess module

            $items[] = $item;
            $i++;
        }

        if ($order->total_wrapping_tax_excl > 0) {
            $items[] = array(
                'RowNumber' => $i + 1,
                'ItemCode' => Configuration::get('SSBHESABFA_ITEM_GIFT_WRAPPING_ID'),
                'Description' => $this->l('Gift wrapping Service'),
                'Quantity' => 1,
                'UnitPrice' => $this->getOrderPriceInHesabfaDefaultCurrency(($order->total_wrapping), $id_order),
                'Discount' => 0,
                'Tax' => $this->getOrderPriceInHesabfaDefaultCurrency(($order->total_wrapping_tax_incl - $order->total_wrapping_tax_excl), $id_order),
            );
        }

        switch ($orderType) {
            case 0:
                $date = $order->date_add;
                break;
            case 2:
                $date = $order->date_upd;
                break;
            default:
                $date = $order->date_add;
        }

        if ($reference === null) {
            $reference = Configuration::get('SSBHESABFA_INVOICE_REFERENCE_TYPE') ? $order->reference : $id_order;
        }

        $data = array (
            'Number' => $number,
            'InvoiceType' => $orderType,
            'ContactCode' => $this->getContactCodeByCustomerId($order->id_customer),
            'Date' => $date,
            'DueDate' => $date,
            'Reference' => $reference,
            'Status' => 2,
            'Tag' => json_encode(array('id_order' => $id_order)),
            'Freight' => $shipping,
            'SalesmanCode' => null,
            'project' => Configuration::get('SSBHESABFA_INVOICE_PROJECT'),
            'InvoiceItems' => $items,
            'Note' => empty($note) ? '' : implode(' - ', $note)
        );

        $salesmanCode = Configuration::get('SSBHESABFA_INVOICE_SALESMEN');
        if ($salesmanCode != false) {
            $data['SalesmanCode'] = $salesmanCode;
        }

        if ($websiteInstallmentPricing) {
            // Native payment fees may sit outside product lines. Include the actual
            // order surcharge once so a full gateway receipt cannot overpay the invoice.
            $lineTotal = (float) $data['Freight'];
            foreach ($items as $item) {
                $lineTotal += $item['UnitPrice'] * $item['Quantity'] - $item['Discount'] + $item['Tax'];
            }
            $expected = $this->getOrderPriceInHesabfaDefaultCurrency($order->total_paid_tax_incl, $id_order);
            $addition = round($expected - $lineTotal, 2);
            $nativeAddition = $this->getOrderPriceInHesabfaDefaultCurrency(
                $order->total_paid_tax_incl - $order->total_products_wt - $order->total_shipping_tax_incl
                - $order->total_wrapping_tax_incl + $order->total_discounts,
                $id_order
            );
            if (!is_finite($addition) || $addition < -0.01 || abs($addition - $nativeAddition) > 1) {
                $message = 'مبلغ فاکتور اقساطی با اقلام و افزایش مبلغ ثبت‌شده در سفارش برابر نیست.';
                $this->addFollowUpIssue('website_installment_invoice_invalid', $message, 'Order', $id_order, null, 'ERROR');
                return false;
            }
            if ($addition > 0) {
                $data['Others'] = array(array('Title' => 'افزایش مبلغ بابت پرداخت اقساطی', 'Amount' => $addition, 'Add' => true));
            }
        }

        // Delivery Manager invoices recognize freight income; actual carrier costs are separate journals.
        $grossFreight = HesabfaFreightPerson::managedCarrier((int)$order->id_carrier, (int)$order->id_shop);
        if ($grossFreight) { $data['FreightPersonCode'] = ''; }
        if (!$grossFreight && (int) $orderType === 0 && (float) $shipping > 0 && (int) $order->id_carrier > 0) {
            try {
                $carrier = new Carrier((int) $order->id_carrier);
                if (!Validate::isLoadedObject($carrier) || (int) $carrier->id_reference <= 0) {
                    throw new RuntimeException('The invoice carrier could not be resolved.');
                }
                $freightPersonCode = HesabfaFreightPerson::getCode((int) $carrier->id_reference, (int) $order->id_shop);
                if ($freightPersonCode !== '') {
                    $data['freightPersonCode'] = $freightPersonCode;
                }
            } catch (Exception $e) {
                $message = 'The carrier person code could not be read. Check the carrier mapping in Hesabfa Invoice Settings.';
                HesabfaApiResponse::normalize((object) array('Success' => false, 'ErrorCode' => 'FREIGHT_PERSON_CONFIGURATION_INVALID', 'ErrorMessage' => $message));
                self::addLegacyLog($message, 3, 'FREIGHT_PERSON_CONFIGURATION_INVALID', 'Order', $id_order, true);
                return false;
            }
        }

        $invoicePayloadHash = md5(json_encode($data));
        $invoiceOperationKey = $this->buildOperationKey('invoice_save', array($id_order, $orderType, $number ? $number : 'new', $invoicePayloadHash));
        $mappingType = $orderType == 2 ? 'returnOrder' : 'order';
        $operationObjectType = $orderType == 2 ? 'ReturnOrder' : 'Order';
        $existingMappingCode = HesabfaMappingRepository::getHesabfaCode($mappingType, $id_order);
        $completedOperation = $this->getCompletedOperation($invoiceOperationKey);

        if ($completedOperation) {
            $completedInvoiceNumber = isset($completedOperation['external_reference'])
                ? (int) $completedOperation['external_reference']
                : 0;
            $canRepairMissingMapping = $existingMappingCode === null && $completedInvoiceNumber > 0;

            if (
                $completedInvoiceNumber > 0
                && (int) $existingMappingCode === $completedInvoiceNumber
            ) {
                self::addModuleLog('Skipped duplicate Hesabfa invoice save operation.', 'INFO', null, $operationObjectType, $id_order);
                return true;
            }

            if (
                $canRepairMissingMapping
                && $this->persistInvoiceMapping($mappingType, $id_order, $completedInvoiceNumber)
            ) {
                $message = 'Repaired the missing local mapping for a completed Hesabfa invoice operation.';
                self::addModuleLog($message, 'INFO', null, $operationObjectType, $id_order);
                return true;
            }

            $msg = 'A completed Hesabfa invoice operation was found, but its local mapping could not be verified. Invoice number: ' . $completedInvoiceNumber;
            $errorCode = $existingMappingCode !== null
                ? 'INVOICE_MAPPING_CONFLICT'
                : ($completedInvoiceNumber > 0 ? 'INVOICE_MAPPING_SAVE_FAILED' : 'INVOICE_OPERATION_REFERENCE_MISSING');
            $this->finishOperation($invoiceOperationKey, 'failed', $msg, $completedInvoiceNumber ?: null);
            $this->addFollowUpIssue(
                'invoice_mapping_save_failed',
                $msg,
                $operationObjectType,
                $id_order,
                $invoiceOperationKey,
                'ERROR'
            );
            self::addLegacyLog(
                $msg,
                3,
                $errorCode,
                $operationObjectType,
                $id_order,
                true,
                array('hesabfa_code' => $completedInvoiceNumber ? (string) $completedInvoiceNumber : null)
            );

            if ($canRepairMissingMapping) {
                HesabfaApiResponse::normalize((object) array(
                    'Success' => true,
                    'Result' => (object) array('Number' => $completedInvoiceNumber),
                ));
            } else {
                HesabfaApiResponse::normalize((object) array(
                    'Success' => false,
                    'ErrorCode' => $errorCode,
                    'ErrorMessage' => $msg,
                ));
            }

            return false;
        }

        // A newly configured person changes the payload hash. Do not let that
        // turn a successful, locally unmapped invoice into another remote create.
        if ((int) $orderType === 0 && !$number) {
            $recovery = HesabfaOperationRepository::getSuccessfulInvoiceRecovery($operationObjectType, $id_order);
            if ($recovery['state'] !== 'none') {
                $message = 'A prior successful invoice operation could not be safely reconciled with the local mapping. Reconcile the existing Hesabfa invoice before creating another.';
                HesabfaApiResponse::normalize((object) array('Success' => false, 'ErrorCode' => 'INVOICE_MAPPING_RECONCILIATION_REQUIRED', 'ErrorMessage' => $message));
                $this->addFollowUpIssue('invoice_mapping_reconciliation_required', $message, $operationObjectType, $id_order, $invoiceOperationKey, 'ERROR');
                self::addLegacyLog($message, 3, 'INVOICE_MAPPING_RECONCILIATION_REQUIRED', $operationObjectType, $id_order, true);
                return false;
            }
        }

        if (!$this->startOperation($invoiceOperationKey, 'invoice_save', $operationObjectType, $id_order)) { return false; }
        $hesabfa = new HesabfaApi();
        $response = $this->normalizeHesabfaResponse($hesabfa->invoiceSave($data), 'invoiceSave', $operationObjectType, $id_order);
        if ($this->isHesabfaSuccess($response)) {
            $hesabfaInvoiceNumber = (int) $response->Result->Number;
            $mappingSaved = $this->persistInvoiceMapping($mappingType, $id_order, $hesabfaInvoiceNumber);

            if (!$mappingSaved) {
                $msg = 'Hesabfa invoice was saved, but the local invoice mapping could not be stored and verified. Invoice number: ' . $hesabfaInvoiceNumber;
                $this->finishOperation($invoiceOperationKey, 'failed', $msg, $hesabfaInvoiceNumber);
                $this->addFollowUpIssue(
                    'invoice_mapping_save_failed',
                    $msg,
                    $operationObjectType,
                    $id_order,
                    $invoiceOperationKey,
                    'ERROR'
                );
                self::addLegacyLog(
                    $msg,
                    3,
                    'INVOICE_MAPPING_SAVE_FAILED',
                    $operationObjectType,
                    $id_order,
                    true,
                    array('hesabfa_code' => (string) $hesabfaInvoiceNumber)
                );
                return false;
            }

            if ($orderType == 2) {
                $msg = $existingMappingCode === null
                    ? 'Hesabfa return sales invoice was added successfully. Invoice number: ' . $response->Result->Number
                    : 'Hesabfa return sales invoice was updated successfully. Invoice number: ' . $response->Result->Number;
                self::addLegacyLog($msg, 1, null, 'ReturnOrder', $id_order, true, array(
                    'hesabfa_code' => (string) $response->Result->Number,
                ));
            } else {
                $msg = $number == null
                    ? 'Hesabfa invoice was added successfully. Invoice number: ' . $response->Result->Number
                    : 'Hesabfa invoice was updated successfully. Invoice number: ' . $response->Result->Number;
                self::addLegacyLog($msg, 1, null, 'Order', $id_order, true, array(
                    'hesabfa_code' => (string) $response->Result->Number,
                ));
            }

            $this->finishOperation($invoiceOperationKey, 'success', 'Hesabfa invoice save operation completed successfully.', (int)$response->Result->Number);
            return true;
        } else {
            $msg = 'Failed to add or update the Hesabfa invoice. Details: ' . $this->getHesabfaErrorMessage($response);
            $this->finishOperation($invoiceOperationKey, 'failed', $msg, null);
            $this->addFollowUpIssue('invoice_save_failed', $msg, $orderType == 2 ? 'ReturnOrder' : 'Order', $id_order, $invoiceOperationKey, 'ERROR');
            self::addLegacyLog($msg, 2, HesabfaApiResponse::getErrorCode($response), 'Order', $id_order, true);
            return false;
        }
    }

    private function persistInvoiceMapping($mappingType, $idOrder, $hesabfaInvoiceNumber)
    {
        $mappingType = (string) $mappingType;
        $idOrder = (int) $idOrder;
        $hesabfaInvoiceNumber = (int) $hesabfaInvoiceNumber;

        if (
            !in_array($mappingType, array('order', 'returnOrder'), true)
            || $idOrder <= 0
            || $hesabfaInvoiceNumber <= 0
        ) {
            return false;
        }

        if (!HesabfaMappingRepository::upsert($mappingType, $idOrder, $hesabfaInvoiceNumber, 0)) {
            return false;
        }

        return HesabfaMappingRepository::getHesabfaCode($mappingType, $idOrder, 0) === $hesabfaInvoiceNumber;
    }

    public function setOrderPayment($id_order)
    {
        if (!HesabfaSecurity::isOperational() || !HesabfaLock::acquire('financial-order:' . (int)$id_order)) { return false; }
        try { return $this->setOrderPaymentUnlocked($id_order); }
        finally { HesabfaOperationRepository::releaseOwned(); HesabfaLock::release('financial-order:' . (int)$id_order); }
    }

    private function setOrderPaymentUnlocked($id_order)
    {
        if (!isset($id_order) || !(int) $id_order) {
            return false;
        }

        $id_order = (int) $id_order;

        $order = new Order($id_order);

        if (!Validate::isLoadedObject($order)) {
            HesabfaApiResponse::normalize((object) array(
                'Success' => false,
                'ErrorCode' => 'ORDER_NOT_FOUND',
                'ErrorMessage' => 'The PrestaShop order was not found.',
            ));
            return false;
        }

        $hesabfa = new HesabfaApi();
        $number = $this->getInvoiceCodeByOrderId($id_order);

        if (empty($number)) {
            $msg = 'Failed to register Hesabfa invoice payment: invoice number was not found.';
            $failureResponse = HesabfaApiResponse::normalize((object) array(
                'Success' => false,
                'ErrorCode' => 'INVOICE_MAPPING_NOT_FOUND',
                'ErrorMessage' => $msg,
            ));
            self::addLegacyLog($msg, 2, 'INVOICE_MAPPING_NOT_FOUND', 'Order', $id_order, true);
            $this->addFollowUpIssue('invoice_mapping_not_found_for_payment', $msg, 'Order', $id_order, null, 'ERROR');
            return false;
        }

        $payments = OrderPayment::getByOrderReference($order->reference);
        $hasFailure = false;
        $lastFailureResponse = null;

        foreach ($payments as $payment) {
            if ($payment->amount <= 0) {
                continue;
            }

            if ($payment->transaction_id == '') {
                $payment->transaction_id = 'None';
            }
            $paymentId = isset($payment->id) ? (int) $payment->id : md5($payment->payment_method . '|' . $payment->transaction_id . '|' . $payment->amount . '|' . $payment->date_add);
            $paymentOperationKey = $this->buildOperationKey('invoice_payment', array($id_order, $number, $paymentId, $payment->transaction_id));

            try {
                $paymentOperation = $this->getOperationByKey($paymentOperationKey);
                $plan = $this->getQestyarReceivablePlan($paymentOperation, $order, $payment, $number);
            } catch (Exception $e) {
                $lastFailureResponse = $this->normalizeHesabfaResponse((object) array(
                    'Success' => false,
                    'ErrorCode' => 'QESTYAR_RECEIVABLE_CONFIGURATION',
                    'ErrorMessage' => $e->getMessage(),
                ), 'qestyarReceivable', 'Order', $id_order);
                $this->addFollowUpIssue('qestyar_receivable_configuration', $e->getMessage(), 'Order', $id_order, $paymentOperationKey, 'ERROR');
                $hasFailure = true;
                continue;
            }
            if ($plan !== null) {
                $result = $this->registerQestyarReceivable($hesabfa, $id_order, $number, $paymentId, $paymentOperationKey, $plan);
                if (!$result['success']) {
                    $hasFailure = true;
                    $lastFailureResponse = $result['response'];
                }
                continue;
            }

            $paymentConfig = $this->getPaymentConfigByOrderPayment(
                $id_order,
                $payment->payment_method
            );

            if (!$paymentConfig || empty($paymentConfig['configuration_name'])) {
                $msg = 'Failed to register Hesabfa invoice payment: payment method configuration was not found.';
                $lastFailureResponse = HesabfaApiResponse::normalize((object) array(
                    'Success' => false,
                    'ErrorCode' => 'PAYMENT_METHOD_CONFIG_NOT_FOUND',
                    'ErrorMessage' => $msg,
                ));
                $hasFailure = true;
                self::addLegacyLog($msg, 2, 'PAYMENT_METHOD_CONFIG_NOT_FOUND', 'Order', $id_order, true);
                $this->addFollowUpIssue('payment_method_config_not_found', $msg, 'Order', $id_order, null, 'ERROR');
                continue;
            }

            $paymentConfigName = $paymentConfig['configuration_name'];
            $bank_code = isset($paymentConfig['bank_code']) ? $paymentConfig['bank_code'] : false;

            if ($bank_code == -1) {
                continue;
            }

            if ($bank_code === false || $bank_code === null || $bank_code === '') {
                $msg = 'Failed to register Hesabfa invoice payment: bank code is not defined.';
                $lastFailureResponse = HesabfaApiResponse::normalize((object) array(
                    'Success' => false,
                    'ErrorCode' => 'BANK_CODE_NOT_DEFINED',
                    'ErrorMessage' => $msg,
                ));
                $hasFailure = true;
                self::addLegacyLog($msg, 2, 'BANK_CODE_NOT_DEFINED', 'Order', $id_order, true);
                $this->addFollowUpIssue('payment_bank_code_not_defined', $msg, 'Order', $id_order, null, 'ERROR');
                continue;
            }

            $paidAmount = $this->getOrderPriceInHesabfaDefaultCurrency(
                $payment->amount,
                $id_order
            );

            try {
                $feeBreakdown = $this->getOrderPaymentFeeBreakdown(
                    $paymentConfigName,
                    $paidAmount,
                    $payment,
                    $order
                );
            } catch (Throwable $e) {
                $msg = 'The balance payment fee snapshot does not match its recorded receipt.';
                $lastFailureResponse = HesabfaApiResponse::normalize((object) array(
                    'Success' => false,
                    'ErrorCode' => 'BALANCE_PAYMENT_FEE_SNAPSHOT_INVALID',
                    'ErrorMessage' => $msg,
                ));
                $hasFailure = true;
                self::addLegacyLog($msg, 2, 'BALANCE_PAYMENT_FEE_SNAPSHOT_INVALID', 'Order', $id_order, true);
                $this->addFollowUpIssue('balance_payment_fee_snapshot_invalid', $msg, 'Order', $id_order, null, 'ERROR');
                continue;
            }

            /*
             * Main invoice payment:
             * - merchant pays fee: full paid amount + transaction fee
             * - customer pays fee: invoice base amount + transaction fee = 0
             */
            if (($paymentOperation['status'] ?? null) === 'success') {
                self::addModuleLog('Skipped duplicate Hesabfa invoice payment operation.', 'INFO', null, 'Order', $id_order);
            } else {
                if (!$this->startOperation($paymentOperationKey, 'invoice_payment', 'Order', $id_order)) { return false; }
                $response = $this->normalizeHesabfaResponse($hesabfa->invoiceSavePayment(
                    $number,
                    array('bankCode' => $bank_code),
                    $payment->date_add,
                    $feeBreakdown['invoice_payment_amount'],
                    $payment->transaction_id,
                    null,
                    $feeBreakdown['transaction_fee'],
                    Configuration::get('SSBHESABFA_INVOICE_PROJECT')
                ), 'invoiceSavePayment', 'Order', $id_order);

                if ($this->isHesabfaSuccess($response)) {
                    $msg = 'Hesabfa invoice payment was registered successfully.';
                    $this->finishOperation($paymentOperationKey, 'success', $msg, $number);
                    self::addModuleLog($msg, 'INFO', null, 'Order', $id_order);
                } else {
                    $msg = 'Failed to register Hesabfa invoice payment. Details: ' . $this->getHesabfaErrorMessage($response);
                    $this->finishOperation($paymentOperationKey, 'failed', $msg, null);
                    $this->addFollowUpIssue('invoice_payment_failed', $msg, 'Order', $id_order, $paymentOperationKey, 'ERROR');
                    $hasFailure = true;
                    $lastFailureResponse = $response;
                    continue;
                }
            }

            /*
             * Customer paid extra and merchant has profit:
             * Create accounting document:
             *   Debit: Bank
             *   Credit: Income account path
             */
            if (
                isset($feeBreakdown['income_amount'])
                && $feeBreakdown['income_amount'] > 0
                && !empty($feeBreakdown['income_account_path'])
            ) {
                $description = $this->renderTemplateText(Configuration::get('SSBHESABFA_FEE_INCOME_DOCUMENT_DESCRIPTION_TEMPLATE'), array(
                    'order_id' => (int) $id_order,
                    'order_reference' => (string) $order->reference,
                    'invoice_number' => (int) $number,
                    'transaction_number' => $payment->transaction_id,
                    'customer_charge_percent' => $feeBreakdown['customer_charge_percent'],
                    'fee_percent' => $feeBreakdown['fee_percent'],
                    'income_percent' => $feeBreakdown['income_percent'],
                ));

                $incomeOperationKey = $this->buildOperationKey('payment_fee_income_document', array($id_order, $number, $paymentId, $payment->transaction_id));
                if ($this->getCompletedOperation($incomeOperationKey)) {
                    self::addModuleLog('Skipped duplicate Hesabfa payment fee income document operation.', 'INFO', null, 'Order', $id_order);
                } else {
                    if (!$this->startOperation($incomeOperationKey, 'payment_fee_income_document', 'Order', $id_order)) { return false; }
                    $incomeResponse = $this->normalizeHesabfaResponse($this->savePaymentFeeIncomeDocument(
                        $bank_code,
                        $feeBreakdown['income_account_path'],
                        $feeBreakdown['income_contact_code'],
                        $payment->date_add,
                        $feeBreakdown['income_amount'],
                        $description,
                        Configuration::get('SSBHESABFA_INVOICE_PROJECT')
                    ), 'savePaymentFeeIncomeDocument', 'Order', $id_order);

                    if ($this->isHesabfaSuccess($incomeResponse)) {
                        $msg = 'Hesabfa payment fee income document was added successfully.';
                        $this->finishOperation($incomeOperationKey, 'success', $msg, null);
                        self::addModuleLog($msg, 'INFO', null, 'Order', $id_order);
                    } else {
                        $msg = 'Failed to add the Hesabfa payment fee income document. Details: ' . $this->getHesabfaErrorMessage($incomeResponse);
                        $this->finishOperation($incomeOperationKey, 'failed', $msg, null);
                        $this->addFollowUpIssue('payment_fee_income_document_failed', $msg, 'Order', $id_order, $incomeOperationKey, 'ERROR');
                        $hasFailure = true;
                        $lastFailureResponse = $incomeResponse;
                    }
                }
            } elseif (
                isset($feeBreakdown['income_amount'])
                && $feeBreakdown['income_amount'] > 0
                && empty($feeBreakdown['income_account_path'])
            ) {
                $msg = 'Payment fee income was detected, but the income account path is not defined.';
                $lastFailureResponse = HesabfaApiResponse::normalize((object) array(
                    'Success' => false,
                    'ErrorCode' => 'FEE_INCOME_ACCOUNT_PATH_MISSING',
                    'ErrorMessage' => $msg,
                ));
                $hasFailure = true;
                self::addLegacyLog($msg, 2, 'FEE_INCOME_ACCOUNT_PATH_MISSING', 'Order', $id_order, true);
                $this->addFollowUpIssue('payment_fee_income_account_path_missing', $msg, 'Order', $id_order, null, 'ERROR');
            }

            if ($feeBreakdown['expense_amount'] > 0) {
                $expenseOperationKey = $this->buildOperationKey('payment_fee_expense_document', array($id_order, $number, $paymentId, $payment->transaction_id));
                $expenseDescription = $this->getPaymentFeeExpenseDescription(false, $feeBreakdown, array(
                    'order_id' => $id_order, 'order_reference' => $order->reference,
                    'invoice_number' => $number, 'transaction_number' => $payment->transaction_id,
                ));
                $expenseResult = $this->registerPaymentFeeExpenseDocument(
                    $expenseOperationKey, 'payment_fee_expense_document', 'Order', $id_order,
                    $bank_code, $feeBreakdown, $payment->date_add, $payment->transaction_id, $expenseDescription
                );
                if (!$expenseResult['success']) {
                    $hasFailure = true;
                    $lastFailureResponse = $expenseResult['response'];
                }
            }
        }

        if ($hasFailure) {
            if ($lastFailureResponse !== null) {
                HesabfaApiResponse::normalize($lastFailureResponse);
            }
            return false;
        }

        return true;
    }

    private function getQestyarReceivableFirstPayment($configurationName)
    {
        $firstPayment = Configuration::get($configurationName . '_QESTYAR_RECEIVABLE_FROM_PAYMENT');
        if ($firstPayment === false) {
            // Inherit the 2.3.48 setting until the gateway is configured independently.
            $firstPayment = Configuration::get('SSBHESABFA_QESTYAR_RECEIVABLE_FROM_PAYMENT');
        }

        return max(0, (int) $firstPayment);
    }

    private function usesQestyarReceivables($configurationName, $paymentId)
    {
        if ($configurationName === '') {
            return false;
        }

        $firstPayment = $this->getQestyarReceivableFirstPayment($configurationName);

        return $firstPayment > 0 && $paymentId >= $firstPayment;
    }

    private function usesWebsiteInstallmentInvoicePricing($order, $invoice)
    {
        $module = (string) ($order->module ?? '');
        if ($module === '') {
            return false;
        }
        if ($module !== 'ssbpaymenthub') {
            $configuration = $this->getPaymentConfigByOrderPayment((int) $order->id, $order->payment);
            if ($this->getQestyarReceivableFirstPayment($configuration['configuration_name'] ?? '') <= 0) {
                return false;
            }
        }
        foreach (OrderPayment::getByOrderReference($order->reference) as $payment) {
            if ((float) $payment->amount <= 0 || empty($payment->transaction_id)) {
                continue;
            }
            $key = $this->buildOperationKey('invoice_payment', array($order->id, $invoice, $payment->id, $payment->transaction_id));
            if ($this->getQestyarReceivablePlan($this->getOperationByKey($key), $order, $payment, $invoice) !== null) {
                return true;
            }
        }
        return false;
    }

    private function getQestyarReceivablePlan($operation, $order, $payment, $invoice)
    {
        if (!empty($operation['payment_plan'])) {
            $plan = json_decode($operation['payment_plan'], true);
            if (!isset($plan['receivable'], $plan['expense'], $plan['amount'], $plan['fee'], $plan['date'], $plan['reference'], $plan['currency'], $plan['project'])
                || (array_key_exists('contact_code', $plan) && (!is_string($plan['contact_code']) || empty($plan['contact_code'])))) {
                throw new RuntimeException('The saved Qestyar payment plan is invalid.');
            }
            return $plan;
        }

        $paymentId = (int) ($payment->id ?? 0);
        if ($operation || $paymentId < 1 || $payment->transaction_id === 'None') {
            return null;
        }

        $module = (string) $order->module;
        $gatewayPrefix = $module . ':';
        $methods = Module::isInstalled('wavendorpay') ? array_values(array_filter(
            HesabfaPrestashopRepository::getInstallmentPaymentModules((int) $order->id),
            static function ($method) use ($module, $gatewayPrefix) {
                return $method === $module || strpos($method, $gatewayPrefix) === 0;
            }
        )) : array();

        $fullOrderPayment = abs((float) $order->total_paid_tax_incl - (float) $payment->amount) <= 0.01;
        if ($module === 'ssbpaymenthub') {
            $provider = HesabfaPrestashopRepository::getVerifiedCheckoutProvider($order, $payment);
            $configurationName = $this->getProviderPaymentConfigName($module, $provider);
            if ($provider === '' || ($methods && $fullOrderPayment && !in_array($gatewayPrefix . $provider, $methods, true))) {
                if ($fullOrderPayment) {
                    $this->checkQestyarGatewayMismatch($configurationName, $methods, $order, $payment);
                }
                // A configured credit receipt needs an exact verified checkout transaction.
                // Never infer its target from a mutable gateway title or fall back to a bank.
                $configuration = $this->getPaymentConfigByOrderPayment((int) $order->id, $payment->payment_method);
                if ($this->usesQestyarReceivables($configuration['configuration_name'] ?? '', $paymentId)) {
                    throw new RuntimeException('The confirmed website payment could not be matched to its gateway.');
                }
                return null;
            }
        } else {
            // Other payment modules record the confirmed gateway on the original full order payment.
            if (($methods && count($methods) !== 1) || !$fullOrderPayment) {
                return null;
            }
            $configuration = $this->getPaymentConfigByOrderPayment((int) $order->id, $payment->payment_method);
            $configurationName = $configuration['configuration_name'] ?? '';
        }

        if (!$this->usesQestyarReceivables($configurationName, $paymentId)) {
            return null;
        }
        if (!$methods && Configuration::get($configurationName . '_QESTYAR_RECEIVABLE_FROM_PAYMENT') === false
            && ($module !== 'ssbpaymenthub' || !in_array($provider, array('digipay', 'tara', 'technopay'), true))) {
            // The old global installment switch must not opt ordinary bank gateways in.
            return null;
        }

        $contactCode = HesabfaFreightPerson::normalizeCode((string) Configuration::get($configurationName . '_RECEIVABLE_CONTACT_CODE'));
        if ($contactCode === '') {
            throw new RuntimeException('Set the Hesabfa contact code for this installment gateway.');
        }
        $expense = trim((string) Configuration::get($configurationName . '_EXPENSE_ACCOUNT_PATH'));
        $amount = round($this->getOrderPriceInHesabfaDefaultCurrency($payment->amount, (int) $order->id), 2);
        $fee = round($this->getPaymentTransactionFee($configurationName, $amount), 2);
        if ($fee > 0 && ($expense === '' || $this->isQestyarReceivableAccountPath($expense))) {
            throw new RuntimeException('Set a separate fee expense account path for this installment gateway.');
        }

        $currency = new Currency(Configuration::get('SSBHESABFA_HESABFA_DEFAULT_CURRENCY'));
        if ((int) $payment->id_currency !== (int) $order->id_currency
            || empty($currency->iso_code) || !is_finite($amount) || !is_finite($fee)
            || $amount <= 0 || $fee < 0 || $fee > $amount) {
            throw new RuntimeException('The Qestyar receipt amount, fee or currency is invalid.');
        }

        return array(
            'receivable' => self::HESABFA_QESTYAR_RECEIVABLE_ACCOUNT_PATH,
            'contact_code' => $contactCode,
            'fee_description' => sprintf('کارمزد درگاه پرداخت بابت سفارش %d، فاکتور %d', $order->id, $invoice),
            'expense' => $expense,
            'amount' => $amount,
            'fee' => $fee,
            'date' => $payment->date_add,
            'reference' => $payment->transaction_id,
            'currency' => $currency->iso_code,
            'project' => (string) Configuration::get('SSBHESABFA_INVOICE_PROJECT'),
        );
    }

    private function isQestyarReceivableAccountPath($path)
    {
        $pattern = '/[\s\p{Z}\x{200C}]+/u';
        $path = preg_replace($pattern, '', $path);
        $receivable = preg_replace($pattern, '', self::HESABFA_QESTYAR_RECEIVABLE_ACCOUNT_PATH);

        return $path === $receivable || $path === 'حسابها:' . $receivable;
    }

    private function checkQestyarGatewayMismatch($verifiedConfigurationName, array $methods, $order, $payment)
    {
        $candidates = array($verifiedConfigurationName);
        foreach ($methods as $method) {
            if ($method === 'ssbpaymenthub') {
                $configuration = $this->getPaymentConfigByOrderPayment((int) $order->id, $payment->payment_method);
                $candidates[] = $configuration['configuration_name'] ?? '';
            } else {
                $candidates[] = $this->getProviderPaymentConfigName('ssbpaymenthub', substr($method, strlen('ssbpaymenthub:')));
            }
        }

        foreach ($candidates as $configurationName) {
            if ($this->usesQestyarReceivables($configurationName, (int) $payment->id)) {
                throw new RuntimeException('The confirmed checkout transaction does not match the Qestyar gateway on the order.');
            }
        }
    }

    private function registerQestyarReceivable($hesabfa, $idOrder, $invoice, $paymentId, $operationKey, array $plan)
    {
        if (!$this->getCompletedOperation($operationKey)) {
            if (!$this->startOperation($operationKey, 'invoice_payment', 'Order', $idOrder, $plan)) {
                return array('success' => false, 'response' => null);
            }

            $target = array('accountPath' => $plan['receivable']);
            if (isset($plan['contact_code'])) {
                $target['contactCode'] = $plan['contact_code'];
            }
            $response = $this->normalizeHesabfaResponse($hesabfa->invoiceSavePayment(
                $invoice,
                $target,
                $plan['date'],
                $plan['amount'],
                $plan['reference'],
                null,
                0,
                $plan['project']
            ), 'qestyarInvoiceSavePayment', 'Order', $idOrder);

            if (!$this->isHesabfaSuccess($response)) {
                $message = 'Failed to register the Qestyar invoice receipt: ' . $this->getHesabfaErrorMessage($response);
                $this->finishOperation($operationKey, 'failed', $message);
                $this->addFollowUpIssue('invoice_payment_failed', $message, 'Order', $idOrder, $operationKey, 'ERROR');
                return array('success' => false, 'response' => $response);
            }

            $number = (int) ($response->Result->Number ?? 0);
            if ($number <= 0) {
                $message = 'Verify the Qestyar receipt in Hesabfa before retrying; the response did not include its number.';
                $this->finishOperation($operationKey, 'needs_attention', $message);
                $this->addFollowUpIssue('qestyar_receipt_number_missing', $message, 'Order', $idOrder, $operationKey, 'ERROR');
                return array('success' => false, 'response' => null);
            }
            if (!$this->finishOperation($operationKey, 'success', 'Qestyar receipt registered.', $number)) {
                return array('success' => false, 'response' => null);
            }
        }

        if ($plan['fee'] <= 0) {
            return array('success' => true, 'response' => null);
        }

        $type = 'payment_fee_expense_document';
        $feeKey = $this->buildOperationKey($type, array($idOrder, $invoice, $paymentId, $plan['reference']));
        // Legacy plans must reproduce the payload associated with their request ID.
        $description = $plan['fee_description'] ?? ('Qestyar gateway fee - order ' . $idOrder . ' - invoice ' . $invoice);
        return $this->registerPaymentFeeExpenseDocument(
            $feeKey, $type, 'Order', $idOrder, null,
            array(
                'expense_account_path' => $plan['expense'],
                'expense_amount' => $plan['fee'],
                'receivable_account_path' => $plan['receivable'],
                'receivable_contact_code' => $plan['contact_code'] ?? null,
                'currency' => $plan['currency'],
                'project' => $plan['project'],
            ),
            $plan['date'], $plan['reference'], $description
        );
    }

    private function getManualGatewayAccountingMethod($configuration)
    {
        $method = Configuration::get($configuration . '_MANUAL_ACCOUNTING_METHOD');
        if ($method === false || $method === '') {
            // Manual receipts are independent of the website checkout method.
            return 'net_income';
        }
        if (!in_array($method, array('net_income', 'gross_expense'), true)) {
            throw new InvalidArgumentException($this->l('Select a valid manual gateway accounting method.'));
        }
        return $method;
    }

    private function usesManualGatewayContact($configuration)
    {
        return Configuration::get($configuration . '_MANUAL_ACCOUNTING_METHOD') !== false
            || trim((string) Configuration::get($configuration . '_RECEIVABLE_CONTACT_CODE')) !== ''
            || $this->getQestyarReceivableFirstPayment($configuration) > 0;
    }

    private function getManualGatewayPaymentMethodOptions()
    {
        $options = array();

        foreach ($this->getPaymentMethodsName() as $item) {
            $paymentConfigName = $item['id'];

            $receivable = $this->usesManualGatewayContact($paymentConfigName);
            if ($receivable && trim((string) Configuration::get($paymentConfigName . '_RECEIVABLE_CONTACT_CODE')) === '') {
                continue;
            }
            if (!$receivable && Configuration::get($paymentConfigName . '_FEE_TYPE') !== 'percent') {
                continue;
            }

            $bankCode = Configuration::get($paymentConfigName);

            if (!$receivable && ($bankCode === false || $bankCode === null || $bankCode === '' || (int) $bankCode <= 0)) {
                continue;
            }

            $feePercent = (float) Configuration::get($paymentConfigName . '_FEE_PERCENT');
            $customerChargePercent = (float) Configuration::get($paymentConfigName . '_CUSTOMER_CHARGE_PERCENT');

            $label = $item['name'] . ' - ' . $this->l('Fee percent') . ': ' . $feePercent . '%';

            if ($receivable) {
                $label .= ' - ' . ($this->getManualGatewayAccountingMethod($paymentConfigName) === 'net_income'
                    ? $this->l('Gateway contact: base receipt and net fee income')
                    : $this->l('Gateway contact: full receipt and fee expense'));
            } elseif ($customerChargePercent > 0) {
                $label .= ' - ' . $this->l('Customer extra charge percent') . ': ' . $customerChargePercent . '%';
            }

            $options[] = array(
                'id_option' => $paymentConfigName,
                'name' => $label,
            );
        }

        return $options;
    }

    private function normalizeManualAmount($amount)
    {
        $amount = trim((string) $amount);
        $amount = str_replace(array(',', '\xD9\xAC', '\xD8\x8C', ' '), array('', '', '', ''), $amount);
        $amount = str_replace('\xD9\xAB', '.', $amount);

        return (float) $amount;
    }

    private function processManualGatewayPayment()
    {
        $invoiceNumber = (int) Tools::getValue('SSBHESABFA_MANUAL_INVOICE_NUMBER');
        if ($invoiceNumber <= 0) {
            return $this->processManualGatewayPaymentUnlocked();
        }
        $lockName = 'ssbhesabfa_manual:' . sha1(_DB_NAME_ . ':' . $invoiceNumber);
        $db = Db::getInstance();
        if ((int) $db->getValue("SELECT GET_LOCK('" . $lockName . "', 0)", false) !== 1) {
            return array('success' => false, 'message' => $this->l('Another manual payment for this invoice is being processed. Please wait and retry.'));
        }
        try {
            return $this->processManualGatewayPaymentUnlocked();
        } finally {
            HesabfaOperationRepository::releaseOwned();
            $db->getValue("SELECT RELEASE_LOCK('" . $lockName . "')", false);
        }
    }

    private function processManualGatewayPaymentUnlocked()
    {
        $paymentConfigName = trim((string) Tools::getValue('SSBHESABFA_MANUAL_PAYMENT_METHOD'));
        $invoiceNumber = (int) Tools::getValue('SSBHESABFA_MANUAL_INVOICE_NUMBER');
        $manualPaidAmount = $this->normalizeManualAmount(Tools::getValue('SSBHESABFA_MANUAL_GATEWAY_PAID_AMOUNT'));
        $referenceInput = Tools::getValue('SSBHESABFA_MANUAL_TRANSACTION_NUMBER', '');
        if (!is_string($referenceInput)) {
            return array('success' => false, 'message' => $this->l('Please enter a valid transaction number.'));
        }
        $transactionNumber = trim($referenceInput);
        $orderReference = trim((string) Tools::getValue('SSBHESABFA_MANUAL_ORDER_REFERENCE'));
        $paymentDate = trim((string) Tools::getValue('SSBHESABFA_MANUAL_PAYMENT_DATE', date('Y-m-d')));

        if (empty($paymentConfigName)) {
            return array(
                'success' => false,
                'message' => $this->l('Please select a payment method.'),
            );
        }

        if ($invoiceNumber <= 0) {
            return array(
                'success' => false,
                'message' => $this->l('Please enter a valid Hesabfa invoice number.'),
            );
        }

        if (!is_finite($manualPaidAmount) || $manualPaidAmount <= 0) {
            return array(
                'success' => false,
                'message' => $this->l('Please enter a valid total gateway paid amount.'),
            );
        }

        if (!Validate::isDateFormat($paymentDate)) {
            return array(
                'success' => false,
                'message' => $this->l('Please enter a valid payment date.'),
            );
        }

        $receivable = $this->usesManualGatewayContact($paymentConfigName);
        if ($transactionNumber === '') {
            if (!$receivable) {
                return array(
                    'success' => false,
                    'message' => $this->l('A transaction number is required for a bank payment. Use the same number when retrying.'),
                );
            }
            // A double submission without a gateway reference is still one payment.
            $transactionNumber = 'Manual-' . $invoiceNumber . '-' . substr(hash('sha256',
                $paymentConfigName . ':' . $paymentDate . ':' . sprintf('%.8F', $manualPaidAmount)), 0, 20);
        }
        $manualPaymentOperationKey = $this->buildOperationKey('manual_invoice_payment', array($invoiceNumber, $paymentConfigName, $transactionNumber));
        $manualOperation = $this->getOperationByKey($manualPaymentOperationKey);
        if ($receivable || !empty($manualOperation['payment_plan'])) {
            return $this->processManualReceivablePayment($paymentConfigName, $invoiceNumber,
                $manualPaidAmount, $transactionNumber, $paymentDate, $manualPaymentOperationKey, $manualOperation);
        }

        if (Configuration::get($paymentConfigName . '_FEE_TYPE') !== 'percent') {
            return array(
                'success' => false,
                'message' => $this->l('Selected payment method must use Percent of payment amount fee type.'),
            );
        }

        $bankCode = Configuration::get($paymentConfigName);

        if ($bankCode === false || $bankCode === null || $bankCode === '' || (int) $bankCode <= 0) {
            return array(
                'success' => false,
                'message' => $this->l('Selected payment method does not have a valid Hesabfa bank account.'),
            );
        }

        $paidAmount = round(self::getPriceInHesabfaDefaultCurrency($manualPaidAmount));
        $feeBreakdown = $this->getPaymentFeeBreakdown($paymentConfigName, $paidAmount);

        if ($feeBreakdown['invoice_payment_amount'] <= 0) {
            return array(
                'success' => false,
                'message' => $this->l('Calculated invoice payment amount is invalid.'),
            );
        }

        $description = $this->renderTemplateText(Configuration::get('SSBHESABFA_MANUAL_PAYMENT_DESCRIPTION_TEMPLATE'), array(
            'order_reference' => $orderReference,
            'invoice_number' => (int) $invoiceNumber,
            'transaction_number' => $transactionNumber,
        ));

        $hesabfa = new HesabfaApi();
        $completedPayment = $this->getCompletedOperation($manualPaymentOperationKey);
        $paymentAlreadyRegistered = false;
        if ($completedPayment) {
            $verification = $this->verifyManualPaymentReceipt($hesabfa, $invoiceNumber, $bankCode, $transactionNumber, $feeBreakdown, $completedPayment);
            if ($verification['state'] === 'error' || $verification['state'] === 'conflict') {
                return array('success' => false, 'message' => $verification['message']);
            }
            $paymentAlreadyRegistered = $verification['state'] === 'exists';
            if (!$paymentAlreadyRegistered) {
                $this->finishOperation($manualPaymentOperationKey, 'failed', 'Previously registered manual payment no longer exists in Hesabfa. A new submission may restore it.');
                self::addModuleLog('Previous manual payment was not found in Hesabfa; restoring it from the submitted form.', 'WARNING', null, 'Invoice', $invoiceNumber);
            }
        }
        if (!$paymentAlreadyRegistered) {
            if (!$this->startOperation($manualPaymentOperationKey, 'manual_invoice_payment', 'Invoice', $invoiceNumber)) { return array('success'=>false, 'message'=>$this->l('Financial operation is busy or requires reconciliation.')); }
            $response = $this->normalizeHesabfaResponse($hesabfa->invoiceSavePayment(
                $invoiceNumber,
                array('bankCode' => $bankCode),
                $paymentDate,
                $feeBreakdown['invoice_payment_amount'],
                $transactionNumber,
                $description,
                $feeBreakdown['transaction_fee'],
                Configuration::get('SSBHESABFA_INVOICE_PROJECT')
            ), 'manualInvoiceSavePayment', 'Invoice', $invoiceNumber);

            if (!$this->isHesabfaSuccess($response)) {
                $msg = 'Failed to register the manual Hesabfa invoice payment. Invoice: ' . $invoiceNumber . '. Details: ' . $this->getHesabfaErrorMessage($response);
                $this->finishOperation($manualPaymentOperationKey, 'failed', $msg, null);
                $this->addFollowUpIssue('manual_invoice_payment_failed', $msg, 'Invoice', $invoiceNumber, $manualPaymentOperationKey, 'ERROR');

                return array(
                    'success' => false,
                    'message' => $this->l('Failed to register Hesabfa invoice payment. Details: ') . $this->getHesabfaErrorMessage($response),
                );
            }
            $receiptNumber = isset($response->Result->Number) ? (int) $response->Result->Number : 0;
            $this->finishOperation($manualPaymentOperationKey, 'success', 'Manual Hesabfa invoice payment was registered successfully.', $receiptNumber > 0 ? 'receipt:' . $receiptNumber : $invoiceNumber);
        } else {
            self::addModuleLog('Skipped duplicate manual Hesabfa invoice payment operation.', 'INFO', null, 'Invoice', $invoiceNumber);
        }

        $incomeDocumentMessage = '';

        if (
            isset($feeBreakdown['income_amount'])
            && $feeBreakdown['income_amount'] > 0
            && !empty($feeBreakdown['income_account_path'])
        ) {
            $incomeDescription = $this->renderTemplateText(Configuration::get('SSBHESABFA_MANUAL_FEE_INCOME_DOCUMENT_DESCRIPTION_TEMPLATE'), array(
                'order_reference' => $orderReference,
                'invoice_number' => (int) $invoiceNumber,
                'transaction_number' => $transactionNumber,
                'customer_charge_percent' => $feeBreakdown['customer_charge_percent'],
                'fee_percent' => $feeBreakdown['fee_percent'],
                'income_percent' => $feeBreakdown['income_percent'],
            ));
            $manualIncomeOperationKey = $this->buildOperationKey('manual_payment_fee_income_document', array($invoiceNumber, $paymentConfigName, $transactionNumber));
            $completedIncome = $this->getCompletedOperation($manualIncomeOperationKey);
            $incomeAlreadyRegistered = false;
            if ($completedIncome) {
                $verification = $this->verifyManualIncomeDocument($hesabfa, $incomeDescription, $bankCode, $feeBreakdown, $completedIncome);
                if ($verification['state'] === 'error' || $verification['state'] === 'conflict') {
                    return array('success' => false, 'message' => $verification['message']);
                }
                $incomeAlreadyRegistered = $verification['state'] === 'exists';
                if (!$incomeAlreadyRegistered) {
                    $this->finishOperation($manualIncomeOperationKey, 'failed', 'Previously registered manual fee income document no longer exists in Hesabfa.');
                }
            }
            if (!$incomeAlreadyRegistered) {
                if (!$this->startOperation($manualIncomeOperationKey, 'manual_payment_fee_income_document', 'Invoice', $invoiceNumber)) { return array('success'=>false, 'message'=>$this->l('Financial operation is busy or requires reconciliation.')); }
                $incomeResponse = $this->normalizeHesabfaResponse($this->savePaymentFeeIncomeDocument(
                    $bankCode,
                    $feeBreakdown['income_account_path'],
                    $feeBreakdown['income_contact_code'],
                    $paymentDate,
                    $feeBreakdown['income_amount'],
                    $incomeDescription,
                    Configuration::get('SSBHESABFA_INVOICE_PROJECT')
                ), 'manualSavePaymentFeeIncomeDocument', 'Invoice', $invoiceNumber);

                if (!$this->isHesabfaSuccess($incomeResponse)) {
                    $msg = 'Manual invoice payment was registered, but the payment fee income document failed. Invoice: ' . $invoiceNumber . '. Details: ' . $this->getHesabfaErrorMessage($incomeResponse);
                    $this->finishOperation($manualIncomeOperationKey, 'failed', $msg, null);
                    $this->addFollowUpIssue('manual_payment_fee_income_document_failed', $msg, 'Invoice', $invoiceNumber, $manualIncomeOperationKey, 'ERROR');

                    return array(
                        'success' => false,
                        'message' => $this->l('Invoice payment registered, but income document failed. Details: ') . $this->getHesabfaErrorMessage($incomeResponse),
                    );
                }
                $documentNumber = isset($incomeResponse->Result->Number) ? (int) $incomeResponse->Result->Number : 0;
                $this->finishOperation($manualIncomeOperationKey, 'success', 'Manual payment fee income document was registered successfully.', $documentNumber > 0 ? $documentNumber : null);
            } else {
                self::addModuleLog('Skipped duplicate manual payment fee income document operation.', 'INFO', null, 'Invoice', $invoiceNumber);
            }

            $incomeDocumentMessage = ' ' . $this->l('Income document registered successfully.');
        } elseif (
            isset($feeBreakdown['income_amount'])
            && $feeBreakdown['income_amount'] > 0
            && empty($feeBreakdown['income_account_path'])
        ) {
            $msg = 'Manual gateway payment income was detected, but the income account path is not defined. Invoice: ' . $invoiceNumber;
            self::addLegacyLog($msg, 2, null, null, null, true);

            return array(
                'success' => false,
                'message' => $this->l('Invoice payment registered, but income account path is not defined for selected payment method.'),
            );
        }

        if ($feeBreakdown['expense_amount'] > 0) {
            $expenseOperationKey = $this->buildOperationKey('manual_payment_fee_expense_document', array($invoiceNumber, $paymentConfigName, $transactionNumber));
            $expenseDescription = $this->getPaymentFeeExpenseDescription(true, $feeBreakdown, array(
                'order_reference' => $orderReference, 'invoice_number' => $invoiceNumber,
                'transaction_number' => $transactionNumber,
            ));
            $expenseResult = $this->registerPaymentFeeExpenseDocument(
                $expenseOperationKey, 'manual_payment_fee_expense_document', 'Invoice', $invoiceNumber,
                $bankCode, $feeBreakdown, $paymentDate, $transactionNumber, $expenseDescription
            );
            if (!$expenseResult['success']) {
                return array('success' => false, 'message' => $this->l('Invoice payment registered, but expense document requires attention. Details: ') . $this->getHesabfaErrorMessage($expenseResult['response']));
            }
            $incomeDocumentMessage .= ' ' . $this->l('Expense document registered successfully.');
        }

        $logMessage = ($paymentAlreadyRegistered ? 'Existing manual gateway payment was verified in Hesabfa. Invoice: ' : 'Manual gateway payment was registered successfully. Invoice: ') . $invoiceNumber
            . '. Gateway paid amount in PrestaShop currency: ' . $manualPaidAmount
            . '. Gateway paid amount in Hesabfa currency: ' . $paidAmount
            . '. Invoice payment amount: ' . $feeBreakdown['invoice_payment_amount']
            . '. Income amount: ' . $feeBreakdown['income_amount']
            . '. Expense amount: ' . $feeBreakdown['expense_amount']
            . '. Transaction number: ' . $transactionNumber;
        self::addLegacyLog($logMessage, 1, null, null, null, true);

        return array(
            'success' => true,
            'message' => ($paymentAlreadyRegistered
                ? $this->l('This invoice payment already exists in Hesabfa. No new invoice payment was created.')
                : $this->l('Invoice payment registered successfully.')) . $incomeDocumentMessage,
        );
    }

    private function processManualReceivablePayment($configuration, $invoice, $manualAmount, $reference, $date, $key, $operation)
    {
        try {
            if (!in_array($configuration, array_column($this->getPaymentMethodsName(), 'id'), true)) {
                throw new RuntimeException('روش پرداخت انتخاب‌شده معتبر نیست.');
            }
            $amount = round(self::getPriceInHesabfaDefaultCurrency($manualAmount), 2);
            if (!is_finite($amount) || $amount <= 0) {
                throw new RuntimeException('مبلغ دریافت معتبر نیست.');
            }
            if ($operation) {
                // Never reinterpret an earlier bank payment as a new contact receipt.
                $plan = json_decode($operation['payment_plan'] ?? '', true);
                if (!is_array($plan) || ($plan['mode'] ?? '') !== 'manual_receivable'
                    || !isset($plan['invoice'], $plan['configuration'], $plan['amount'], $plan['fee'],
                        $plan['date'], $plan['reference'], $plan['receivable'], $plan['contact_code'],
                        $plan['expense'], $plan['currency'], $plan['project'], $plan['description'], $plan['fee_description'])
                    || $plan['invoice'] !== $invoice || $plan['configuration'] !== $configuration
                    || $plan['reference'] !== $reference || $plan['date'] !== $date
                    || abs(($plan['gross_amount'] ?? $plan['amount']) - $amount) > 0.01) {
                    throw new RuntimeException('این تراکنش قبلاً با اطلاعات دیگری ثبت یا ارسال شده است. ابتدا دریافت قبلی را در حسابفا بررسی کنید.');
                }
            } else {
                $contact = HesabfaFreightPerson::normalizeCode((string) Configuration::get($configuration . '_RECEIVABLE_CONTACT_CODE'));
                $expense = trim((string) Configuration::get($configuration . '_EXPENSE_ACCOUNT_PATH'));
                $fee = round($this->getPaymentTransactionFee($configuration, $amount), 2);
                $method = $this->getManualGatewayAccountingMethod($configuration);
                $gross = $amount;
                $income = 0;
                if ($method === 'net_income') {
                    $charge = (float) Configuration::get($configuration . '_CUSTOMER_CHARGE_PERCENT');
                    if (!is_finite($charge) || $charge < 0 || !is_finite($fee) || $fee < 0 || $fee > $gross) {
                        throw new RuntimeException('درصد افزایش مبلغ مشتری یا کارمزد درگاه معتبر نیست.');
                    }
                    $amount = round($gross / (1 + $charge / 100));
                    $difference = round($gross - $fee - $amount, 2);
                    $income = max(0, $difference);
                    $fee = max(0, -$difference);
                }
                $currency = (new Currency(Configuration::get('SSBHESABFA_HESABFA_DEFAULT_CURRENCY')))->iso_code;
                $plan = array(
                    'mode' => 'manual_receivable', 'invoice' => $invoice, 'configuration' => $configuration,
                    'accounting_method' => $method, 'gross_amount' => $gross,
                    'receivable' => self::HESABFA_QESTYAR_RECEIVABLE_ACCOUNT_PATH, 'contact_code' => $contact,
                    'expense' => $expense, 'amount' => $amount, 'fee' => $fee, 'date' => $date,
                    'income' => $income,
                    'income_path' => trim((string) Configuration::get($configuration . '_INCOME_ACCOUNT_PATH')),
                    'income_contact' => $income > 0 ? HesabfaFreightPerson::normalizeCode((string) Configuration::get($configuration . '_FEE_INCOME_CONTACT_CODE')) : '',
                    'reference' => $reference, 'currency' => $currency,
                    'project' => (string) Configuration::get('SSBHESABFA_INVOICE_PROJECT'),
                    'description' => sprintf('دریافت بابت فاکتور %d، تراکنش %s', $invoice, $reference),
                    'fee_description' => sprintf('کارمزد درگاه پرداخت بابت فاکتور %d، تراکنش %s', $invoice, $reference),
                    'income_description' => sprintf('درآمد خالص کارمزد بابت فاکتور %d، تراکنش %s', $invoice, $reference),
                );
            }
            if (HesabfaFreightPerson::normalizeCode($plan['contact_code']) === '' || $plan['currency'] === ''
                || !$this->isQestyarReceivableAccountPath($plan['receivable'])
                || !is_finite((float) $plan['amount']) || $plan['amount'] <= 0
                || !is_finite((float) $plan['fee']) || $plan['fee'] < 0 || $plan['fee'] > ($plan['gross_amount'] ?? $amount)
                || ($plan['fee'] > 0 && ($plan['expense'] === '' || $this->isQestyarReceivableAccountPath($plan['expense'])))) {
                throw new RuntimeException('کد شخص درگاه، حساب هزینهٔ کارمزد یا مبلغ کارمزد در تنظیمات روش پرداخت معتبر نیست.');
            }
            if (!is_finite((float) ($plan['income'] ?? 0)) || ($plan['income'] ?? 0) < 0
                || (($plan['income'] ?? 0) > 0 && (empty($plan['income_path']) || $this->isQestyarReceivableAccountPath($plan['income_path'])))) {
                throw new RuntimeException('مسیر حساب درآمد کارمزد را در تنظیمات روش پرداخت وارد کنید.');
            }
            if (isset($plan['accounting_method']) && (!in_array($plan['accounting_method'], array('net_income', 'gross_expense'), true)
                || !isset($plan['gross_amount'], $plan['income'], $plan['income_path'], $plan['income_contact'], $plan['income_description'])
                || !is_finite((float) $plan['gross_amount']) || $plan['gross_amount'] < $plan['amount'])) {
                throw new RuntimeException('اطلاعات روش ثبت دریافت قبلی کامل نیست. دریافت و سند کارمزد را در حسابفا بررسی کنید.');
            }
        } catch (Throwable $e) {
            return array('success' => false, 'message' => $e->getMessage());
        }

        $breakdown = array(
            'invoice_payment_amount' => $plan['amount'], 'transaction_fee' => 0,
            'receivable_account_path' => $plan['receivable'], 'receivable_contact_code' => $plan['contact_code'],
            'payment_date' => $plan['date'], 'currency' => $plan['currency'], 'project' => $plan['project'],
            'expense_account_path' => $plan['expense'], 'expense_amount' => $plan['fee'],
        );
        $hesabfa = new HesabfaApi();
        $verification = $this->verifyManualPaymentReceipt($hesabfa, $invoice, null, $reference, $breakdown, $operation ?: array());
        if (in_array($verification['state'], array('error', 'conflict'), true)) {
            return array('success' => false, 'message' => $verification['message']);
        }
        $completed = $this->getCompletedOperation($key);
        if ($verification['state'] === 'exists' && !$completed) {
            return array('success' => false, 'message' => 'دریافتی با این شمارهٔ تراکنش در حسابفا وجود دارد. برای جلوگیری از ثبت تکراری، ابتدا دریافت قبلی را بررسی کنید.');
        }
        if ($completed && $verification['state'] === 'missing') {
            // A deleted credit receipt requires reconciliation with its fee document.
            return array('success' => false, 'message' => 'دریافت قبلی در حسابفا پیدا نشد. پیش از ثبت مجدد، دریافت و سند کارمزد آن را بررسی کنید.');
        }
        if (!$completed) {
            if (!$this->startOperation($key, 'manual_invoice_payment', 'Invoice', $invoice, $plan)) {
                return array('success' => false, 'message' => $this->l('Financial operation is busy or requires reconciliation.'));
            }
            $response = $this->normalizeHesabfaResponse($hesabfa->invoiceSavePayment(
                $invoice, array('accountPath' => $plan['receivable'], 'contactCode' => $plan['contact_code']),
                $plan['date'], $plan['amount'], $plan['reference'], $plan['description'], 0, $plan['project']
            ), 'manualReceivableSavePayment', 'Invoice', $invoice);
            if (!$this->isHesabfaSuccess($response)) {
                $message = 'ثبت دریافت انجام نشد: ' . $this->getHesabfaErrorMessage($response);
                $this->finishOperation($key, 'failed', $message);
                $this->addFollowUpIssue('manual_invoice_payment_failed', $message, 'Invoice', $invoice, $key, 'ERROR');
                return array('success' => false, 'message' => $message);
            }
            $number = (int) ($response->Result->Number ?? 0);
            if ($number <= 0) {
                $message = 'پاسخ حسابفا شمارهٔ دریافت نداشت. پیش از تلاش مجدد، دریافت را در حسابفا بررسی کنید.';
                $this->finishOperation($key, 'needs_attention', $message);
                $this->addFollowUpIssue('manual_receipt_number_missing', $message, 'Invoice', $invoice, $key, 'ERROR');
                return array('success' => false, 'message' => $message);
            }
            if (!$this->finishOperation($key, 'success', 'Manual gateway contact receipt registered.', 'receipt:' . $number)) {
                return array('success' => false, 'message' => 'دریافت به حسابفا ارسال شد، اما ذخیرهٔ نتیجه کامل نشد. ابتدا دریافت را بررسی کنید.');
            }
        }
        if (($plan['income'] ?? 0) > 0) {
            $incomeKey = $this->buildOperationKey('manual_payment_fee_income_document', array($invoice, $configuration, $reference));
            $result = $this->registerManualContactIncomeDocument($incomeKey, $invoice, $plan);
            if (!$result['success']) {
                return $result;
            }
        }
        if ($plan['fee'] > 0) {
            $type = 'manual_payment_fee_expense_document';
            $feeKey = $this->buildOperationKey($type, array($invoice, $configuration, $reference));
            $result = $this->registerPaymentFeeExpenseDocument($feeKey, $type, 'Invoice', $invoice,
                null, $breakdown, $plan['date'], $plan['reference'], $plan['fee_description']);
            if (!$result['success']) {
                return array('success' => false, 'message' => 'دریافت ثبت شده است، اما سند هزینهٔ کارمزد نیاز به بررسی دارد: ' . $this->getHesabfaErrorMessage($result['response']));
            }
        }
        self::addModuleLog('Manual gateway contact receipt and accounting documents verified. Transaction: ' . $reference, 'INFO', null, 'Invoice', $invoice);
        return array('success' => true, 'message' => $completed
            ? 'دریافت و اسناد کارمزد بررسی شد؛ دریافت تکراری ثبت نشد.'
            : 'دریافت در حساب شخص درگاه ثبت شد.' . (($plan['income'] ?? 0) > 0 ? ' سند درآمد خالص کارمزد هم ثبت شد.' : '')
                . ($plan['fee'] > 0 ? ' سند هزینهٔ کارمزد هم ثبت شد.' : ''));
    }

    private function registerManualContactIncomeDocument($key, $invoice, array $plan)
    {
        $amount = $plan['income'];
        $document = array(
            'number' => 0, 'reference' => 0, 'date' => $plan['date'], 'description' => $plan['income_description'],
            'project' => $plan['project'], 'debit' => $amount, 'credit' => $amount, 'status' => 1,
            'transactions' => array(
                array('accountPath' => $plan['receivable'], 'contactCode' => $plan['contact_code'], 'type' => 0),
                array('accountPath' => $plan['income_path'], 'contactCode' => $plan['income_contact'], 'type' => 1),
            ),
        );
        foreach ($document['transactions'] as &$transaction) {
            $transaction += array('description' => $plan['income_description'], 'info' => $plan['reference'],
                'amount' => $amount, 'currencyAmount' => $amount, 'currency' => $plan['currency']);
        }
        unset($transaction);
        $api = new HesabfaApi();
        $completed = $this->getCompletedOperation($key);
        if ($completed) {
            $number = (string) ($completed['external_reference'] ?? '');
            $response = ctype_digit($number) && (int) $number > 0 ? $api->documentGet((int) $number) : null;
            $data = json_decode(json_encode($response), true);
            $existing = $data['Result'] ?? array();
            $valid = !empty($data['Success']) && isset($existing['Number'], $existing['Date'], $existing['Debit'], $existing['Credit'], $existing['Transactions'])
                && (int) $existing['Number'] === (int) $number && substr($existing['Date'], 0, 10) === $plan['date']
                && abs((float) $existing['Debit'] - $amount) <= 0.01 && abs((float) $existing['Credit'] - $amount) <= 0.01
                && is_array($existing['Transactions']) && count($existing['Transactions']) === 2;
            $matched = array();
            foreach (($existing['Transactions'] ?? array()) as $line) {
                $type = $line['Type'] ?? -1;
                $expected = $document['transactions'][(int) $type] ?? null;
                if (!$expected || isset($matched[$type]) || !isset($line['Amount'], $line['AccountPath'], $line['Info'], $line['Currency'])
                    || abs((float) $line['Amount'] - $amount) > 0.01 || !empty($line['BankCode']) || !empty($line['CashCode']) || !empty($line['PettyCashCode'])
                    || !$this->hasSameHesabfaContactCode($line['ContactCode'] ?? '', $expected['contactCode'])
                    || preg_replace('/\s*:\s*/u', ':', trim($line['AccountPath'])) !== preg_replace('/\s*:\s*/u', ':', trim($expected['accountPath']))
                    || (string) $line['Info'] !== (string) $plan['reference'] || $line['Currency'] !== $plan['currency']) {
                    $valid = false;
                }
                $matched[$type] = true;
            }
            return array('success' => $valid, 'message' => $valid ? '' : 'سند درآمد قبلی قابل تأیید نیست. پیش از تلاش مجدد، آن را در حسابفا بررسی کنید.');
        }
        if (!$this->startOperation($key, 'manual_payment_fee_income_document', 'Invoice', $invoice)) {
            return array('success' => false, 'message' => $this->l('Financial operation is busy or requires reconciliation.'));
        }
        $response = $this->normalizeHesabfaResponse($api->documentSave($document), 'manualContactFeeIncome', 'Invoice', $invoice);
        if (!$this->isHesabfaSuccess($response)) {
            $message = 'دریافت ثبت شد، اما ثبت سند درآمد کارمزد انجام نشد: ' . $this->getHesabfaErrorMessage($response);
            $this->finishOperation($key, 'failed', $message);
            $this->addFollowUpIssue('manual_payment_fee_income_document_failed', $message, 'Invoice', $invoice, $key, 'ERROR');
            return array('success' => false, 'message' => $message);
        }
        $number = (int) ($response->Result->Number ?? 0);
        if ($number <= 0) {
            $this->finishOperation($key, 'needs_attention', 'Manual fee income response did not include a document number.');
            return array('success' => false, 'message' => 'پاسخ حسابفا شمارهٔ سند درآمد نداشت. پیش از تلاش مجدد، سند را در حسابفا بررسی کنید.');
        }
        return array('success' => $this->finishOperation($key, 'success', 'Manual gateway contact income registered.', $number),
            'message' => 'ثبت سند درآمد کارمزد ارسال شد؛ نتیجهٔ ثبت عملیات را بررسی کنید.');
    }

    private function manualVerificationError($details = '')
    {
        return array('state' => 'error', 'message' => $this->l('Could not verify the previous manual payment in Hesabfa. Review the existing receipt before retrying after the connection is restored.') . ($details === '' ? '' : ' ' . $details));
    }

    private function manualVerificationConflict()
    {
        return array('state' => 'conflict', 'message' => $this->l('This transaction already exists in Hesabfa with different payment details. No duplicate was created. Review the existing receipt and accounting documents before correcting it.'));
    }

    private function verifyManualPaymentReceipt($hesabfa, $invoiceNumber, $bankCode, $transactionNumber, array $breakdown, array $operation)
    {
        $storedReceipt = 0;
        if (isset($operation['external_reference']) && strpos($operation['external_reference'], 'receipt:') === 0) {
            $storedReceipt = (int) substr($operation['external_reference'], 8);
        }
        $found = null;
        for ($skip = 0; $skip < 1000; $skip += 100) {
            $response = $hesabfa->receiptGetReceipts(1, array(
                'take' => 100, 'skip' => $skip,
                'filters' => array(array('property' => 'Invoice.Number', 'operator' => '=', 'value' => (string) $invoiceNumber)),
            ));
            $data = json_decode(json_encode($response), true);
            if (empty($data['Success']) || !isset($data['Result']['List']) || !isset($data['Result']['FilteredCount'])) {
                return $this->manualVerificationError(isset($data['ErrorMessage']) ? $data['ErrorMessage'] : '');
            }
            foreach ($data['Result']['List'] as $receipt) {
                if (!isset($receipt['Invoice']['Number']) || (int) $receipt['Invoice']['Number'] !== (int) $invoiceNumber || (int) $receipt['Invoice']['InvoiceType'] !== 0) {
                    return $this->manualVerificationError();
                }
                $pinnedReceipt = $storedReceipt > 0 && (int) $receipt['Number'] === $storedReceipt;
                $matchedReference = false;
                foreach ($receipt['Transactions'] as $transaction) {
                    if ((string) $transaction['Reference'] !== (string) $transactionNumber) {
                        continue;
                    }
                    $matchedReference = true;
                    $targetMatches = isset($transaction['Bank']['Code'])
                        && (int) $transaction['Bank']['Code'] === (int) $bankCode;
                    if (isset($breakdown['receivable_account_path'])) {
                        $targetMatches = empty($transaction['Bank']) && empty($transaction['Cash']) && empty($transaction['PettyCash'])
                            && ($storedReceipt <= 0 || (int) $receipt['Number'] === $storedReceipt)
                            && preg_replace('/\s*:\s*/u', ':', trim((string) ($transaction['Account'] ?? '')))
                                === preg_replace('/\s*:\s*/u', ':', trim($breakdown['receivable_account_path']))
                            && $this->hasSameHesabfaContactCode($transaction['Contact']['Code'] ?? '', $breakdown['receivable_contact_code'])
                            && substr((string) ($receipt['DateTime'] ?? ''), 0, 10) === $breakdown['payment_date']
                            && (string) ($receipt['Currency'] ?? '') === $breakdown['currency'];
                    }
                    if ($found !== null || !$targetMatches
                        || abs((float) $transaction['Amount'] - $breakdown['invoice_payment_amount']) > 0.01
                        || abs((float) $transaction['TransactionFee'] - $breakdown['transaction_fee']) > 0.01) {
                        return $this->manualVerificationConflict();
                    }
                    $found = (int) $receipt['Number'];
                }
                if ($pinnedReceipt && !$matchedReference) {
                    return $this->manualVerificationConflict();
                }
            }
            if ($skip + count($data['Result']['List']) >= (int) $data['Result']['FilteredCount']) {
                return array('state' => $found === null ? 'missing' : 'exists', 'number' => $found);
            }
            if (count($data['Result']['List']) === 0) {
                return $this->manualVerificationError();
            }
        }
        return $this->manualVerificationError();
    }

    private function verifyManualIncomeDocument($hesabfa, $description, $bankCode, array $breakdown, array $operation)
    {
        $filters = array(array('property' => 'Description', 'operator' => '=', 'value' => $description));
        if (!empty($operation['external_reference'])) {
            // New operations retain the exact document number, instead of a success flag alone.
            $filters = array(array('property' => 'Number', 'operator' => '=', 'value' => (int) $operation['external_reference']));
        }
        $response = $hesabfa->documentGetDocuments(array('take' => 100, 'skip' => 0, 'filters' => $filters));
        $data = json_decode(json_encode($response), true);
        if (empty($data['Success']) || !isset($data['Result']['List']) || !isset($data['Result']['FilteredCount'])) {
            return $this->manualVerificationError(isset($data['ErrorMessage']) ? $data['ErrorMessage'] : '');
        }
        if ((int) $data['Result']['FilteredCount'] === 0) {
            return array('state' => 'missing');
        }
        if ((int) $data['Result']['FilteredCount'] !== 1 || count($data['Result']['List']) !== 1) {
            return $this->manualVerificationConflict();
        }
        $number = (int) $data['Result']['List'][0]['Number'];
        $response = $hesabfa->documentGet($number);
        $data = json_decode(json_encode($response), true);
        if (empty($data['Success']) || !isset($data['Result']['Transactions'])) {
            return $this->manualVerificationError(isset($data['ErrorMessage']) ? $data['ErrorMessage'] : '');
        }
        $document = $data['Result'];
        if (abs((float) $document['Debit'] - $breakdown['income_amount']) > 0.01
            || abs((float) $document['Credit'] - $breakdown['income_amount']) > 0.01
            || count($document['Transactions']) !== 2) {
            return $this->manualVerificationConflict();
        }
        $bankMatched = false;
        $incomeMatched = false;
        foreach ($document['Transactions'] as $transaction) {
            if (abs((float) $transaction['Amount'] - $breakdown['income_amount']) > 0.01) {
                return $this->manualVerificationConflict();
            }
            if ((int) $transaction['Type'] === 0 && (int) $transaction['BankCode'] === (int) $bankCode) {
                $bankMatched = true;
            }
            if ((int) $transaction['Type'] === 1
                && preg_replace('/\s*:\s*/u', ':', trim($transaction['AccountPath'])) === preg_replace('/\s*:\s*/u', ':', trim($breakdown['income_account_path']))
                && (string) $transaction['ContactCode'] === (string) $breakdown['income_contact_code']) {
                $incomeMatched = true;
            }
        }
        return $bankMatched && $incomeMatched ? array('state' => 'exists', 'number' => $number) : $this->manualVerificationConflict();
    }

    private function getPaymentFeeExpenseDescription($manual, array $breakdown, array $values)
    {
        $key = $manual ? 'SSBHESABFA_MANUAL_FEE_EXPENSE_DOCUMENT_DESCRIPTION_TEMPLATE' : 'SSBHESABFA_FEE_EXPENSE_DOCUMENT_DESCRIPTION_TEMPLATE';
        $template = trim((string) Configuration::get($key));
        if ($template === '') {
            $template = 'Gateway fee expense - invoice {invoice_number} - transaction {transaction_number} - customer charge {customer_charge_percent}% - gateway fee {fee_percent}% - expense {expense_percent}%';
        }
        $description = $this->renderTemplateText($template, array_merge($values, array(
            'customer_charge_percent' => $breakdown['customer_charge_percent'],
            'fee_percent' => $breakdown['fee_percent'],
            'expense_percent' => $breakdown['expense_percent'],
            'expense_amount' => $breakdown['expense_amount'],
        )));
        return Tools::substr($description, 0, 199);
    }

    private function registerPaymentFeeExpenseDocument($operationKey, $operationType, $objectType, $objectId, $bankCode, array $breakdown, $date, $reference, $description)
    {
        $fail = function ($code, $message, $response = null) use ($operationKey, $objectType, $objectId) {
            if ($response === null) {
                $response = (object) array('Success' => false, 'ErrorCode' => $code, 'ErrorMessage' => $message);
            }
            $response = $this->normalizeHesabfaResponse($response, 'paymentFeeExpenseDocument', $objectType, $objectId);
            $this->addFollowUpIssue('payment_fee_expense_document_failed', $message, $objectType, $objectId, $operationKey, 'ERROR');
            return array('success' => false, 'response' => $response);
        };
        if (empty($breakdown['expense_account_path'])) {
            return $fail('FEE_EXPENSE_ACCOUNT_PATH_MISSING', 'Payment fee expense was detected, but the expense account path is not defined.');
        }
        $hesabfa = new HesabfaApi();
        $completed = $this->getCompletedOperation($operationKey);
        if ($completed) {
            $verification = $this->verifyPaymentFeeExpenseDocument($hesabfa, $completed, $bankCode, $breakdown, $date, $reference);
            if ($verification === 'exists') {
                return array('success' => true, 'response' => null);
            }
            if ($verification !== 'missing' || strpos($operationType, 'manual_') !== 0) {
                return $fail('FEE_EXPENSE_RECONCILIATION_REQUIRED', 'The registered fee expense document could not be verified. Reconcile it in Hesabfa before retrying.');
            }
            // Only an explicitly deleted manual document permits a new logical write.
            if (!$this->finishOperation($operationKey, 'failed', 'Verified manual fee expense document was deleted from Hesabfa.')) {
                return $fail('FEE_EXPENSE_RECONCILIATION_REQUIRED', 'The deleted fee expense operation could not be reset.');
            }
        }
        if (!$this->startOperation($operationKey, $operationType, $objectType, $objectId)) {
            return $fail('FINANCIAL_OPERATION_BUSY', 'Financial operation is busy or requires reconciliation.');
        }
        $receivable = $breakdown['receivable_account_path'] ?? null;
        $currency = $breakdown['currency'] ?? (new Currency(Configuration::get('SSBHESABFA_HESABFA_DEFAULT_CURRENCY')))->iso_code;
        $amount = $receivable === null ? round($breakdown['expense_amount']) : $breakdown['expense_amount'];
        $creditLine = array(
            'accountPath' => $receivable ?? self::HESABFA_DEFAULT_BANK_ACCOUNT_PATH,
            'description' => $description, 'info' => (string) $reference, 'amount' => $amount,
            'currencyAmount' => $amount, 'currency' => $currency, 'type' => 1,
        );
        if ($receivable === null) {
            $creditLine['bankCode'] = $bankCode;
        } elseif (isset($breakdown['receivable_contact_code'])) {
            $creditLine['contactCode'] = $breakdown['receivable_contact_code'];
        }
        $document = array(
            'number' => 0, 'reference' => 0, 'date' => $date, 'description' => $description,
            'project' => $breakdown['project'] ?? Configuration::get('SSBHESABFA_INVOICE_PROJECT'),
            'debit' => $amount, 'credit' => $amount, 'status' => 1,
            'transactions' => array(
                array('accountPath' => $breakdown['expense_account_path'], 'description' => $description,
                    'info' => (string) $reference, 'amount' => $amount, 'currencyAmount' => $amount,
                    'currency' => $currency, 'type' => 0),
                $creditLine,
            ),
        );
        $response = $this->normalizeHesabfaResponse($hesabfa->documentSave($document), 'savePaymentFeeExpenseDocument', $objectType, $objectId);
        if (!$this->isHesabfaSuccess($response)) {
            $message = 'Failed to register payment fee expense. Details: ' . $this->getHesabfaErrorMessage($response);
            $this->finishOperation($operationKey, 'failed', $message);
            return $fail('FEE_EXPENSE_DOCUMENT_FAILED', $message, $response);
        }
        $number = isset($response->Result->Number) ? (int) $response->Result->Number : 0;
        if ($number <= 0) {
            $this->finishOperation($operationKey, 'needs_attention', 'The fee expense response did not include a document number.');
            return $fail('FEE_EXPENSE_DOCUMENT_NUMBER_MISSING', 'Verify the fee expense in Hesabfa before retrying; its document number was not returned.');
        }
        if (!$this->finishOperation($operationKey, 'success', 'Payment fee expense document registered successfully.', $number)) {
            return $fail('FEE_EXPENSE_OPERATION_SAVE_FAILED', 'The fee expense was sent but its operation could not be finalized.');
        }
        self::addModuleLog('Payment fee expense document registered successfully.', 'INFO', null, $objectType, $objectId);
        return array('success' => true, 'response' => $response);
    }

    private function hasSameHesabfaContactCode($first, $second)
    {
        $first = (string) $first;
        $second = (string) $second;

        return $first === $second || (ctype_digit($first) && ctype_digit($second)
            && ltrim($first, '0') === ltrim($second, '0'));
    }

    private function verifyPaymentFeeExpenseDocument($hesabfa, array $operation, $bankCode, array $breakdown, $date, $reference, &$verifiedDocument = null)
    {
        $verifiedDocument = null;
        $number = isset($operation['external_reference']) ? (string) $operation['external_reference'] : '';
        if (!ctype_digit($number) || (int) $number <= 0) { return 'conflict'; }
        $response = $hesabfa->documentGet((int) $number);
        $data = json_decode(json_encode($response), true);
        if (empty($data['Success'])) {
            return isset($data['ErrorCode']) && (int) $data['ErrorCode'] === 112 ? 'missing' : 'error';
        }
        $doc = isset($data['Result']) ? $data['Result'] : array();
        $amount = (float) $breakdown['expense_amount'];
        if (!is_array($doc) || !isset($doc['Number'], $doc['Date'], $doc['Debit'], $doc['Credit'], $doc['Transactions'])
            || !is_array($doc['Transactions'])
            || (int) $doc['Number'] !== (int) $number || count($doc['Transactions']) !== 2
            || substr($doc['Date'], 0, 10) !== substr($date, 0, 10)
            || !is_numeric($doc['Debit']) || !is_numeric($doc['Credit'])) { return 'conflict'; }
        $currency = $breakdown['currency'] ?? (new Currency(Configuration::get('SSBHESABFA_HESABFA_DEFAULT_CURRENCY')))->iso_code;
        $receivable = $breakdown['receivable_account_path'] ?? null;
        // For a fractional IRR fee Hesabfa may post whole rials in the ledger
        // while retaining the submitted fee in each line's CurrencyAmount.
        $fractionalRial = $receivable !== null && $currency === 'IRR' && round($amount) !== $amount;
        $ledgerAmount = $amount;
        if ($fractionalRial && (float) $doc['Debit'] === round($amount)) {
            $ledgerAmount = round($amount);
        }
        $tolerance = $fractionalRial ? 0.0 : 0.01;
        if (abs((float) $doc['Debit'] - $ledgerAmount) > $tolerance
            || abs((float) $doc['Credit'] - $ledgerAmount) > $tolerance) { return 'conflict'; }
        $creditPath = $receivable ?? self::HESABFA_DEFAULT_BANK_ACCOUNT_PATH;
        $expectedContactCode = $breakdown['receivable_contact_code'] ?? null;
        $expense = false;
        $credit = false;
        foreach ($doc['Transactions'] as $t) {
            if (!isset($t['Amount'], $t['Type'], $t['AccountPath'], $t['Currency'], $t['Info'])
                || !is_numeric($t['Amount']) || abs((float) $t['Amount'] - $ledgerAmount) > $tolerance
                || ($fractionalRial && (!is_numeric($t['CurrencyAmount'] ?? null) || (float) $t['CurrencyAmount'] !== $amount))
                || $t['Currency'] !== $currency
                || (string) $t['Info'] !== (string) $reference) { return 'conflict'; }
            $account = preg_replace('/\s*:\s*/u', ':', trim($t['AccountPath']));
            if ((int) $t['Type'] === 0 && empty($t['BankCode']) && empty($t['ContactCode'])
                && $account === preg_replace('/\s*:\s*/u', ':', trim($breakdown['expense_account_path']))) { $expense = true; }
            if ($receivable === null) {
                $matchesCreditTarget = isset($t['BankCode']) && (int) $t['BankCode'] === (int) $bankCode;
            } else {
                $matchesContact = $expectedContactCode === null
                    ? empty($t['ContactCode'])
                    : $this->hasSameHesabfaContactCode($t['ContactCode'] ?? '', $expectedContactCode);
                $matchesCreditTarget = empty($t['BankCode']) && $matchesContact;
            }
            if ((int) $t['Type'] === 1 && $matchesCreditTarget
                && $account === preg_replace('/\s*:\s*/u', ':', trim($creditPath))) { $credit = true; }
        }
        if (!$expense || !$credit) { return 'conflict'; }
        $verifiedDocument = $doc;
        return 'exists';
    }

    private function savePaymentFeeIncomeDocument($bankCode, $incomeAccountPath, $contactCode, $date, $amount, $description = null, $project = null)
    {
        $bankCode = (int) $bankCode;
        $amount = round((float) $amount);

        $bankAccountPath = self::HESABFA_DEFAULT_BANK_ACCOUNT_PATH;
        $incomeAccountPath = trim((string) $incomeAccountPath);
        $contactCode = trim((string) $contactCode);

        if ($bankCode <= 0 || $amount <= 0 || empty($incomeAccountPath)) {
            return (object) array(
                'Success' => false,
                'ErrorCode' => 'INVALID_FEE_INCOME_DOCUMENT',
                'ErrorMessage' => 'Bank code, income account path or amount is invalid.',
            );
        }

        if (empty($description)) {
            $description = (string) Configuration::get('SSBHESABFA_FEE_INCOME_DOCUMENT_DESCRIPTION_TEMPLATE');
        }

        $defaultCurrency = new Currency(Configuration::get('SSBHESABFA_HESABFA_DEFAULT_CURRENCY'));
        $currency = $defaultCurrency->iso_code;

        $document = array(
            'number' => 0,
            'reference' => 0,
            'date' => $date,
            'description' => $description,
            'project' => $project,
            'debit' => $amount,
            'credit' => $amount,
            'status' => 1,
            'transactions' => array(
                array(
                    // Debit: bank
                    'accountPath' => $bankAccountPath,
                    'description' => $description,
                    'info' => '',
                    'amount' => $amount,
                    'currencyAmount' => $amount,
                    'currency' => $currency,
                    'type' => 0,
                    'productCode' => '',
                    'bankCode' => $bankCode,
                    'cashCode' => '',
                    'pettyCashCode' => '',
                ),
                array(
                    // Credit: income
                    'accountPath' => $incomeAccountPath,
                    'description' => $description,
                    'info' => '',
                    'amount' => $amount,
                    'currencyAmount' => $amount,
                    'currency' => $currency,
                    'type' => 1,
                    'productCode' => '',
                    'bankCode' => '',
                    'cashCode' => '',
                    'pettyCashCode' => '',
                ),
            ),
        );

        if (!empty($contactCode)) {
            $document['transactions'][1]['contactCode'] = $contactCode;
        }

        $hesabfa = new HesabfaApi();

        return $hesabfa->documentSave($document);
    }
    private function getPaymentTransactionFee($paymentConfigName, $amount)
    {
        return HesabfaPaymentFeeService::getTransactionFee($paymentConfigName,$amount);
    }
    private function getShaparakPurchaseTransactionFee($amount)
    {
        return HesabfaPaymentFeeService::getShaparakFee($amount);
    }
    private function getPercentTransactionFee($paymentConfigName, $amount)
    {
        return HesabfaPaymentFeeService::getPercentFee($paymentConfigName,$amount);
    }
    private function getFixedTransactionFee($paymentConfigName)
    {
        return HesabfaPaymentFeeService::getFixedFee($paymentConfigName);
    }
    private function getPaymentFeeBreakdown($paymentConfigName, $paidAmount)
    {
        return HesabfaPaymentFeeService::getBreakdown($paymentConfigName,$paidAmount);
    }

    /** Preserve the actual principal and customer charge of a staged receipt. */
    private function getOrderPaymentFeeBreakdown($paymentConfigName, $paidAmount, $payment, $order)
    {
        $breakdown = $this->getPaymentFeeBreakdown($paymentConfigName, $paidAmount);
        if ((string) $order->module !== 'ssbpaymenthub') {
            return $breakdown;
        }
        $hub = Module::getInstanceByName('ssbpaymenthub');
        if (!Validate::isLoadedObject($hub) || !method_exists($hub, 'getBalancePaymentFeeSnapshot')) {
            return $breakdown;
        }
        // Hub validates receipt identity, verified transaction, and fee application.
        // Null identifies historical receipts that have no frozen fee information.
        $snapshot = $hub->getBalancePaymentFeeSnapshot($payment, $order);
        if ($snapshot === null) {
            return $breakdown;
        }
        if (!is_array($snapshot)
            || !isset($snapshot['currency_id'])
            || (int) $snapshot['currency_id'] !== (int) $order->id_currency
            || (int) $payment->id_currency !== (int) $order->id_currency) {
            throw new RuntimeException('Invalid balance payment fee currency.');
        }
        foreach (array('principal_amount', 'customer_fee_amount', 'gross_amount') as $field) {
            if (!isset($snapshot[$field]) || !is_scalar($snapshot[$field])
                || !is_numeric($snapshot[$field]) || !is_finite((float) $snapshot[$field])) {
                throw new RuntimeException('Invalid balance payment fee amount.');
            }
        }
        $principal = (float) $snapshot['principal_amount'];
        $customerFee = (float) $snapshot['customer_fee_amount'];
        $gross = (float) $snapshot['gross_amount'];
        if ($principal <= 0 || $customerFee < 0 || $gross <= 0
            || round($principal + $customerFee, 6) !== round($gross, 6)
            || round($gross, 6) !== round((float) $payment->amount, 6)) {
            throw new RuntimeException('Balance payment fee amounts do not match the receipt.');
        }

        $principalAmount = round($this->getOrderPriceInHesabfaDefaultCurrency($principal, (int) $order->id));
        $customerFeeAmount = round($this->getOrderPriceInHesabfaDefaultCurrency($customerFee, (int) $order->id));
        $grossAmount = round($this->getOrderPriceInHesabfaDefaultCurrency($gross, (int) $order->id));
        $paidAmount = round((float) $paidAmount);
        if (!is_finite($principalAmount) || !is_finite($customerFeeAmount) || !is_finite($grossAmount) || !is_finite($paidAmount)
            || $principalAmount <= 0 || $customerFeeAmount < 0 || $grossAmount <= 0
            || abs($grossAmount - $paidAmount) > 1
            || abs($principalAmount + $customerFeeAmount - $grossAmount) > 1) {
            throw new RuntimeException('Balance payment fee currency conversion does not match.');
        }

        $breakdown['invoice_payment_amount'] = $principalAmount;
        $breakdown['customer_charge_percent'] = round(($customerFee / $principal) * 100, 6);
        $breakdown['income_amount'] = 0;
        $breakdown['income_percent'] = 0;
        $breakdown['expense_amount'] = 0;
        $breakdown['expense_percent'] = 0;
        if ($customerFee > 0) {
            $breakdown['fee_payer'] = 'customer';
            $breakdown['transaction_fee'] = 0;
            // Match the native customer-pays calculation, preserving the actual
            // recorded principal instead of dividing by a mutable charge rate.
            $gatewayFee = round($this->getPaymentTransactionFee($paymentConfigName, $paidAmount));
            $margin = round($paidAmount - $gatewayFee - $principalAmount);
            $breakdown['income_amount'] = max(0, $margin);
            $breakdown['income_percent'] = $breakdown['income_amount'] > 0
                ? round(($breakdown['income_amount'] / $principalAmount) * 100, 6) : 0;
            $breakdown['income_account_path'] = trim((string) Configuration::get($paymentConfigName . '_INCOME_ACCOUNT_PATH'));
            $breakdown['income_contact_code'] = trim((string) Configuration::get($paymentConfigName . '_FEE_INCOME_CONTACT_CODE'));
            $breakdown['expense_amount'] = max(0, -$margin);
            $breakdown['expense_percent'] = round(($breakdown['expense_amount'] / $principalAmount) * 100, 6);
            $breakdown['expense_account_path'] = trim((string) Configuration::get($paymentConfigName . '_EXPENSE_ACCOUNT_PATH'));
        } else {
            $breakdown['fee_payer'] = 'merchant';
            $breakdown['transaction_fee'] = round($this->getPaymentTransactionFee($paymentConfigName, $paidAmount));
        }
        return $breakdown;
    }


    public function getPaymentConfigByOrderPayment($id_order, $paymentMethod)
    {
        $id_order = (int) $id_order;
        $paymentMethod = trim((string) $paymentMethod);

        if (!$id_order || empty($paymentMethod)) {
            return false;
        }

        $moduleName = trim((string) HesabfaPrestashopRepository::getOrderModuleName($id_order));

        if ($moduleName === '') {
            return false;
        }

        if ($moduleName === 'ssbpaymenthub') {
            $providerMethod = $this->resolveSsbPaymentHubMethod($id_order, $paymentMethod);
            if (is_array($providerMethod) && !empty($providerMethod['id'])) {
                $configurationName = (string) $providerMethod['id'];

                return array(
                    'configuration_name' => $configurationName,
                    'bank_code' => Configuration::get($configurationName),
                    'module' => $moduleName,
                    'payment' => isset($providerMethod['provider_name'])
                        ? (string) $providerMethod['provider_name']
                        : (string) $providerMethod['name'],
                    'gateway' => (string) $providerMethod['gateway'],
                );
            }
        }

        $paymentName = $this->normalizePaymentName(
            $paymentMethod,
            $moduleName
        );

        $configurationName = $this->getPaymentConfigName(
            $moduleName,
            $paymentName
        );

        $bankCode = Configuration::get($configurationName);

        /*
         * psy_paymenthelper may save a short payment title on the order
         * (for example "تارا") while exposing a longer display title in
         * the module settings (for example "درگاه پرداخت تارا").
         *
         * Resolve the currently active method before accepting the direct
         * short-title key. A historical key can still contain a bank code
         * and obsolete fee settings, so treating it as authoritative would
         * silently shadow the active gateway configuration.
         */
        if ($moduleName === 'psy_paymenthelper') {
            $lookupName = $this->normalizePaymentLookupName($paymentName, $moduleName);

            foreach ($this->getPaymentMethodsName() as $configuredMethod) {
                if (
                    empty($configuredMethod['module'])
                    || (string) $configuredMethod['module'] !== $moduleName
                    || empty($configuredMethod['id'])
                ) {
                    continue;
                }

                $configuredLookupName = $this->normalizePaymentLookupName(
                    isset($configuredMethod['name']) ? $configuredMethod['name'] : '',
                    $moduleName
                );

                if ($lookupName === '' || $configuredLookupName !== $lookupName) {
                    continue;
                }

                $configurationName = (string) $configuredMethod['id'];
                $bankCode = Configuration::get($configurationName);
                $paymentName = isset($configuredMethod['name'])
                    ? (string) $configuredMethod['name']
                    : $paymentName;
                break;
            }
        }

        return array(
            'configuration_name' => $configurationName,
            'bank_code' => $bankCode,
            'module' => $moduleName,
            'payment' => $paymentName,
        );
    }

    private function resolveSsbPaymentHubMethod($idOrder, $paymentMethod)
    {
        $paymentHubMethods = $this->getSsbPaymentHubMethods();
        if (empty($paymentHubMethods)) {
            return null;
        }

        try {
            $paymentHubModule = Module::getInstanceByName('ssbpaymenthub');
            if (
                Validate::isLoadedObject($paymentHubModule)
                && method_exists($paymentHubModule, 'getProviderPaymentMethodForOrder')
            ) {
                $resolved = $paymentHubModule->getProviderPaymentMethodForOrder((int) $idOrder);
                $resolvedCode = is_array($resolved) && isset($resolved['code'])
                    ? strtolower(trim((string) $resolved['code']))
                    : '';

                foreach ($paymentHubMethods as $method) {
                    if ($resolvedCode !== '' && (string) $method['gateway'] === $resolvedCode) {
                        return $method;
                    }
                }
            }
        } catch (Throwable $e) {
            // Fall back to the order payment title for older hub versions.
        }

        $lookupName = $this->normalizePaymentLookupName($paymentMethod, 'ssbpaymenthub');
        if ($lookupName === '') {
            return null;
        }

        foreach ($paymentHubMethods as $method) {
            $configuredLookupName = $this->normalizePaymentLookupName(
                isset($method['provider_name'])
                    ? $method['provider_name']
                    : (isset($method['name']) ? $method['name'] : ''),
                'ssbpaymenthub'
            );
            if ($configuredLookupName === $lookupName) {
                return $method;
            }
        }

        return null;
    }

    private function normalizePaymentLookupName($paymentName, $moduleName = null)
    {
        $paymentName = $this->normalizePaymentName($paymentName, $moduleName);
        $paymentName = preg_replace('/^درگاه\s+پرداخت\s+/u', '', $paymentName);
        $paymentName = preg_replace('/\s+/u', ' ', trim((string) $paymentName));

        return function_exists('mb_strtolower')
            ? mb_strtolower($paymentName, 'UTF-8')
            : strtolower($paymentName);
    }

    public function getInvoiceCodeByOrderId($id_order)
    {
        return HesabfaMappingRepository::getHesabfaCode('order', $id_order);
    }

    public function getOrderPriceInHesabfaDefaultCurrency($price, $id_order)
    {
        if (!isset($price) || !isset($id_order)) {
            return false;
        }

        $order = new Order($id_order);
        $price = $price * (int)$order->conversion_rate;
        $price = $this->getPriceInHesabfaDefaultCurrency($price);

        return $price;
    }
}

