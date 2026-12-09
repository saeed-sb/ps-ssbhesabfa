<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('_PS_VERSION_', '8.1.7');
function check($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}
class HesabfaSecurity { public static function isOperational() { return true; } }
class Configuration { public static function get($key) { return 10; } }
class Ssbhesabfa { public static function addLegacyLog(...$args) {} }
class HesabfaWebhookChangeRepository {
    public static $state = 0, $cursor = 10, $held = false, $atCapacity = false;
    public static $rows = array(), $available = true;
    public static function requestPull() { self::$state = 1; return true; }
    public static function acquireProcessingLock() {
        if (self::$held || !self::$available) { return false; }
        return self::$held = true;
    }
    public static function releaseProcessingLock() { self::$held = false; }
    public static function journalAtCapacity() { return self::$atCapacity; }
    public static function claimPull() {
        check(self::$held, 'Claim must be serialized.');
        if (!self::$state) { return null; }
        self::$state = 2;
        return self::$cursor;
    }
    public static function save($row) {
        check(self::$held, 'A journal write escaped the processing lock.');
        self::$rows[$row->Id] = $row;
        return true;
    }
    public static function finishPull($last, $again) {
        self::$cursor = $last;
        self::$state = self::$state === 1 || $again ? 1 : 0;
        return true;
    }
    public static function recoverStaleRunning() { return true; }
    public static function getPending($limit) { return array(); }
    public static function getSupersededProductChangeIds($ids) { return array(); }
    public static function countByStatuses($status) { return 0; }
}
class HesabfaApi {
    public static $source = array(), $calls = array(), $notifyDuringPull = false;
    public function settingGetChanges($start) {
        check(HesabfaWebhookChangeRepository::$held, 'A remote pull escaped the lock.');
        self::$calls[] = $start;
        if (self::$notifyDuringPull) { HesabfaWebhookChangeRepository::requestPull(); }
        $rows = array_filter(self::$source, function ($row) use ($start) { return $row->Id >= $start; });
        return (object) array('Success'=>true, 'Result'=>array_values($rows));
    }
}
require dirname(__DIR__) . '/classes/services/HesabfaWebhookService.php';
require dirname(__DIR__) . '/classes/HesabfaHttpClient.php';
class ChangeTransportProbe extends HesabfaHttpClient {
    public function append(&$body, $chunk) { return $this->appendChangeChunk($body, $chunk); }
    public function acceptsShape($body) { return $this->withinChangeJsonBudget($body); }
}
$service = new HesabfaWebhookService(null);
for ($i = 0; $i < 3; $i++) { HesabfaWebhookChangeRepository::requestPull(); }
HesabfaWebhookChangeRepository::$available = false;
$service->runScheduled(8);
check(!HesabfaApi::$calls, 'Busy workers must leave the shared signal pending.');
HesabfaWebhookChangeRepository::$available = true;
HesabfaWebhookChangeRepository::$atCapacity = true;
$service->runScheduled(8);
check(!HesabfaApi::$calls && HesabfaWebhookChangeRepository::$state === 1, 'Journal capacity should defer the pull.');
HesabfaWebhookChangeRepository::$atCapacity = false;
for ($id = 11; $id <= 515; $id++) {
    HesabfaApi::$source[] = (object) array('Id'=>$id, 'ObjectType'=>'Product', 'ObjectId'=>12, 'Action'=>52, 'API'=>false);
}
$page = $service->runScheduled(8);
check($page['stored_count'] === 500 && HesabfaWebhookChangeRepository::$cursor === 510, 'First page or durable cursor incorrect.');
$page = $service->runScheduled(8);
check($page['stored_count'] === 5 && count(HesabfaWebhookChangeRepository::$rows) === 505, 'Second page lost changes.');
HesabfaApi::$notifyDuringPull = true;
$service->runScheduled(8);
check(HesabfaWebhookChangeRepository::$state === 1, 'An overlapping notification was lost.');
HesabfaApi::$notifyDuringPull = false;
$service->runScheduled(8);
$service->runScheduled(8);
check(HesabfaApi::$calls === array(11,511,516,516), 'Idle polls or duplicate notifications pulled unnecessarily.');
HesabfaWebhookChangeRepository::requestPull();
HesabfaApi::$source = array((object) array('Id'=>516, 'ObjectType'=>'Product', 'ObjectId'=>15, 'Action'=>52, 'Extra'=>str_repeat('a', 32768)));
$page = $service->runScheduled(8);
check($page['failed_count'] === 1 && HesabfaWebhookChangeRepository::$cursor === 515, 'An oversized event advanced the cursor.');
HesabfaApi::$source[0]->Extra = '';
$service->runScheduled(8);
check(HesabfaWebhookChangeRepository::$cursor === 516, 'Failed pulls were not retried.');
HesabfaApi::$source = array((object) array('Id'=>517, 'ObjectType'=>'Product', 'ObjectId'=>15, 'Action'=>52),
    (object) array('Id'=>518, 'ObjectType'=>'Product', 'ObjectId'=>array(15), 'Action'=>52));
$service->runScheduled(8);
check(HesabfaWebhookChangeRepository::$cursor === 516 && !isset(HesabfaWebhookChangeRepository::$rows[517]),
    'Structurally invalid page was partially accepted.');
$transport = new ChangeTransportProbe();
$body = str_repeat('x', HesabfaHttpClient::MAX_CHANGE_RESPONSE_BYTES - 1);
check($transport->append($body, 'x') && !$transport->append($body, 'x')
    && strlen($body) === HesabfaHttpClient::MAX_CHANGE_RESPONSE_BYTES, 'A chunk crossed the wire-byte ceiling.');
check($transport->acceptsShape(json_encode(array(str_repeat(',', 130000))))
    && !$transport->acceptsShape(json_encode(array_fill(0, 130000, 1))), 'JSON structural budget incorrect.');
check(!HesabfaWebhookChangeRepository::$held, 'Processing lock leaked.');
echo "PASS: coalesced webhook signals, serialized scheduled pulls, bounded journal catch-up, retries and response limits\n";
