<?php

namespace PrestaShop\Module\PsMcpServer\Server\Exceptions {
    class PsMcpToolCallException extends \RuntimeException {}
}

namespace PrestaShop\Module\PsMcpServer\Server\Attributes {
    class PsMcpToolAnnotations
    {
        public $hints;
        public function __construct(...$hints) { $this->hints = $hints; }
    }
}

namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    define('_PS_VERSION_', '8.1.7');

    require_once __DIR__ . '/../classes/services/HesabfaQueueService.php';
    require_once __DIR__ . '/../classes/HesabfaApiResponse.php';
    require_once __DIR__ . '/../src/Mcp/HesabfaTools.php';

    class Ssbhesabfa
    {
        public $active = true;
        public static $paidOrders = [];
        public function isHesabfaSyncEnabled() { return true; }
        public function isHesabfaApiConfigured() { return true; }
        public function l($message) { return $message; }
        public function setOrderPayment($order) { self::$paidOrders[] = $order; return true; }
    }
    class Module { public static function getInstanceByName($name) { return new Ssbhesabfa(); } }
    class Configuration { public static function get($key) { return true; } }
    class HesabfaSecurity { public static function isOperational() { return true; } }
    class HesabfaJobRepository
    {
        public static $job;
        public static function getById($id) { return self::$job; }
        public static function lockScope($type, $object, $id) { return $object . $id; }
        public static function hasEarlierUnfinished($job) { return false; }
        public static function syncPayloadHash($id, $payload) { return false; }
        public static function markRunning($id) { self::$job['status'] = 'running'; return true; }
        public static function markFinished($id) { self::$job['status'] = 'done'; }
    }
    class HesabfaLock
    {
        public static $nextJobType;
        public static $held = false;
        public static function acquire($scope)
        {
            self::$held = true;
            if (self::$nextJobType !== null) {
                HesabfaJobRepository::$job['job_type'] = self::$nextJobType;
                self::$nextJobType = null;
            }
            return true;
        }
        public static function release($scope) { self::$held = false; }
    }

    function check($condition, $message)
    {
        if (!$condition) { throw new RuntimeException($message); }
    }

    $tool = new SsbHesabfa\Mcp\HesabfaTools();
    $attribute = (new ReflectionMethod($tool, 'processJob'))->getAttributes()[0];
    $hints = $attribute->getArguments()['annotations']->hints;
    check($hints['destructiveHint'] && !$hints['readOnlyHint'], 'Missing accounting write annotation');
    $pending = ['id_ssb_hesabfa_job' => 1, 'status' => 'pending', 'object_type' => 'Order',
        'object_id' => '7', 'attempts' => 0, 'payload' => '{"id_order":7}', 'job_type' => 'set_order_payment'];

    foreach (['delete_customer', 'delete_product_item', 'unreviewed_job_type'] as $type) {
        HesabfaJobRepository::$job = $pending;
        HesabfaLock::$nextJobType = $type;
        try {
            $tool->processJob(1);
            throw new RuntimeException('Unexpected execution of ' . $type);
        } catch (PrestaShop\Module\PsMcpServer\Server\Exceptions\PsMcpToolCallException $e) {
            check($e->getPrevious() instanceof DomainException, 'Job type policy did not refuse ' . $type);
        }
        check(HesabfaJobRepository::$job['status'] === 'pending' && !HesabfaLock::$held, 'Refusal changed queue or retained lock');
    }
    HesabfaJobRepository::$job = $pending;
    check($tool->processJob(1)['success'] && Ssbhesabfa::$paidOrders === [7], 'Expected one ordinary payment synchronization');
    echo "MCP job policy passed.\n";
}
