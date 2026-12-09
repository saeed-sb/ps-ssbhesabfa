<?php
if (!defined('_PS_VERSION_')) { exit; }

if (!class_exists('HesabfaWebhookRetryableException', false)) {
    class HesabfaWebhookRetryableException extends Exception
    {
    }
}

class HesabfaWebhookService
{
    const INGEST_PAGE_SIZE = 500;
    const MAX_CHANGE_BYTES = 32768;
    const MAX_RESPONSE_ITEMS = 10000;

    protected $handler;

    public function __construct($handler)
    {
        $this->handler = $handler;
    }

    protected function createResult($checkpoint)
    {
        return array(
            'success' => false,
            'api_success' => false,
            'received_count' => 0,
            'stored_count' => 0,
            'processed_count' => 0,
            'failed_count' => 0,
            'deferred_count' => 0,
            'superseded_count' => 0,
            'failed_change_id' => null,
            'last_error' => '',
            'last_checkpoint' => (int) $checkpoint,
            'pending_count' => 0,
            'running_count' => 0,
            'failed_total' => 0,
            'remaining_count' => 0,
        );
    }

    protected function finalizeResult($result)
    {
        $result['last_checkpoint'] = (int) Configuration::get('SSBHESABFA_LAST_LOG_CHECK_ID');
        $result['pending_count'] = HesabfaWebhookChangeRepository::countByStatuses('pending');
        $result['running_count'] = HesabfaWebhookChangeRepository::countByStatuses('running');
        $result['failed_total'] = HesabfaWebhookChangeRepository::countByStatuses('failed');
        $result['remaining_count'] = (int) $result['pending_count']
            + (int) $result['running_count']
            + (int) $result['failed_total'];
        $result['success'] = !empty($result['api_success'])
            && (int) $result['failed_count'] === 0
            && (int) $result['remaining_count'] === 0;

        return $result;
    }

    protected function failResult($result, $message, $changeId = null)
    {
        $result['failed_count'] = (int) $result['failed_count'] + 1;
        $result['failed_change_id'] = $changeId === null ? null : (int) $changeId;
        $result['last_error'] = trim((string) $message);

        return $result;
    }

    public function run()
    {
        if (!HesabfaSecurity::isOperational()) { return array("success"=>false, "last_error"=>"Module unavailable or multi-shop unsupported."); }
        if (!HesabfaWebhookChangeRepository::requestPull()) {
            return $this->finalizeResult($this->failResult($this->createResult(0), 'Could not queue the Hesabfa notification.'));
        }
        return $this->runScheduled(80, true);
    }

    public function runScheduled($limit, $manual = false)
    {
        if (!HesabfaSecurity::isOperational()) { return array("success"=>false, "last_error"=>"Module unavailable or multi-shop unsupported."); }
        $checkpoint = (int) Configuration::get('SSBHESABFA_LAST_LOG_CHECK_ID');
        $result = $this->createResult($checkpoint);
        if (!HesabfaWebhookChangeRepository::acquireProcessingLock()) {
            $result['deferred_count'] = 1;
            $result['last_error'] = 'Webhook processing is already running. Pending notifications will be checked by the scheduler.';
            return $this->finalizeResult($result);
        }

        try {
            $result['api_success'] = true;
            if (!HesabfaWebhookChangeRepository::journalAtCapacity()) {
                $cursor = HesabfaWebhookChangeRepository::claimPull($manual);
                if ($cursor !== null) {
                    try {
                        $result = $this->pullChanges(max($checkpoint, $cursor), $result);
                    } catch (Throwable $error) {
                        $result = $this->failResult($result, $error->getMessage());
                        $result['api_success'] = false;
                        Ssbhesabfa::addLegacyLog($result['last_error'], 3, 'WEBHOOK_GET_CHANGES_FAILED', 'Webhook', null, true);
                    }
                }
            }
            return $this->finalizeResult($this->processPendingChanges($result, $limit, true));
        } finally {
            HesabfaWebhookChangeRepository::releaseProcessingLock();
        }
    }

