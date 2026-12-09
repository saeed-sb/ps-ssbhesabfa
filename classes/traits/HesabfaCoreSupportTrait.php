<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

trait HesabfaCoreSupportTrait
{
    public static function getLogLevelFromSeverity($severity)
    {
        return HesabfaLogService::getLogLevelFromSeverity($severity);
    }

    public static function getSeverityFromLogLevel($level)
    {
        return HesabfaLogService::getSeverityFromLogLevel($level);
    }

    public static function addLegacyLog($message, $severity = 1, $errorCode = null, $objectType = null, $objectId = null, $allowDuplicate = false, array $options = array())
    {
        self::addModuleLog($message, $severity, $errorCode, $objectType, $objectId, $options);
        return true;
    }

    public static function addModuleLog($message, $severity = 1, $errorCode = null, $objectType = null, $objectId = null, array $options = array())
    {
        return HesabfaLogService::addModuleLog($message, $severity, $errorCode, $objectType, $objectId, $options);
    }

    public static function normalizeLogMessage($message)
    {
        return HesabfaTextHelper::normalizeLogMessage($message);
    }



    public static function getObjectId($type, $id_ps, $id_ps_attribute = 0)
    {
        return HesabfaMappingRepository::getObjectRowId($type, $id_ps, $id_ps_attribute);
    }

    public static function getObjectIdByCode($type, $id_hesabfa)
    {
        return HesabfaMappingRepository::getObjectRowIdByCode($type, $id_hesabfa);
    }

    public static function getProductAttributesObjectId($id_ps)
    {
        return HesabfaMappingRepository::getProductAttributeRowIds($id_ps);
    }

    public static function getPriceInHesabfaDefaultCurrency($price)
    {
        if (!isset($price)) {
            return false;
        }

        $currency = new Currency(Configuration::get('SSBHESABFA_HESABFA_DEFAULT_CURRENCY'));
        if (!Validate::isLoadedObject($currency) || (float) $currency->conversion_rate == 0.0) {
            return (float) $price;
        }

        return (float) $price * (float) $currency->conversion_rate;
    }

    public static function getPriceInPrestashopDefaultCurrency($price)
    {
        if (!isset($price)) {
            return false;
        }

        $currency = new Currency(Configuration::get('SSBHESABFA_HESABFA_DEFAULT_CURRENCY'));
        if (!Validate::isLoadedObject($currency) || (float) $currency->conversion_rate == 0.0) {
            return (float) $price;
        }

        return (float) $price / (float) $currency->conversion_rate;
    }

    private function renderTemplateText($template, array $vars)
    {
        return HesabfaTextHelper::renderTemplate($template, $vars);
    }

    protected function normalizeHesabfaResponse($response, $context = null, $objectType = null, $objectId = null)
    {
        $normalized = HesabfaApiResponse::normalize($response);
        if ($context !== null && !HesabfaApiResponse::isSuccess($normalized)) {
            self::addModuleLog($context . ': ' . HesabfaApiResponse::getErrorMessage($normalized), 'ERROR', HesabfaApiResponse::getErrorCode($normalized), $objectType, $objectId);
        }
        return $normalized;
    }

    protected function isHesabfaSuccess($response)
    {
        return HesabfaApiResponse::isSuccess($response);
    }

    protected function getHesabfaErrorMessage($response)
    {
        return HesabfaApiResponse::getErrorMessage($response);
    }

    protected function buildOperationKey($type, array $parts)
    {
        $clean = array();
        foreach ($parts as $part) { $clean[] = preg_replace('/[^A-Za-z0-9_.:-]/', '_', (string) $part); }
        return substr($type . ':' . implode(':', $clean), 0, 190);
    }

    protected function getCompletedOperation($operationKey)
    {
        return HesabfaOperationRepository::getSuccessful($operationKey);
    }

    protected function getOperationByKey($operationKey)
    {
        return HesabfaOperationRepository::getByKey($operationKey);
    }

    protected function startOperation($operationKey, $operationType, $objectType = null, $objectId = null, ?array $paymentPlan = null)
    {
        if (HesabfaOperationRepository::start($operationKey, $operationType, $objectType, $objectId, $paymentPlan)) { return true; }
        $row = HesabfaOperationRepository::getByKey($operationKey);
        $reconcile = $row && $row['status'] === 'needs_attention';
        $message = $reconcile ? 'Financial operation requires external reconciliation before retry.' : 'Financial operation could not be claimed; retry after the current owner finishes.';
        HesabfaApiResponse::normalize((object)array('Success'=>false, 'ErrorCode'=>$reconcile?'FINANCIAL_RECONCILIATION_REQUIRED':'FINANCIAL_OPERATION_BUSY', 'ErrorMessage'=>$message));
        if ($reconcile) { $this->addFollowUpIssue('financial_reconciliation_required', $message, $objectType, $objectId, $operationKey, 'ERROR'); }
        return false;
    }

    protected function finishOperation($operationKey, $status, $message = null, $externalReference = null)
    {
        $result = HesabfaOperationRepository::finish($operationKey, $status, $message, $externalReference);
        if ($status === 'success') {
            HesabfaIssueRepository::resolveByOperationKey($operationKey);
        }
        return $result;
    }

