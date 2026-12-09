<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('_PS_VERSION_', '8.1.7');
define('_DB_PREFIX_', 'fixture_');
require dirname(__DIR__) . '/classes/HesabfaLegacyQueueMigration.php';

require dirname(__DIR__) . '/classes/HesabfaAPI.php';

class LegacyReplayFixtureApi extends HesabfaApi
{
    public function __construct() {}

    public function apiRequest($method, $data = array())
    {
        return HesabfaRequestUniqueId::generate($method, $data);
    }
}

class Db
{
    private static $db;
    public $pdo;

    public static function getInstance()
    {
        return self::$db ?? (self::$db = new self());
    }

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
        $this->pdo->sqliteCreateFunction('NOW', function () { return date('Y-m-d H:i:s'); });
    }

    public function execute($sql)
    {
        $this->pdo->exec($sql === 'START TRANSACTION' ? 'BEGIN' : $sql);
        return true;
    }

    public function executeS($sql, $array, $cache)
    {
        if ($cache !== false) {
            throw new RuntimeException('Migration must read current queue state.');
        }
        return $this->pdo->query(str_replace(' FOR UPDATE', '', $sql))->fetchAll(PDO::FETCH_ASSOC);
    }
}

$db = Db::getInstance();
$uuid = 'fd273e35-89be-4001-80d8-861b3517da91';
$hash = HesabfaRequestUniqueId::payloadHash(array('amount' => 100));
$ids = json_encode(array('receipt/save:' . $hash . '#1' => $uuid));
$tables = array('ssb_hesabfa_job', 'ssb_hesabfa_api_request');

foreach ($tables as $name) {
    $table = _DB_PREFIX_ . $name;
    $isApi = $name === 'ssb_hesabfa_api_request';
    $db->execute("CREATE TABLE $table (id_$name INTEGER PRIMARY KEY, status TEXT, attempts INTEGER, "
        . 'last_error_code TEXT, last_error TEXT, next_run_at TEXT, payload TEXT, request_payload_hash TEXT, '
        . 'request_unique_ids TEXT, request_unique_ids_created_at TEXT' . ($isApi ? ', api_method TEXT' : '') . ')');
    $insert = $db->pdo->prepare("INSERT INTO $table VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?" . ($isApi ? ', ?' : '') . ')');
    $now = date('Y-m-d H:i:s');
    $base = array(null, 'failed', 1, 'Timed out after send', $now, '{"amount":100}', $hash, null, null);
    if ($isApi) {
        $base[] = 'receiptSave';
    }
    $fixtures = array(
        array(), // Remotely accepted, response lost, no persisted ID.
        array(1 => 'retry_wait'), // Already passed through the old migration.
        array(1 => 'pending', 2 => 0, 3 => null), // Never sent.
        array(7 => $ids, 8 => $now), // Reusable, unexpired slots.
        array(7 => $ids, 8 => date('Y-m-d H:i:s', time() - 86401)),
        array(7 => $ids, 8 => $now, 6 => sha1('different payload')),
        array(7 => $ids), // Timestamp unknown.
        array(7 => '["broken"]', 8 => $now),
        array(1 => 'done'),
        array(1 => 'pending'), // Attempted legacy pending write.
        array(2 => 0), // Failed status alone is already evidence of an attempt.
    );
    if ($isApi) {
        $fixtures[] = array(9 => 'itemGet');
        $item = array('Name' => 'Desk lamp');
        $args = array($item);
        $slot = 'item/save:' . HesabfaRequestUniqueId::payloadHash(array('item' => $item)) . '#1';
        $exact = array(5 => json_encode($args), 6 => HesabfaRequestUniqueId::payloadHash($args),
            7 => json_encode(array($slot => $uuid)), 8 => $now, 9 => 'itemSave');
        $fixtures[] = $exact;
        $fixtures[] = array_replace($exact, array(7 => $ids)); // Correct UUID, wrong slot.
        $fixtures[] = array_replace($exact, array(8 => date('Y-m-d H:i:s', time() + 600)));
        $fixtures[] = array_replace($exact, array(8 => null));
        $fixtures[] = array_replace($exact, array(7 => json_encode(array($slot => $uuid, 'extra' => $uuid))));
        $fixtures[] = array_replace($exact, array(1 => 'pending', 2 => 0, 7 => $ids));

    }
    foreach ($fixtures as $index => $overrides) {
        $insert->execute(array_replace($base, $overrides, array(0 => $index + 1)));
    }
}

for ($run = 1; $run <= 2; $run++) {
    if (!HesabfaLegacyQueueMigration::run()) {
        throw new RuntimeException('Queue migration failed.');
    }
    foreach ($tables as $name) {
        $rows = $db->pdo->query('SELECT * FROM ' . _DB_PREFIX_ . $name . ' ORDER BY id_' . $name)->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $i => $row) {
            $expected = array(2 => 'pending', 8 => 'done', 11 => 'retry_wait', 12 => 'retry_wait')[$i] ?? 'duplicate_check';
            if ($row['status'] !== $expected
                || ($expected === 'duplicate_check' && ($row['next_run_at'] !== null || $row['last_error'] !== 'Timed out after send'))
                || ($i === 12 && $row['request_unique_ids'] !== $exact[7])) {
                throw new RuntimeException("Incorrect $name fixture " . ($i + 1) . " after migration $run");
            }
        }
    }
}

// Verify the actual outbound wrapper builds exactly the slot the migration accepts.
$probe = new LegacyReplayFixtureApi();
foreach (array('item', 'contact', 'invoice') as $object) {
    $method = $object . 'Save';
    $argument = array('Name' => 'fixture');
    $slot = $object . '/save:' . HesabfaRequestUniqueId::payloadHash(array($object => $argument)) . '#1';
    $idsForReplay = array($slot => $uuid);
    $row = array('status' => 'failed', 'api_method' => $method,
        'payload' => json_encode(array($argument)), 'request_payload_hash' => HesabfaRequestUniqueId::payloadHash(array($argument)),
        'request_unique_ids' => json_encode($idsForReplay), 'request_unique_ids_created_at' => date('Y-m-d H:i:s'));
    if (HesabfaLegacyQueueMigration::requiresReconciliation($row)) {
        throw new RuntimeException("Valid $method replay was quarantined.");
    }
    HesabfaRequestUniqueId::beginContext('fixture', $idsForReplay, function () {
        throw new RuntimeException('Replay tried to mint another UUID.');
    });
    try {
        if ($probe->$method($argument) !== $uuid) {
            throw new RuntimeException("The $method wrapper did not reuse its UUID.");
        }
    } finally {
        HesabfaRequestUniqueId::endContext();
    }
}

foreach (array(array(), array('status' => 'failed', 'api_method' => 'itemSave')) as $malformed) {
    if (!HesabfaLegacyQueueMigration::requiresReconciliation($malformed)) {
        throw new RuntimeException('Incomplete legacy metadata accepted.');
    }
}

echo "Legacy queue upgrade and rerun passed for jobs and internal API requests.\n";
