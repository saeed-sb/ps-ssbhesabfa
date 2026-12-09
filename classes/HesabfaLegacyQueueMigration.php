<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/HesabfaRequestUniqueId.php';
require_once __DIR__ . '/HesabfaRetryPolicy.php';

class HesabfaLegacyQueueMigration
{
    const ERROR_CODE = 'LEGACY_WRITE_RECONCILIATION';
    const MESSAGE = 'Check the original operation in Hesabfa before starting another. Its outcome could not be verified.';

    // These API calls only read data. Unknown methods and all legacy job types may write.
    private const READ_METHODS = array(
        'contactGet', 'contactGetById', 'contactGetContacts', 'contactFindByPhoneOrEmail',
        'itemGet', 'itemGetByBarcode', 'itemGetById', 'itemGetItems', 'itemGetItemsByCodes',
        'itemGetQuantity', 'itemGetQuantity2', 'invoiceGet', 'invoiceGetById', 'invoiceGetInvoices',
        'receiptGet', 'receiptGetById', 'receiptGetReceipts', 'documentGet', 'documentGetDocuments',
        'settingGetChanges', 'settingGetBanks', 'settingGetCurrency', 'settingGetFiscalYear',
        'settingGetBusinessInfo', 'settingGetSalesmen', 'settingGetProjects', 'settingGetFiscalYears',
        'settingGetCashes', 'settingGetPettyCashes', 'settingGetWarehouses', 'settingGetProductCategories',
        'settingGetServiceCategories', 'settingGetContactCategories', 'settingGetCurrencyTable',
        'settingGetAccounts', 'settingGetDefaultPriceList', 'settingGetChangeHook', 'reportBalanceSheet',
        'reportDebtorsCreditors', 'reportInventory', 'reportBank', 'reportCash', 'reportPettyCash',
        'reportJournal', 'reportProfitAndLossStatement', 'reportTrialBalance', 'reportTrialBalanceItems',
        'warehouseGet', 'warehouseGetById', 'warehouseGetReceipts', 'discountItemGet', 'discountItemGetById',
        'discountItemGetItems', 'bankTransferGet', 'bankTransferGetTransfers',
    );

    public static function requiresReconciliation(array $row)
    {
        $status = $row['status'] ?? null;
        if ($status === null) {
            return true;
        }
        // 2.3.9 changed failed to retry_wait without setting an error code.
        $attempted = !empty($row['attempts']) || !empty($row['request_unique_ids']);
        $legacy = $status === 'failed' || ((string) ($row['last_error_code'] ?? '') === ''
            && ($status === 'retry_wait' || ($status === 'pending' && $attempted)));
        $method = $row['api_method'] ?? '';
        if (!$legacy || in_array($method, self::READ_METHODS, true)) {
            return false;
        }

        // Jobs can derive several writes from mutable shop records. An ID map alone
        // cannot establish the inputs or the complete sequence of the next attempt.
        $singleWrites = array('itemSave' => 'item', 'contactSave' => 'contact', 'invoiceSave' => 'invoice');
        if (!isset($singleWrites[$method])) {
            return true;
        }
        $ids = json_decode((string) ($row['request_unique_ids'] ?? ''), true);
        $args = json_decode((string) ($row['payload'] ?? ''), true);
        if (!is_array($ids) || count($ids) !== 1 || !is_array($args) || array_keys($args) !== array(0)
            || ($row['request_payload_hash'] ?? null) !== HesabfaRequestUniqueId::payloadHash($args)) {
            return true;
        }
        $createdAt = (string) ($row['request_unique_ids_created_at'] ?? '');
        $created = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $createdAt);
        if (!$created || $created->format('Y-m-d H:i:s') !== $createdAt) {
            return true;
        }
        $age = time() - $created->getTimestamp();
        if ($age < 0 || $age >= HesabfaRetryPolicy::REQUEST_ID_TTL_SECONDS) {
            return true;
        }

        $object = $singleWrites[$method];
        $requestData = array($object => $args[0]);
        $slot = $object . '/save:' . HesabfaRequestUniqueId::payloadHash($requestData) . '#1';
        return !isset($ids[$slot]) || !HesabfaRequestUniqueId::isValidGuid($ids[$slot]);
    }

    public static function run()
    {
        return self::migrateTable('ssb_hesabfa_job', false)
            && self::migrateTable('ssb_hesabfa_api_request', true);
    }

    private static function migrateTable($name, $isApi)
    {
        $db = Db::getInstance();
        $table = _DB_PREFIX_ . $name;
        $idColumn = 'id_' . $name;
        $after = 0;
        do {
            if (!$db->execute('START TRANSACTION')) {
                return false;
            }
            try {
                $rows = $db->executeS(
                    'SELECT `' . $idColumn . '`, `status`, `attempts`, `last_error_code`, `payload`, '
                    . '`request_payload_hash`, `request_unique_ids`, `request_unique_ids_created_at`'
                    . ($isApi ? ', `api_method`' : '') . ' FROM `' . $table . '` WHERE `' . $idColumn . '` > ' . $after
                    . ' AND (`status` = "failed" OR ((`last_error_code` IS NULL OR `last_error_code` = "")'
                    . ' AND (`status` = "retry_wait" OR (`status` = "pending"'
                    . ' AND (`attempts` > 0 OR NULLIF(`request_unique_ids`, "") IS NOT NULL)))))'
                    . ' ORDER BY `' . $idColumn . '` LIMIT 100 FOR UPDATE', true, false
                );
                if (!is_array($rows)) {
                    $db->execute('ROLLBACK');
                    return false;
                }
                foreach ($rows as $row) {
                    $after = (int) $row[$idColumn];
                    if (self::requiresReconciliation($row)) {
                        $set = '`status` = "duplicate_check", `last_error_code` = "' . self::ERROR_CODE . '", '
                            . '`last_error` = COALESCE(NULLIF(`last_error`, ""), "' . self::MESSAGE . '"), `next_run_at` = NULL';
                    } elseif ($row['status'] === 'failed') {
                        $set = '`status` = "retry_wait", `next_run_at` = NOW()';
                    } else {
                        continue;
                    }
                    if (!$db->execute('UPDATE `' . $table . '` SET ' . $set . ' WHERE `' . $idColumn . '` = ' . $after)) {
                        $db->execute('ROLLBACK');
                        return false;
                    }
                }
                if (!$db->execute('COMMIT')) {
                    $db->execute('ROLLBACK');
                    return false;
                }
            } catch (Throwable $e) {
                $db->execute('ROLLBACK');
                throw $e;
            }
        } while (count($rows) === 100);

        return true;
    }
}