    private function pullChanges($cursor, $result)
    {
        $response = (new HesabfaApi())->settingGetChanges($cursor + 1);
        if (!is_object($response) || empty($response->Success) || !isset($response->Result)
            || (!is_array($response->Result) && !is_object($response->Result))) {
            $detail = is_object($response) && isset($response->ErrorMessage) && is_string($response->ErrorMessage)
                ? substr($response->ErrorMessage, 0, 256) : 'Invalid response.';
            throw new Exception('Could not fetch Hesabfa changes. ' . $detail);
        }
        $changes = is_array($response->Result) ? $response->Result : array($response->Result);
        $result['received_count'] = count($changes);
        if ($result['received_count'] > self::MAX_RESPONSE_ITEMS) {
            throw new Exception('Hesabfa change list exceeds the maximum item count.');
        }
        // GetChanges exposes a start cursor. Consume only an ordered prefix and resume from
        // its last durable ID on the next scheduler tick, independent of application retries.
        $page = array_slice($changes, 0, self::INGEST_PAGE_SIZE);
        $lastStored = $cursor;
        foreach ($page as $change) {
            if (!$this->validChange($change) || (int) $change->Id <= $lastStored) {
                throw new Exception('Invalid or unordered Hesabfa change. The pull cursor was retained.');
            }
            $lastStored = (int) $change->Id;
        }
        // Verify the boundary before accepting a prefix; never skip an earlier change in a later position.
        foreach (array_slice($changes, count($page)) as $change) {
            if (!is_object($change) || !isset($change->Id) || !$this->validNumber($change->Id, 4294967295)
                || (int) $change->Id <= $lastStored) {
                throw new Exception('Invalid Hesabfa change order. The pull cursor was retained.');
            }
        }
        foreach ($page as $change) {
            if (!HesabfaWebhookChangeRepository::save($change)) {
                throw new Exception('Could not journal a Hesabfa change. The pull cursor was retained.');
            }
            $result['stored_count']++;
        }
        if (!HesabfaWebhookChangeRepository::finishPull($lastStored, !empty($page))) {
            throw new Exception('Could not persist the Hesabfa pull cursor.');
        }
        return $result;
    }

    private function validNumber($value, $max)
    {
        return (is_int($value) || is_string($value)) && ctype_digit((string) $value)
            && strlen((string) $value) <= 10 && (float) $value <= $max;
    }

    private function validChange($change)
    {
        if (!is_object($change) || !isset($change->Id, $change->ObjectType, $change->Action)
            || !$this->validNumber($change->Id, 4294967295) || (int) $change->Id < 1
            || !$this->validNumber($change->Action, 2147483647)
            || !is_string($change->ObjectType) || $change->ObjectType === '' || strlen($change->ObjectType) > 64) {
            return false;
        }
        if (isset($change->ObjectId) && ((!is_string($change->ObjectId) && !is_int($change->ObjectId))
            || strlen((string) $change->ObjectId) > 64)) {
            return false;
        }
        if (in_array($change->ObjectType, array('Product','Invoice','Contact'), true)
            && (!isset($change->ObjectId) || !$this->validNumber($change->ObjectId, 4294967295) || (int) $change->ObjectId < 1)) {
            return false;
        }
        foreach (array('Extra', 'Extra2') as $key) {
            if (isset($change->$key) && !is_string($change->$key) && !is_int($change->$key)) {
                return false;
            }
        }
        if (isset($change->API) && !in_array($change->API, array(true, false, 1, 0, '1', '0'), true)) {
            return false;
        }
        $json = json_encode($change);
        return is_string($json) && strlen($json) <= self::MAX_CHANGE_BYTES;
    }

    public function processPendingOnly($limit = 200)
    {
        if (!HesabfaSecurity::isOperational()) { return array("success"=>false, "last_error"=>"Module unavailable or multi-shop unsupported."); }
        $result = $this->createResult((int) Configuration::get('SSBHESABFA_LAST_LOG_CHECK_ID'));
        $result['api_success'] = true;

        return $this->finalizeResult($this->processPendingChanges($result, $limit));
    }

