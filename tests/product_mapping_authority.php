<?php

if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('_PS_VERSION_', '8.1.7');
require dirname(__DIR__) . '/classes/HesabfaApiResponse.php';
require dirname(__DIR__) . '/classes/services/HesabfaProductMappingService.php';
require dirname(__DIR__) . '/classes/traits/HesabfaAdminUiTrait.php';
require dirname(__DIR__) . '/classes/services/HesabfaQueueService.php';

function check($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class Configuration
{
    public static $values = array();
    public static function get($key) { return self::$values[$key] ?? false; }
    public static function updateValue($key, $value) { self::$values[$key] = $value; return true; }
}
class Tools
{
    public static $fields = array();
    public static function getIsset($key) { return isset(self::$fields[$key]); }
    public static function getValue($key, $default = '') { return self::$fields[$key] ?? $default; }
}
class Product { public function hasAttributes() { return false; } }
class HesabfaApi
{
    public static $remote = array(), $deleted = array();
    public function itemGetItemsByCodes($codes, $numeric)
    {
        check($numeric, 'Local integer codes must allow numeric comparison.');
        return (object) array('Success' => true, 'Result' => (object) array(
            'List' => array_values(array_intersect_key(self::$remote, array_flip($codes))),
        ));
    }
    public function itemDelete($code)
    {
        self::$deleted[] = $code;
        return (object) array('Success' => true);
    }
}
class Db
{
    public static function getInstance() { return new self(); }
    public function delete($table, $conditions) { return true; }
}
class HesabfaMappingRepository
{
    public static $mapping = array('id_ssb_hesabfa' => 11, 'id_hesabfa' => 5, 'id_ps' => 10, 'id_ps_attribute' => 0);
    public static function getProductMappingRow($id, $attribute) { return self::$mapping; }
    public static function getProductMappingByHesabfaCode($code) { return null; }
    public static function claimProductMapping($id, $attr, $current, $code)
    {
        if ($current !== self::$mapping) { return false; }
        self::$mapping['id_hesabfa'] = $code;
        return true;
    }
}
class Ssbhesabfa
{
    use HesabfaAdminUiTrait;
    public $allowed = true, $context;
    public function __construct() { $this->context = (object) array('employee' => (object) array('id' => 3)); }
    public function l($text) { return $text; }
    public function canAdminAction($section, $action) { return $this->allowed && $section === 'Sync' && $action === 'edit'; }
    public static function addModuleLog(...$args) {}
    public function withProductSyncLock($id, callable $action) { return $action(); }
    public function scan()
    {
        $rows = array(array('id_product' => 10, 'id_product_attribute' => 0, 'mapping_id' => 11,
            'current_hesabfa_code' => 5, 'proposed_hesabfa_code' => 7, 'remote_id' => '400', 'can_apply' => true));
        check($this->storeMismatchScan($rows), 'Could not store scan.');
        return $rows[0]['scan_id'];
    }
    public function approve($id) { return $this->applyHesabfaItemCodeMismatch($id)['success']; }
}
class DeleteProbe extends HesabfaQueueService
{
    public function run($code) {
        return $this->executeJob(array('job_type' => 'delete_product_item'), array('id_product' => 10,
            'id_product_attribute' => 0, 'hesabfa_code' => $code, 'mapping_id' => 11));
    }
}
function item($code, $product, $attribute)
{
    return (object) array('Id' => 400, 'Code' => $code, 'Tag' => json_encode(array(
        'id_product' => $product, 'id_attribute' => $attribute,
    )));
}

$module = new Ssbhesabfa();
$service = new HesabfaProductMappingService($module);
Tools::$fields['ssbhesabfa_hesabfa_item_code_0'] = '7';
HesabfaApi::$remote[7] = item('000007', 10, 0);
$module->allowed = false;
$result = $service->syncFromAdminRequest(10, new Product());
check($result['success'] && HesabfaMappingRepository::$mapping['id_hesabfa'] === 5, 'Ordinary product edits must preserve the mapping.');
$module->allowed = true;
HesabfaApi::$remote[7] = item('000007', 10, 1);
check(!$service->syncFromAdminRequest(10, new Product())['success'], 'Combination mismatch must be rejected.');
HesabfaApi::$remote[7]->Tag = '';
check(!$service->syncFromAdminRequest(10, new Product())['success'], 'An untagged legacy item must require review.');
HesabfaApi::$remote[7] = item('000007', 10, 0);
check($service->syncFromAdminRequest(10, new Product())['success'] && HesabfaMappingRepository::$mapping['id_hesabfa'] === 7, 'Matching item must remain linkable.');
HesabfaMappingRepository::$mapping['id_hesabfa'] = 5;
$id = $module->scan();
check(!$module->approve(str_repeat('0', 32)), 'Unknown candidate must fail.');
$module->context->employee->id = 4;
check(!$module->approve($id), 'Cross-employee approval must fail.');
$module->context->employee->id = 3;
$key = 'SSBHESABFA_ITEM_SCAN_3';
$data = json_decode(Configuration::get($key), true);
$data['expires'] = time() - 1;
Configuration::updateValue($key, json_encode($data));
check(!$module->approve($id), 'Expired review must fail.');
$id = $module->scan();
HesabfaMappingRepository::$mapping['id_hesabfa'] = 6;
check(!$module->approve($id), 'Changed local mapping must fail.');
HesabfaMappingRepository::$mapping['id_hesabfa'] = 5;
HesabfaApi::$remote[7]->Id = 900;
check(!$module->approve($id), 'Replaced remote item must fail.');
HesabfaApi::$remote[7] = item('000007', 10, 0);
check($module->approve($id) && !$module->approve($id), 'Valid scan applies once.');
$queue = new DeleteProbe($module);
check(!$queue->run(5), 'Stale queued mapping must fail.');
HesabfaApi::$remote[7] = item('000007', 20, 0);
check(!$queue->run(7) && !HesabfaApi::$deleted, 'Wrong remote item must survive.');
HesabfaApi::$remote[7] = item('000007', 10, 0);
check($queue->run(7) && HesabfaApi::$deleted === array(7), 'Bound item delete must still work.');
echo "Product mapping permissions, identity, scan approval, and queued deletion passed.\n";