    protected function addFollowUpIssue($issueType, $message, $objectType = null, $objectId = null, $operationKey = null, $severity = 'ERROR')
    {
        $level = self::getLogLevelFromSeverity($severity);
        HesabfaIssueRepository::add($issueType, $level, $message, $objectType, $objectId, $operationKey);
        self::addModuleLog($message, $level, null, $objectType, $objectId);
    }

    public function isHesabfaSyncEnabled()
    {
        return (bool) Configuration::get('SSBHESABFA_SYNC_ENABLED');
    }

    public function isHesabfaApiConfigured()
    {
        $apiKey = trim((string) Configuration::get('SSBHESABFA_ACCOUNT_API'));
        $loginToken = trim((string) Configuration::get('SSBHESABFA_ACCOUNT_TOKEN'));
        $userId = trim((string) Configuration::get('SSBHESABFA_ACCOUNT_USERNAME'));
        $password = trim((string) Configuration::get('SSBHESABFA_ACCOUNT_PASSWORD'));

        return $apiKey !== '' && ($loginToken !== '' || ($userId !== '' && $password !== ''));
    }

    public function canQueueHesabfaSync()
    {
        return $this->isHesabfaSyncEnabled() && $this->isHesabfaApiConfigured();
    }

    protected function addProductMappingNotices(array $result)
    {
        if (empty($result['messages']) && empty($result['errors'])) {
            return;
        }
        $payload = array(
            'messages' => isset($result['messages']) ? array_values($result['messages']) : array(),
            'errors' => isset($result['errors']) ? array_values($result['errors']) : array(),
        );
        $this->context->cookie->ssbhesabfa_product_mapping_notices = json_encode($payload);
        $this->context->cookie->write();
    }

    protected function consumeProductMappingNotices()
    {
        $notices = array('messages' => array(), 'errors' => array());
        if (!empty($this->context->cookie->ssbhesabfa_product_mapping_notices)) {
            $decoded = json_decode($this->context->cookie->ssbhesabfa_product_mapping_notices, true);
            if (is_array($decoded)) {
                $notices['messages'] = !empty($decoded['messages']) && is_array($decoded['messages']) ? $decoded['messages'] : array();
                $notices['errors'] = !empty($decoded['errors']) && is_array($decoded['errors']) ? $decoded['errors'] : array();
            }
            unset($this->context->cookie->ssbhesabfa_product_mapping_notices);
            $this->context->cookie->write();
        }
        return $notices;
    }

    private $ssbAdminSection = null;

    public function renderAdminControllerContent($section)
    {
        $map = $this->getAdminControllerMap();
        if (!is_string($section) || !isset($map[$section])) {
            return $this->displayError($this->l('Access denied.'));
        }
        // Bind this dispatch to the controller, never to a POST section selector.
        $this->ssbAdminSection = $section;
        try { return $this->getContent(); }
        finally { $this->ssbAdminSection = null; }
    }

    protected function employeeCanAccessAdminController($controller, $action = 'view')
    {
        return HesabfaSecurity::employeeCan($this->context, $controller, $action);
    }

    public function canAdminAction($section, $action = 'edit')
    {
        $map = $this->getAdminControllerMap();
        return isset($map[$section])
            && $this->employeeCanAccessAdminController($map[$section], 'view')
            && $this->employeeCanAccessAdminController($map[$section], $action);
    }

    protected function authorizeAdminRequest()
    {
        $section = $this->getActiveAdminSection();
        $map = $this->getAdminControllerMap();
        if (!isset($map[$section]) || !$this->canAdminAction($section, 'view')) { return false; }
        $actions = array(
            'ModuleConfig' => array('Settings', 'edit'),
            'ModuleBank' => array('Payments', 'edit'),
            'ModuleAccountingText' => array('Settings', 'edit'),
            'ModuleItem' => array('Settings', 'edit'),
            'ModuleContact' => array('Settings', 'edit'),
            'ModuleInvoice' => array('Settings', 'edit'),
            'ModuleFreightPerson' => array('Settings', 'edit'),
            'ModuleManualGatewayPayment' => array('ManualPayment', 'add'),
            'ExportProducts' => array('Sync', 'edit'),
            'SetOpeningQuantity' => array('Sync', 'edit'),
            'ExportCustomers' => array('Sync', 'edit'),
            'ExportInvoices' => array('Sync', 'edit'),
            'SyncChanges' => array('Sync', 'edit'),
            'RepairItemCodes' => array('Sync', 'edit'),
            'ApplyItemCodeMismatch' => array('Sync', 'edit'),
            'DismissItemCodeMismatch' => array('Sync', 'edit'),
            'SyncProducts' => array('Sync', 'edit'),
            'RequeueJob' => array('Queue', 'edit'),
            'MarkJobDead' => array('Queue', 'delete'),
            'RunJob' => array('Queue', 'edit'),
            'RunPendingJobs' => array('Queue', 'edit'),
            'RequeueInternalApiRequest' => array('Queue', 'edit'),
            'MarkInternalApiRequestDead' => array('Queue', 'delete'),
            'RunInternalApiRequest' => array('Queue', 'edit'),
            'RunPendingInternalApiRequests' => array('Queue', 'edit'),
            'ClearModuleLogs' => array('Logs', 'delete'),
            'ResolveIssue' => array('Logs', 'edit'),
            'RetryIssue' => array('Logs', 'edit'),
        );
        foreach ($actions as $submit => $required) {
            if (!Tools::isSubmit('submitSsbhesabfa' . $submit)) { continue; }
            if (!$this->canAdminAction($required[0], $required[1])) { return false; }
            $controller = isset($this->context->controller->controller_name)
                ? $this->context->controller->controller_name : $map[$section];
            if (!HesabfaSecurity::validAdminPost($controller)) { return false; }
        }
        return true;
    }