    protected function processPendingChanges($result, $limit, $alreadyLocked = false)
    {
        if (!$alreadyLocked && !HesabfaWebhookChangeRepository::acquireProcessingLock()) {
            return $result;
        }

        try {
            if (!HesabfaWebhookChangeRepository::recoverStaleRunning()) {
                throw new Exception('Interrupted webhook changes could not be recovered.');
            }
            $workCount = 0;
            $scanLimit = min(500, max((int) $limit, (int) $limit * 5));
            $pendingRows = HesabfaWebhookChangeRepository::getPending($scanLimit);
            $supersededChangeIds = HesabfaWebhookChangeRepository::getSupersededProductChangeIds(
                array_column($pendingRows, 'change_id')
            );

            foreach ($pendingRows as $row) {
                $id = (int) $row['change_id'];
                $change = json_decode($row['payload']);
                $isValidChange = is_object($change);
                $isSuperseded = $isValidChange
                    && $this->isSupersededProductChange($change, $id, $supersededChangeIds);

                if (!$isSuperseded && $workCount >= (int) $limit) {
                    break;
                }
                if (!HesabfaWebhookChangeRepository::markRunning($id)) {
                    continue;
                }

                try {
                    if (!$isValidChange) {
                        throw new Exception('Invalid webhook payload.');
                    }

                    if ($isSuperseded) {
                        if (!HesabfaWebhookChangeRepository::markDone($id)) {
                            throw new Exception('Superseded webhook change could not be marked as completed.');
                        }
                        if (!HesabfaWebhookChangeRepository::advanceCheckpoint($id)) {
                            throw new Exception('Webhook checkpoint could not be saved.');
                        }
                        $result['processed_count']++;
                        $result['superseded_count']++;
                        continue;
                    }

                    $workCount++;
                    if (!$this->processChange($change)) {
                        throw new Exception('Webhook change could not be applied.');
                    }
                    if (!HesabfaWebhookChangeRepository::markDone($id)) {
                        throw new Exception('Webhook change could not be marked as completed.');
                    }
                    if (!HesabfaWebhookChangeRepository::advanceCheckpoint($id)) {
                        throw new Exception('Webhook checkpoint could not be saved.');
                    }
                    $result['processed_count']++;
                } catch (HesabfaWebhookRetryableException $e) {
                    $attempts = (int) $row['attempts'] + 1;
                    $result['last_error'] = $e->getMessage();

                    if ($attempts < 5) {
                        HesabfaWebhookChangeRepository::markPending($id, $e->getMessage());
                        $result['deferred_count']++;
                        break;
                    }

                    HesabfaWebhookChangeRepository::markFailed($id, $e->getMessage());
                    $result = $this->failResult($result, $e->getMessage(), $id);

                    if ($attempts === 5 || $attempts % 60 === 0) {
                        Ssbhesabfa::addLegacyLog(
                            'Webhook change ' . $id . ' still fails after ' . $attempts . ' attempts and checkpoint was not advanced. ' . $e->getMessage(),
                            3,
                            'WEBHOOK_CHANGE_FAILED',
                            'Webhook',
                            $id,
                            true
                        );
                    }
                    break;
                } catch (Throwable $e) {
                    HesabfaWebhookChangeRepository::markFailed($id, $e->getMessage());
                    $result = $this->failResult($result, $e->getMessage(), $id);
                    Ssbhesabfa::addLegacyLog(
                        'Webhook change ' . $id . ' failed and checkpoint was not advanced. ' . $e->getMessage(),
                        3,
                        'WEBHOOK_CHANGE_FAILED',
                        'Webhook',
                        $id,
                        true
                    );
                    break;
                }
            }
        } finally {
            if (!$alreadyLocked) {
                HesabfaWebhookChangeRepository::releaseProcessingLock();
            }
        }

        return $result;
    }

    protected function isSupersededProductChange($change, $changeId, array $supersededChangeIds)
    {
        return empty($change->API)
            && isset($change->ObjectType)
            && (string) $change->ObjectType === 'Product'
            && isset($change->Action)
            && (int) $change->Action === 52
            && isset($change->ObjectId)
            && isset($supersededChangeIds[(int) $changeId]);
    }

    protected function hasStoreTag($object, $idField)
    {
        if (!is_object($object) || !isset($object->Tag) || trim((string) $object->Tag) === '') {
            return false;
        }

        $tag = json_decode((string) $object->Tag);

        return is_object($tag)
            && isset($tag->$idField)
            && (int) $tag->$idField > 0;
    }

    protected function getApiErrorMessage($response, $fallback)
    {
        $message = is_object($response) && isset($response->ErrorMessage)
            ? trim((string) $response->ErrorMessage)
            : '';
        $code = is_object($response) && isset($response->ErrorCode)
            ? trim((string) $response->ErrorCode)
            : '';

        if ($message === '') {
            $message = (string) $fallback;
        }
        if ($code !== '' && $code !== '0') {
            $message .= ' Hesabfa error code: ' . $code . '.';
        }

        return $message;
    }

    protected function throwApiResponseException($response, $fallback)
    {
        $message = $this->getApiErrorMessage($response, $fallback);
        $errorCode = is_object($response) && isset($response->ErrorCode)
            ? (string) $response->ErrorCode
            : '';
        $httpCode = is_object($response) && isset($response->HttpCode)
            ? (int) $response->HttpCode
            : null;

        if (HesabfaRetryPolicy::shouldRetryUntilSuccess($errorCode, $message, $httpCode)) {
            throw new HesabfaWebhookRetryableException($message);
        }

        throw new Exception($message);
    }

    protected function getInvoiceItemCode($line)
    {
        if (!is_object($line)) {
            throw new Exception('Hesabfa invoice item code is missing.');
        }

        $code = isset($line->ItemCode) ? $line->ItemCode : null;
        // Hesabfa can leave ItemCode null while returning the full Item object.
        // Use only that same line's explicit code; event order is not a mapping.
        if ($code === null || (is_string($code) && trim($code) === '')) {
            $code = isset($line->Item) && is_object($line->Item) && isset($line->Item->Code)
                ? $line->Item->Code
                : null;
        }
        if ($code === null || (is_string($code) && trim($code) === '')) {
            throw new Exception('Hesabfa invoice item code is missing.');
        }
        if (!is_string($code) && !is_int($code)) {
            throw new Exception('Hesabfa invoice item code is invalid.');
        }

        return trim((string) $code);
    }

    /**
     * GetChanges can contain edits from any fiscal year, while an unscoped
     * invoice/getById reads only the latest year. Never treat an empty result
     * alone as proof that an invoice was deleted.
     */
    protected function findHistoricalInvoice($api, $change)
    {
        $response = $api->settingGetFiscalYears();
        if (!is_object($response) || empty($response->Success)) {
            $this->throwApiResponseException($response, 'Hesabfa fiscal years could not be fetched.');
        }
        if (!isset($response->Result) || !is_array($response->Result) || !$response->Result) {
            throw new Exception('Hesabfa fiscal year response is incomplete.');
        }

        $years = array();
        foreach ($response->Result as $year) {
            if (!is_object($year) || !isset($year->Id, $year->StartDate, $year->EndDate)
                || (!is_int($year->Id) && !is_string($year->Id))
                || !ctype_digit((string) $year->Id) || (int) $year->Id <= 0
                || isset($years[(int) $year->Id])) {
                throw new Exception('Hesabfa fiscal year identity is invalid.');
            }
            $start = $this->getFiscalDate($year->StartDate);
            $end = $this->getFiscalDate($year->EndDate);
            if ($start > $end) {
                throw new Exception('Hesabfa fiscal year dates are invalid.');
            }
            $years[(int) $year->Id] = array('start' => $start, 'end' => $end);
        }
        krsort($years, SORT_NUMERIC);
        // yearId increases with each year; the latest was already requested.
        unset($years[max(array_keys($years))]);

        foreach ($years as $yearId => $dates) {
            // Read only to identify the fiscal year; historical changes are not imported.
            $response = $api->apiRequest('invoice/getById', array(
                'idList' => array($change->ObjectId),
                'yearId' => $yearId,
            ));
            if (!is_object($response) || empty($response->Success)) {
                $this->throwApiResponseException($response, 'Historical Hesabfa invoice could not be fetched.');
            }
            if (!isset($response->Result) || !is_array($response->Result) || count($response->Result) > 1) {
                throw new Exception('Historical Hesabfa invoice response is incomplete.');
            }
            if (!$response->Result) {
                continue;
            }
            $invoice = reset($response->Result);
            $types = array(121 => 0, 122 => 0, 131 => 1, 132 => 1,
                141 => 2, 142 => 2, 151 => 3, 152 => 3);
            if (!is_object($invoice) || !isset($invoice->Id, $invoice->InvoiceType, $invoice->Date)
                || (!is_int($invoice->Id) && !is_string($invoice->Id))
                || (string) $invoice->Id !== (string) $change->ObjectId
                || !isset($types[(int) $change->Action])
                || (string) $invoice->InvoiceType !== (string) $types[(int) $change->Action]) {
                throw new Exception('Historical Hesabfa invoice identity does not match the webhook.');
            }
            if (isset($change->Extra2) && trim((string) $change->Extra2) !== ''
                && (!isset($invoice->Number) || !is_scalar($invoice->Number)
                    || (string) $invoice->Number !== trim((string) $change->Extra2))) {
                throw new Exception('Historical Hesabfa invoice number does not match the webhook.');
            }
            $date = $this->getFiscalDate($invoice->Date);
            if ($date < $dates['start'] || $date > $dates['end']) {
                throw new Exception('Historical Hesabfa invoice is outside the requested fiscal year.');
            }

            return array('invoice' => $invoice, 'year_id' => $yearId);
        }

        return null;
    }