    protected function getAdminControllerMap()
    {
        return array(
            'Dashboard' => 'AdminSsbHesabfaDashboard',
            'Settings' => 'AdminSsbHesabfaSettings',
            'Payments' => 'AdminSsbHesabfaPayments',
            'ManualPayment' => 'AdminSsbHesabfaManualPayment',
            'Sync' => 'AdminSsbHesabfaSync',
            'Queue' => 'AdminSsbHesabfaQueue',
            'InternalApi' => 'AdminSsbHesabfaInternalApi',
            'Logs' => 'AdminSsbHesabfaLogs',
        );
    }

    protected function getControllerBySection($section)
    {
        $map = $this->getAdminControllerMap();
        return isset($map[$section]) ? $map[$section] : $map['Dashboard'];
    }

    protected function getControllerByForm($form)
    {
        $map = array(
            'Config' => 'AdminSsbHesabfaSettings',
            'Item' => 'AdminSsbHesabfaSettings',
            'Contact' => 'AdminSsbHesabfaSettings',
            'Invoice' => 'AdminSsbHesabfaSettings',
            'FreightPerson' => 'AdminSsbHesabfaSettings',
            'AccountingText' => 'AdminSsbHesabfaSettings',
            'Bank' => 'AdminSsbHesabfaPayments',
            'ManualGatewayPayment' => 'AdminSsbHesabfaManualPayment',
        );

        return isset($map[$form]) ? $map[$form] : 'AdminSsbHesabfaDashboard';
    }

    protected function getAdminSectionUrl($section)
    {
        return $this->context->link->getAdminLink($this->getControllerBySection($section));
    }

    protected function getCachedApiResponse($cacheKey, $methodName, $ttl = self::HESABFA_CACHE_TTL, $forceRefresh = false)
    {
        $cacheKey = 'SSBHESABFA_CACHE_' . strtoupper($cacheKey);

        if (!$forceRefresh) {
            $cached = Configuration::get($cacheKey);
            if (!empty($cached)) {
                $payload = json_decode($cached);
                if (is_object($payload) && isset($payload->time) && isset($payload->response)) {
                    if ((time() - (int) $payload->time) <= (int) $ttl) {
                        return $payload->response;
                    }
                }
            }
        }

        if (!Configuration::get('SSBHESABFA_LIVE_MODE')) {
            return (object) array('Success' => false, 'ErrorCode' => 'NOT_CONNECTED', 'ErrorMessage' => 'Hesabfa API is not connected.');
        }

        try {
            $hesabfaApi = new HesabfaApi();
            if (!method_exists($hesabfaApi, $methodName)) {
                return (object) array('Success' => false, 'ErrorCode' => 'INVALID_CACHE_METHOD', 'ErrorMessage' => 'Invalid Hesabfa cache method.');
            }

            $response = $hesabfaApi->$methodName();
            if (is_object($response) && isset($response->Success) && $response->Success) {
                Configuration::updateValue($cacheKey, json_encode(array(
                    'time' => time(),
                    'response' => $response,
                )));
            }

            return $response;
        } catch (Exception $e) {
            self::addLegacyLog('Failed to refresh Hesabfa cached data. Method: ' . $methodName . '. Details: ' . $e->getMessage(), 2, 'CACHE_REFRESH_FAILED', 'System', null, true);
            return (object) array('Success' => false, 'ErrorCode' => 'CACHE_REFRESH_FAILED', 'ErrorMessage' => $e->getMessage());
        }
    }

    protected function formatAdminDate($date, $full = true)
    {
        return HesabfaDateHelper::formatAdminDate($date, $full);
    }

    protected function formatAdminTime($date)
    {
        return HesabfaDateHelper::formatAdminTime($date);
    }

    public function formatAdminDateTimePublic($date)
    {
        return $this->formatAdminDateTime($date);
    }

    protected function formatAdminDateTime($date)
    {
        $datePart = HesabfaDateHelper::formatAdminDate($date, false);
        $timePart = HesabfaDateHelper::formatAdminTime($date);
        return trim($datePart . ' ' . $timePart);
    }

    protected function getCachedBanks()
    {
        return $this->getCachedApiResponse('BANKS', 'settingGetBanks');
    }

    protected function getCachedSalesmen()
    {
        return $this->getCachedApiResponse('SALESMEN', 'settingGetSalesmen');
    }

    protected function getCachedProjects()
    {
        return $this->getCachedApiResponse('PROJECTS', 'settingGetProjects');
    }

    protected function getCachedFiscalYear()
    {
        return $this->getCachedApiResponse('FISCAL_YEAR', 'settingGetFiscalYear');
    }

    protected function getCachedBusinessInfo()
    {
        return $this->getCachedApiResponse('BUSINESS_INFO', 'settingGetBusinessInfo');
    }

    protected function getHesabfaBusinessHeaderInfo()
    {
        if (!Configuration::get('SSBHESABFA_LIVE_MODE')) {
            return array();
        }

        $response = $this->getCachedBusinessInfo();
        if (!is_object($response) || empty($response->Success) || !isset($response->Result) || !is_object($response->Result)) {
            return array();
        }

        $result = $response->Result;
        return array(
            'name' => isset($result->Name) ? (string) $result->Name : '',
            'legal_name' => isset($result->LegalName) ? (string) $result->LegalName : '',
            'calendar' => isset($result->Calendar) ? (string) $result->Calendar : '',
            'currency' => isset($result->Currency) ? (string) $result->Currency : '',
            'subscription' => isset($result->Subscription) ? (string) $result->Subscription : '',
            'credit' => isset($result->Credit) ? (string) $result->Credit : '',
            'expire_date' => isset($result->ExpireDate) ? $this->formatAdminDate((string) $result->ExpireDate, false) : '',
            'expire_date_raw' => isset($result->ExpireDate) ? (string) $result->ExpireDate : '',
        );
    }

    protected function getActiveAdminSection()
    {
        if ($this->ssbAdminSection !== null) { return $this->ssbAdminSection; }
        $activeSection = Tools::getValue('ssb_admin_section', Tools::getValue('form_tab', 'Dashboard'));
        if (!is_string($activeSection)) { return ''; }
        $legacyMap = array(
            'Home' => 'Dashboard',
            'Config' => 'Settings',
            'Item' => 'Settings',
            'Contact' => 'Settings',
            'Invoice' => 'Settings',
            'FreightPerson' => 'Settings',
            'AccountingText' => 'Settings',
            'Bank' => 'Payments',
            'ManualGatewayPayment' => 'ManualPayment',
            'Export' => 'Sync',
            'Queue' => 'Queue',
            'InternalApi' => 'InternalApi',
        );

        if (isset($legacyMap[$activeSection])) {
            $activeSection = $legacyMap[$activeSection];
        }

        if (Configuration::get('SSBHESABFA_LIVE_MODE') != 1 && $activeSection !== 'Settings' && $activeSection !== 'InternalApi' && $activeSection !== 'Queue') {
            $activeSection = 'Settings';
        }

        return $activeSection;
    }

    protected function getFormsForSection($section)
    {
        if ($section === 'Settings') {
            $forms = array('Config');
            if (Configuration::get('SSBHESABFA_LIVE_MODE') == 1) {
                $forms = array_merge($forms, array('Item', 'Contact', 'Invoice', 'FreightPerson', 'AccountingText'));
            }
            return $forms;
        }

        if ($section === 'Payments') {
            return array('Bank');
        }

        if ($section === 'ManualPayment') {
            return array('ManualGatewayPayment');
        }

        return array();
    }