    protected function getFiscalDate($value)
    {
        if (!is_string($value)) {
            throw new Exception('Hesabfa fiscal date is invalid.');
        }
        $date = substr($value, 0, 10);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new Exception('Hesabfa fiscal date is invalid.');
        }

        return $date;
    }

    protected function processChange($change)
    {
        // API-originated invoices also change stock. Their financial callbacks
        // remain skipped, but their item history must not be discarded.
        if (!empty($change->API) && (string) $change->ObjectType !== 'Invoice') return true;
        $api=new HesabfaApi(); $type=(string)$change->ObjectType; $action=(int)$change->Action;
        if ($type==='Product' && $action===53) { $id=Ssbhesabfa::getObjectIdByCode('product',$change->Extra); if ($id) { $m=new HesabfaModel($id); if (Validate::isLoadedObject($m)) $m->delete(); } return true; }
        if ($type==='Contact' && $action===33) { $id=Ssbhesabfa::getObjectIdByCode('customer',$change->Extra); if ($id) { $m=new HesabfaModel($id); if (Validate::isLoadedObject($m)) $m->delete(); } return true; }
        if ($type==='Invoice') {
            $invoiceDeletedLater = false;
            $laterDeletionId = null;
            $itemCodes = HesabfaWebhookChangeRepository::getInvoiceItemCodes($change->ObjectId, $change->Id);
            $itemCodes = array_merge($itemCodes, explode(',', isset($change->Extra) ? (string) $change->Extra : ''));
            // A deletion event has no invoice to fetch; refresh its affected items below.
            if (!in_array($action, array(123, 133, 143, 153), true)) {
                $r = $api->invoiceGetById(array($change->ObjectId));
                if (!is_object($r) || empty($r->Success)) {
                    $this->throwApiResponseException($r, 'Hesabfa invoice could not be fetched.');
                }
                if (!isset($r->Result) || !is_array($r->Result) || count($r->Result) > 1) {
                    throw new Exception('Hesabfa invoice response is incomplete.');
                }
                if (count($r->Result) === 0) {
                    // A queued creation/update may outlive the invoice. Only a
                    // validated, later deletion for this identity proves that.
                    $laterDeletionId = HesabfaWebhookChangeRepository::getLaterInvoiceDeletionId(
                        $change->ObjectId, $change->Id, $action
                    );
                    if ($laterDeletionId !== null) {
                        $invoiceDeletedLater = true;
                    } else {
                        $historical = $this->findHistoricalInvoice($api, $change);
                        if ($historical === null) {
                            throw new Exception('Hesabfa invoice was not found in any fiscal year and no later deletion was recorded.');
                        }
                        // Old fiscal years are outside synchronization scope. Return
                        // before item reads, snapshots, order or loyalty callbacks;
                        // the queue will mark this event done and advance normally.
                        Ssbhesabfa::addLegacyLog(
                            'Invoice ' . (int) $change->ObjectId . ' belongs to fiscal year ' . $historical['year_id']
                            . '. Change skipped: only the current fiscal year is synchronized.',
                            1,
                            'WEBHOOK_HISTORICAL_INVOICE_SKIPPED',
                            'Webhook',
                            (int) $change->Id,
                            true
                        );

                        return true;
                    }
                }
                foreach ($r->Result as $invoice) {
                    if (!is_object($invoice) || !isset($invoice->Id) || (string) $invoice->Id !== (string) $change->ObjectId) {
                        throw new Exception('Hesabfa invoice identity does not match the webhook.');
                    }
                    if (!is_object($invoice) || !isset($invoice->InvoiceItems) || !is_array($invoice->InvoiceItems)) {
                        throw new Exception('Hesabfa invoice item list is invalid.');
                    }
                    foreach ($invoice->InvoiceItems as $line) {
                        $itemCodes[] = $this->getInvoiceItemCode($line);
                    }
                    if (empty($change->API) && !$this->handler->setInvoiceChanges($invoice)) {
                        throw new Exception('Invoice change could not be applied.');
                    }
                }
            }
            $itemCodes = HesabfaWebhookChangeRepository::normalizeItemCodes($itemCodes);
            // Persist before item lookup/writes: an interrupted attempt must not
            // lose codes if the invoice is edited again before its retry.
            if (!HesabfaWebhookChangeRepository::saveInvoiceItemCodes($change->Id, $change->ObjectId, $itemCodes)) {
                throw new Exception('Invoice item snapshot could not be saved.');
            }
            if (!empty($itemCodes)) {
                $itemResponse = $api->itemGetItemsByCodes($itemCodes);

                if (!is_object($itemResponse) || empty($itemResponse->Success)) {
                    $errorMessage = is_object($itemResponse) && isset($itemResponse->ErrorMessage)
                        ? trim((string) $itemResponse->ErrorMessage)
                        : '';
                    $errorCode = is_object($itemResponse) && isset($itemResponse->ErrorCode)
                        ? trim((string) $itemResponse->ErrorCode)
                        : '';
                    if ($errorMessage === '') {
                        $errorMessage = 'Hesabfa invoice items could not be fetched.';
                    }
                    if ($errorCode !== '' && $errorCode !== '0') {
                        $errorMessage .= ' Hesabfa error code: ' . $errorCode . '.';
                    }
                    $this->throwApiResponseException($itemResponse, 'Hesabfa invoice items could not be fetched.');
                }

                $items = isset($itemResponse->Result->List) && is_array($itemResponse->Result->List)
                    ? $itemResponse->Result->List
                    : array();
                $returnedCodes = array();

                foreach ($items as $item) {
                    if (isset($item->Code)) {
                        $returnedCodes[] = (string) $item->Code;
                    }
                    if (!$this->hasStoreTag($item, 'id_product')) {
                        continue;
                    }
                    if (!$this->handler->setItemChanges($item, false, true, empty($change->API))) {
                        throw new Exception('Invoice item change could not be applied.');
                    }
                }

                $missingCodes = array_values(array_diff($itemCodes, $returnedCodes));
                if (!empty($missingCodes)) {
                    Ssbhesabfa::addLegacyLog(
                        'Invoice webhook referenced item codes that no longer exist in Hesabfa and were skipped: ' . implode(', ', $missingCodes),
                        2,
                        'WEBHOOK_INVOICE_ITEMS_MISSING',
                        'Webhook',
                        isset($change->Id) ? (int) $change->Id : null,
                        true
                    );
                }
            }
            if ($invoiceDeletedLater) {
                Ssbhesabfa::addLegacyLog(
                    'Invoice ' . (int) $change->ObjectId . ' was deleted before replay. Later deletion change: '
                    . (int) $laterDeletionId . '. Historical item stock was refreshed; invoice callbacks were omitted.',
                    1,
                    'WEBHOOK_INVOICE_DELETED_BEFORE_REPLAY',
                    'Webhook',
                    (int) $change->Id,
                    true
                );
            }
            if (!$invoiceDeletedLater && empty($change->API) && Module::isInstalled('ssbprofitloyalty') && Module::isEnabled('ssbprofitloyalty') && in_array((int)$change->Action,array(121,122,123),true)) {
                require_once _PS_MODULE_DIR_ . 'ssbprofitloyalty/ssbprofitloyalty.php'; $loyalty=new Ssbprofitloyalty();
                if ((int)$change->Action===121) $loyalty->addInvoiceById($change->ObjectId);
                elseif ((int)$change->Action===122) $loyalty->updateInvoiceById($change->ObjectId);
                else $loyalty->deleteInvoiceById($change->ObjectId);
            }
            return true;
        }
        if ($type === 'Product') {
            $response = $api->itemGetById(array($change->ObjectId));
            if (!$response->Success) {
                $this->throwApiResponseException($response, 'Hesabfa object could not be fetched.');
            }

            foreach ((array) $response->Result as $item) {
                if (!$this->hasStoreTag($item, 'id_product')) {
                    continue;
                }

                if (!$this->handler->setItemChanges($item, false, true)) {
                    throw new Exception('Product change could not be applied.');
                }
            }

            return true;
        }
        if ($type === 'Contact') {
            $response = $api->contactGetById(array($change->ObjectId));
            if (!$response->Success) {
                $this->throwApiResponseException($response, 'Hesabfa object could not be fetched.');
            }

            foreach ((array) $response->Result as $contact) {
                if (!$this->hasStoreTag($contact, 'id_customer')) {
                    continue;
                }

                if (!$this->handler->setContactChanges($contact)) {
                    throw new Exception('Contact change could not be applied.');
                }
            }

            return true;
        }
        return true;
    }
}