    /** Encode untrusted text at the final HTML boundary, including on legacy PrestaShop. */
    private function escapeAdminAlertText($value)
    {
        $text = is_scalar($value) ? (string) $value : '';
        if (strlen($text) > 4096) {
            $text = substr($text, 0, 4096) . '…';
        }

        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    protected function displayHesabfaInformation($message)
    {
        $message = $this->escapeAdminAlertText($message);
        if (method_exists($this, 'displayInformation')) {
            return $this->displayInformation($message);
        }

        return '<div class="alert alert-info">' . $message . '</div>';
    }

    protected function renderHesabfaWebhookResult($result)
    {
        if (!is_array($result)) {
            return $this->displayError(
                $this->l('Hesabfa change sync returned an invalid result. Check Logs and Queue.')
            );
        }

        $received = isset($result['received_count']) ? (int) $result['received_count'] : 0;
        $processed = isset($result['processed_count']) ? (int) $result['processed_count'] : 0;
        $failed = isset($result['failed_count']) ? (int) $result['failed_count'] : 0;
        $remaining = isset($result['remaining_count']) ? (int) $result['remaining_count'] : 0;
        $checkpoint = isset($result['last_checkpoint']) ? (int) $result['last_checkpoint'] : 0;
        $failedChangeId = isset($result['failed_change_id']) ? (int) $result['failed_change_id'] : 0;
        $lastError = isset($result['last_error']) ? $this->escapeAdminAlertText($result['last_error']) : '';
        if ($lastError === '') {
            $lastError = $this->l('Unknown Hesabfa sync error.');
        }

        if (empty($result['api_success'])) {
            return $this->displayError(sprintf(
                $this->l('Hesabfa changes could not be fetched. Error: %s'),
                $lastError
            ));
        }

        if ($failed > 0) {
            if ($failedChangeId > 0) {
                return $this->displayWarning(sprintf(
                    $this->l('Hesabfa changes were only partially synced. Change ID %d failed: %s. Check Logs and Queue.'),
                    $failedChangeId,
                    $lastError
                ));
            }

            return $this->displayWarning(sprintf(
                $this->l('Hesabfa changes were only partially synced: %s. Check Logs and Queue.'),
                $lastError
            ));
        }

        if ($remaining > 0) {
            return $this->displayWarning(sprintf(
                $this->l('Hesabfa change sync is incomplete. Processed: %d. Remaining: %d. Run sync again and check Logs and Queue.'),
                $processed,
                $remaining
            ));
        }

        if ($received === 0 && $processed === 0) {
            return $this->displayHesabfaInformation($this->l('No new Hesabfa changes.'));
        }

        if (!empty($result['success'])) {
            return $this->displayConfirmation(sprintf(
                $this->l('Hesabfa changes synced successfully. Received: %d. Processed: %d. Checkpoint: %d.'),
                $received,
                $processed,
                $checkpoint
            ));
        }

        return $this->displayError(
            $this->l('Hesabfa change sync did not complete successfully. Check Logs and Queue.')
        );
    }

    public function getContent()
    {
        if (!HesabfaSecurity::isSingleShop()) {
            return $this->displayError($this->l('Hesabfa supports a single PrestaShop shop only. Multiple shops require separate installations.'));
        }
        if (!$this->authorizeAdminRequest()) {
            http_response_code(403);
            return $this->displayError($this->l('Access denied.'));
        }

        if (!extension_loaded('curl')) {
            return $this->displayError($this->l('cURL is not enabled. You should enable it before using this module.'));
        }


        $output = '';
        $output .= $this->getBankFormStyle();

        //show error if store installed in local
        $shop_domain = Configuration::get('PS_SHOP_DOMAIN');
        if ($shop_domain === '127.0.0.1' || $shop_domain === 'localhost') {
            $output .= $this->displayWarning($this->l('Your store is installed on localhost, Hesabfa changes will not be applied to the store.'));
        }


        //Submits
        if (((bool)Tools::isSubmit('submitSsbhesabfaModuleConfig')) == true) {
            $this->setConfigFormsValues('Config');
            $connection = $this->setChangeHook();
            //check if internet connection fail
            if (is_object($connection)) {
                if ($connection->Success) {
                    $output .= $this->displayConfirmation($this->l('API Setting updated. Test Successfully'));
                } else {
                    $output .= $this->displayError(
                        $this->l('Connecting to Hesabfa fail.') . ' ' . $this->l('Error Code: ')
                        . $this->escapeAdminAlertText($connection->ErrorCode) . '. ' . $this->l('Error Message: ')
                        . $this->escapeAdminAlertText($connection->ErrorMessage)
                    );
                }
            } else {
                $output .= $this->displayError($this->l('Connecting to Hesabfa fail. Please check your Internet connection.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaModuleBank')) == true) {
            try {
                if ($this->setConfigFormsValues('Bank')) {
                    $output .= $this->displayConfirmation($this->l('Payments Methods Setting updated.'));
                } else {
                    $output .= $this->displayError($this->l('Payment settings could not be saved. Review the values and try again.'));
                }
            } catch (InvalidArgumentException $e) {
                $output .= $this->displayError($this->escapeAdminAlertText($e->getMessage()));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaModuleManualGatewayPayment')) == true) {
            if (Configuration::get('SSBHESABFA_LIVE_MODE')) {
                $manualPaymentResult = $this->processManualGatewayPayment();

                if ($manualPaymentResult['success']) {
                    $output .= $this->displayConfirmation($this->escapeAdminAlertText($manualPaymentResult['message']));
                } else {
                    $output .= $this->displayError($this->escapeAdminAlertText($manualPaymentResult['message']));
                }
            } else {
                $output .= $this->displayWarning($this->l('The API Connection must be connected before registering manual gateway payments.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaModuleAccountingText')) == true) {
            $this->setConfigFormsValues('AccountingText');
            $output .= $this->displayConfirmation($this->l('Accounting text settings updated.'));
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaModuleItem')) == true) {
            if ($this->setConfigFormsValues('Item')) {
                $output .= $this->displayConfirmation($this->l('Catalog Setting updated.'));
            } else {
                $output .= $this->displayError($this->l('Catalog settings could not be applied completely. Review module logs and save again to retry.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaModuleContact')) == true) {
            $this->setConfigFormsValues('Contact');
            $output .= $this->displayConfirmation($this->l('Customers Setting updated.'));
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaModuleInvoice')) == true) {
            try {
                if ($this->setConfigFormsValues('Invoice')) {
                    $output .= $this->displayConfirmation($this->l('Invoice Setting updated.'));
                } else {
                    $output .= $this->displayError($this->l('Invoice settings could not be saved completely. Review the values and save again.'));
                }
            } catch (InvalidArgumentException $e) {
                $output .= $this->displayError($this->escapeAdminAlertText($e->getMessage()));
            } catch (RuntimeException $e) {
                $output .= $this->displayError($this->l('Invoice settings could not be saved completely. Review the values and save again.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaModuleFreightPerson')) == true) {
            try {
                if ($this->setConfigFormsValues('FreightPerson')) {
                    $output .= $this->displayConfirmation($this->l('Carrier accounting settings updated.'));
                } else {
                    $output .= $this->displayError($this->l('Carrier accounting settings could not be saved completely. Review the values and save again.'));
                }
            } catch (InvalidArgumentException $e) {
                $output .= $this->displayError($this->escapeAdminAlertText($e->getMessage()));
            } catch (RuntimeException $e) {
                $output .= $this->displayError($this->l('Carrier accounting settings could not be saved completely. Review the values and save again.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaExportProducts')) == true) {
            if (Configuration::get('SSBHESABFA_LIVE_MODE')) {
                $exportProducts = $this->exportProducts();
                if ($exportProducts) {
                    $output .= $this->displayConfirmation($this->l('Products exported to Hesabfa successfully.'));
                } else {
                    $output .= $this->displayError($this->escapeAdminAlertText($exportProducts));
                }
            } else {
                $output .= $this->displayWarning($this->l('The API Connection must be connected before export Products.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaSetOpeningQuantity')) == true) {
            if (Configuration::get('SSBHESABFA_LIVE_MODE')) {
                $setOpeningQuantity = $this->setOpeningQuantity();
                if ($setOpeningQuantity) {
                    $output .= $this->displayConfirmation($this->l('Products Opening Quantity exported to Hesabfa successfully.'));
                } else {
                    $output .= $this->displayError($this->escapeAdminAlertText($setOpeningQuantity));
                }
            } else {
                $output .= $this->displayWarning($this->l('The API Connection must be connected before export Products.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaExportCustomers')) == true) {
            if (Configuration::get('SSBHESABFA_LIVE_MODE')) {
                $exportCustomer = $this->exportCustomers();
                if ($exportCustomer) {
                    $output .= $this->displayConfirmation($this->l('Customers exported to Hesabfa successfully.'));
                } else {
                    $output .= $this->displayError($this->escapeAdminAlertText($exportCustomer));
                }
            } else {
                $output .= $this->displayWarning($this->l('The API Connection must be connected before export Customers.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaExportInvoices')) == true) {
            if (Configuration::get('SSBHESABFA_LIVE_MODE')) {
                $from_date = Tools::getValue('SSBHESABFA_SYNC_ORDER_FROM');
                if ($from_date == null) {
                    $output .= $this->displayError($this->l('Enter date from'));
                } elseif (!Validate::isDateFormat($from_date)) {
                    $output .= $this->displayError($this->l('Enter correct date format.'));
                } else {
                    $orders_id = $this->syncOrders($from_date);
                    if (is_array($orders_id) && empty($orders_id)) {
                        $output .= $this->displayConfirmation($this->l('No orders synced.'));
                    } elseif (is_array($orders_id) && !empty($orders_id)) {
                        $output .= $this->displayConfirmation($this->l('Orders synced with Hesabfa successfully. Orders ID: ') . $this->escapeAdminAlertText(implode(' - ', $orders_id)));
                    } elseif ($orders_id != false) {
                        $output .= $this->displayError($this->escapeAdminAlertText($orders_id));
                    }
                }
            } else {
                $output .= $this->displayWarning($this->l('The API Connection must be connected before sync Invoices.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaSyncChanges')) == true) {
            if (Configuration::get('SSBHESABFA_LIVE_MODE')) {
                include(_PS_MODULE_DIR_ . 'ssbhesabfa/classes/HesabfaWebhook.php');
                $webhook = new HesabfaWebhook();
                $output .= $this->renderHesabfaWebhookResult($webhook->getLastResult());
            } else {
                $output .= $this->displayWarning($this->l('The API Connection must be connected before sync Changes.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaRepairItemCodes')) == true) {
            if (Configuration::get('SSBHESABFA_LIVE_MODE')) {
                $mismatches = $this->getHesabfaItemCodeMismatches();
                $output .= $this->displayConfirmation($this->l('Item code mismatch scan completed. Found: ') . count($mismatches));
            } else {
                $output .= $this->displayWarning($this->l('The API Connection must be connected before scanning item code mismatches.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaApplyItemCodeMismatch')) == true) {
            if (Configuration::get('SSBHESABFA_LIVE_MODE')) {
                $applyResult = $this->applyHesabfaItemCodeMismatch(Tools::getValue('scan_id'));
                if ($applyResult['success']) {
                    $output .= $this->displayConfirmation($this->escapeAdminAlertText($applyResult['message']));
                } else {
                    $output .= $this->displayError($this->escapeAdminAlertText($applyResult['message']));
                }
            } else {
                $output .= $this->displayWarning($this->l('The API Connection must be connected before applying item code changes.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaDismissItemCodeMismatch')) == true) {
            $dismissResult = $this->dismissHesabfaItemCodeMismatch(Tools::getValue('scan_id'));
            if ($dismissResult['success']) {
                $output .= $this->displayConfirmation($this->escapeAdminAlertText($dismissResult['message']));
            } else {
                $output .= $this->displayError($this->escapeAdminAlertText($dismissResult['message']));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaRequeueJob')) == true) {
            $idJob=(int)Tools::getValue('id_ssb_hesabfa_job');
            if (HesabfaJobRepository::requeue($idJob,true)) $output.=$this->displayConfirmation($this->l('A new job operation was created with fresh request UUIDs.'));
            else $output.=$this->displayError($this->l('Job could not be requeued.'));
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaMarkJobDead')) == true) {
            $idJob = (int) Tools::getValue('id_ssb_hesabfa_job');
            if (HesabfaJobRepository::markDeadManually($idJob)) {
                $output .= $this->displayConfirmation($this->l('Job marked as dead.'));
            } else {
                $output .= $this->displayError($this->l('Job could not be marked as dead.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaRunJob')) == true) {
            $idJob = (int) Tools::getValue('id_ssb_hesabfa_job');
            $jobResult = $this->processSingleHesabfaJob($idJob);
            if ($jobResult['success']) {
                $output .= $this->displayConfirmation($this->escapeAdminAlertText($jobResult['message']));
            } else {
                $output .= $this->displayError($this->escapeAdminAlertText($jobResult['message']));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaRunPendingJobs')) == true) {
            $processed = $this->processPendingHesabfaJobs(20);
            $output .= $this->displayConfirmation($this->l('Pending Hesabfa jobs processed. Count: ') . (int) $processed);
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaRequeueInternalApiRequest')) == true) {
            $idRequest=(int)Tools::getValue('id_ssb_hesabfa_api_request');
            if (HesabfaInternalApiRequestRepository::requeue($idRequest)) $output.=$this->displayConfirmation($this->l('A new internal API operation was created with fresh request UUIDs.'));
            else $output.=$this->displayError($this->l('Internal API request could not be requeued.'));
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaMarkInternalApiRequestDead')) == true) {
            $idRequest = (int) Tools::getValue('id_ssb_hesabfa_api_request');
            if (HesabfaInternalApiRequestRepository::markDeadManually($idRequest)) {
                $output .= $this->displayConfirmation($this->l('Internal API request marked as dead.'));
            } else {
                $output .= $this->displayError($this->l('Internal API request could not be marked as dead.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaRunInternalApiRequest')) == true) {
            $idRequest = (int) Tools::getValue('id_ssb_hesabfa_api_request');
            $apiRequestResult = $this->processSingleInternalApiRequest($idRequest);
            if (!empty($apiRequestResult['success'])) {
                $output .= $this->displayConfirmation($this->escapeAdminAlertText($apiRequestResult['message']));
            } else {
                $output .= $this->displayError($this->escapeAdminAlertText($apiRequestResult['message']));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaRunPendingInternalApiRequests')) == true) {
            $processed = $this->processPendingInternalApiRequests(20);
            $output .= $this->displayConfirmation($this->l('Pending internal API requests processed. Count: ') . (int) $processed);
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaClearModuleLogs')) == true) {
            HesabfaLogRepository::clearAll();
            $output .= $this->displayConfirmation($this->l('Module logs cleared.'));
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaResolveIssue')) == true) {
            $idIssue = (int) Tools::getValue('id_ssb_hesabfa_issue');
            if ($idIssue > 0 && HesabfaIssueRepository::markResolved($idIssue)) {
                $output .= $this->displayConfirmation($this->l('Issue marked as resolved.'));
            } else {
                $output .= $this->displayError($this->l('Could not update the issue status.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaRetryIssue')) == true) {
            $idIssue = (int) Tools::getValue('id_ssb_hesabfa_issue');
            if ($idIssue > 0 && HesabfaIssueRepository::markRetrying($idIssue)) {
                $output .= $this->displayConfirmation($this->l('Issue marked for retry. Run the related sync or payment action again.'));
            } else {
                $output .= $this->displayError($this->l('Could not update the issue status.'));
            }
        } elseif (((bool)Tools::isSubmit('submitSsbhesabfaSyncProducts')) == true) {
            if (Configuration::get('SSBHESABFA_LIVE_MODE')) {
                $this->syncProducts();
                $output .= $this->displayConfirmation($this->l('Products synced with Hesabfa successfully.'));
            } else {
                $output .= $this->displayWarning($this->l('The API Connection must be connected before sync Products.'));
            }
        }

        $activeSection = $this->getActiveAdminSection();
        $isHesabfaConnected = (Configuration::get('SSBHESABFA_LIVE_MODE') == 1);

        // Render only the active section forms. This avoids unnecessary Hesabfa API calls while browsing admin pages.
        foreach (array('Bank', 'ManualGatewayPayment', 'Config', 'Item', 'Contact', 'Invoice', 'FreightPerson', 'AccountingText') as $form) {
            $this->context->smarty->assign($form, '');
        }
        foreach ($this->getFormsForSection($activeSection) as $form) {
            $this->context->smarty->assign($form, $this->renderForm($form));
        }

        $adminBaseUrl = $this->getAdminSectionUrl('Dashboard');
        $sectionUrls = array(
            'Dashboard' => $this->getAdminSectionUrl('Dashboard'),
            'Settings' => $this->getAdminSectionUrl('Settings'),
            'Payments' => $this->getAdminSectionUrl('Payments'),
            'ManualPayment' => $this->getAdminSectionUrl('ManualPayment'),
            'Sync' => $this->getAdminSectionUrl('Sync'),
            'Queue' => $this->getAdminSectionUrl('Queue'),
            'InternalApi' => $this->getAdminSectionUrl('InternalApi'),
            'Logs' => $this->getAdminSectionUrl('Logs'),
        );
        $sectionAllowed = array(
            'Dashboard' => $this->employeeCanAccessAdminController('AdminSsbHesabfaDashboard'),
            'Settings' => $this->employeeCanAccessAdminController('AdminSsbHesabfaSettings'),
            'Payments' => $this->employeeCanAccessAdminController('AdminSsbHesabfaPayments'),
            'ManualPayment' => $this->employeeCanAccessAdminController('AdminSsbHesabfaManualPayment'),
            'Sync' => $this->employeeCanAccessAdminController('AdminSsbHesabfaSync'),
            'Queue' => $this->employeeCanAccessAdminController('AdminSsbHesabfaQueue'),
            'InternalApi' => $this->employeeCanAccessAdminController('AdminSsbHesabfaInternalApi'),
            'Logs' => $this->employeeCanAccessAdminController('AdminSsbHesabfaLogs'),
        );

        if (!$isHesabfaConnected) {
            $sectionAllowed['Dashboard'] = false;
            $sectionAllowed['Payments'] = false;
            $sectionAllowed['ManualPayment'] = false;
            $sectionAllowed['Sync'] = false;
            $sectionAllowed['Logs'] = false;
        }

        $this->context->smarty->assign(array(
            'current_form_tab' => $activeSection,
            'admin_base_url' => $adminBaseUrl,
            'section_urls' => $sectionUrls,
            'section_allowed' => $sectionAllowed,
            'export_action_url' => $sectionUrls['Sync'],
            'sync_action_url' => $sectionUrls['Sync'],
            'logs_action_url' => $sectionUrls['Logs'],
            'internal_api_action_url' => $sectionUrls['Queue'],
            'queue_alert_html' => $this->getQueueAlertHtml($sectionUrls['Queue'], $sectionUrls['InternalApi']),
            'module_logs_html' => ($activeSection === 'Logs' ? $this->getModuleLogsHtml() : ''),
            'repair_mismatches_html' => ($activeSection === 'Sync' ? $this->getItemCodeMismatchHtml() : ''),
            'job_queue_html' => ($activeSection === 'Queue' ? $this->getQueueControllerHtml() : ''),
            'internal_api_html' => ($activeSection === 'InternalApi' ? $this->getInternalApiHtml() : ''),
            'hesabfa_business_info' => $this->getHesabfaBusinessHeaderInfo(),
            'live_mode' => Configuration::get('SSBHESABFA_LIVE_MODE'),
            'debug_mode' => Configuration::get('SSBHESABFA_DEBUG_MODE'),
            'module_ver' => $this->version,
            'module_version_info' => 'v' . $this->version,
            'is_rtl' => (bool) (isset($this->context->language->is_rtl) ? $this->context->language->is_rtl : false),
        ));

        //Show error when connection not stabilised
        if (Configuration::get('SSBHESABFA_LIVE_MODE') != 1) {
            $output .= $this->displayError($this->l('Connecting to Hesabfa fail. Please open the API tab and check your API Settings.'));
        }

        if (Configuration::get('SSBHESABFA_LIVE_MODE') == 1) {
            //Show error when current date not in Fiscal year
            if (!$this->isDateInFiscalYear(date('Y-m-d H:i:s'))) {
                $output .= $this->displayError($this->l('The fiscal year has passed or not arrived. Please check the fiscal year settings in Hesabfa'));
                if ($this->canAdminAction('Settings', 'edit')) { Configuration::updateValue('SSBHESABFA_LIVE_MODE', false); }
            }

            //Show error when Banks not mapped
            $payment_methods = $this->getPaymentMethodsName();
            foreach ($payment_methods as $method) {
                if (!Configuration::get($method['id'])) {
                    $output .= $this->displayError($this->l('Payment methods are not mapped with Banks. Please check setting in Payment Methods tab.'));
                    break;
                }
            }
        }

        // To load form inside your template
        $output .= $this->context->smarty->fetch($this->local_path.'views/templates/admin/configure.tpl');
        $output .= $this->getBankFeeToggleScript();

        // To return form html only
        return $output;
    }

    public function hookDisplayBackOfficeHeader()
    {
        if (Tools::getValue('module_name') == $this->name) {
            $this->context->controller->addJqueryUI('ui.datepicker');
        }
    }

}
