<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
define('_PS_VERSION_', '9.2.1');
define('_DB_PREFIX_', 'ps_');
require dirname(__DIR__) . '/classes/HesabfaApiResponse.php';
require dirname(__DIR__) . '/classes/traits/HesabfaSyncTrait.php';
require dirname(__DIR__) . '/classes/services/HesabfaCategorySyncService.php';
require dirname(__DIR__) . '/classes/services/HesabfaQueueService.php';

function check($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
class Configuration {
    public static function get($key) {
        return array('PS_LANG_DEFAULT'=>2,'PS_SHOP_DEFAULT'=>1,'PS_HOME_CATEGORY'=>2,
            'SSBHESABFA_ITEM_ROOT_NODE'=>'کالاها :')[$key] ?? false;
    }
}
class Context {
    public static function getContext() { return (object) array('language'=>(object) array('id'=>1)); }
}
class Tools { public static function strtolower($text) { return strtolower($text); } }
class Validate { public static function isLoadedObject($object) { return !empty($object->id); } }
class Category {
    public $id; public static $language;
    public function __construct($id, $lang) { $this->id=$id; self::$language=$lang; }
    public function getParentsCategories($lang) {
        $name=$lang===2?'لوازم جانبی':'Accessories';
        return array(
            array('id_category'=>54,'name'=>'پاوربانک'),
            array('id_category'=>22,'name'=>$name),
            array('id_category'=>2,'name'=>'خانه'),
            array('id_category'=>1,'name'=>'روت'),
        );
    }
}
class Product {
    public $id, $id_category_default=54;
    public function __construct($id, ...$args) { $this->id=$id; }
}
class Db {
    public static $mappings=array(),$fingerprint=array('id_parent'=>2,'name'=>'لوازم جانبی');
    public static $categories=array(),$products=array(),$queries=array();
    public static function getInstance() { return new self(); }
    public function getRow($query, ...$args) { return self::$fingerprint; }
    public function executeS($query, ...$args) {
        self::$queries[]=$query;
        if (strpos($query,'SELECT id_category,id_parent')===0) { return self::$categories; }
        if (strpos($query,'SELECT DISTINCT p.id_product')===0) { return self::$products; }
        return self::$mappings;
    }
}
class HesabfaMappingRepository {
    public static $code=1;
    public static function getHesabfaCode(...$args) { return self::$code; }
}
class HesabfaJobRepository {
    public static $jobs=array();
    public static function enqueue(...$args) { self::$jobs[]=$args; return count(self::$jobs); }
}
class HesabfaApi {
    public static $item, $saved=array(),$gets=0,$missing=false;
    public function itemGet($code) {
        self::$gets++;
        return (object) array('Success'=>!self::$missing,'Result'=>self::$item);
    }
    public function itemSave($payload) {
        self::$saved[]=$payload;
        $item=(array) self::$item;
        $item=array_replace($item,$payload,array('NodeId'=>81,'NodeName'=>'پاوربانک'));
        self::$item=(object)$item;
        return (object)array('Success'=>true,'Result'=>self::$item);
    }
}
class Ssbhesabfa {
    use HesabfaSyncTrait;
    public static function addLegacyLog(...$args) {}
}
class QueueProbe extends HesabfaQueueService {
    public function run($id) { return $this->executeJob(array('job_type'=>'sync_product_category'),array('id_product'=>$id)); }
}
$module=new Ssbhesabfa();
$path=$module->getCategoryPathForExport(54);
check(Category::$language===2 && strpos($path,'Accessories')===false,'English context leaked into the category path.');
check($path==='کالاها : لوازم جانبی : پاوربانک','Root/home filtering or category order changed.');

$original=(object)array(
    'Id'=>17,'Code'=>'000001','Name'=>'Existing accounting title','ItemType'=>0,
    'Unit'=>'عدد','SubUnit'=>'بسته','ConversionFactor'=>3,'Barcode'=>'123456',
    'Stock'=>7,'BuyPrice'=>42100,'SellPrice'=>81100,'PurchasesTitle'=>'Purchase title',
    'SalesTitle'=>'Sales title','NodeId'=>11,'NodeName'=>'Accessories',
    'NodeFamily'=>'کالاها : Accessories : پاوربانک','Tag'=>'{"id_product":1,"id_attribute":0}',
    'Description'=>'Keep this text','ProductCode'=>'P-100','Active'=>false,
    'SalesTaxable'=>true,'PurchaseTaxable'=>false,'TaxType'=>3,'TaxId'=>'TAX123',
    'TaxUnit'=>'عدد','ReorderPoint'=>5,'LeadTime'=>2,'MinimumOrder'=>3,
    'PriceList'=>array(array('Title'=>'Wholesale','Currency'=>'IRR','Price'=>75100)),
);
HesabfaApi::$item=clone $original;
Db::$mappings=array(array('id_hesabfa'=>1,'id_ps_attribute'=>0));
check((new QueueProbe($module))->run(1),'Queued category-only synchronization failed.');
check(count(HesabfaApi::$saved)===1,'Expected exactly one existing-item write.');
$payload=HesabfaApi::$saved[0];
check(array_intersect_key($payload,array_flip(array('Id','Stock','NodeId','NodeName')))===array(),'Read-only values were sent.');
foreach ($payload as $key=>$value) {
    if ($key!=='NodeFamily') { check($value===$original->$key,'Category-only sync changed '.$key); }
}
check(HesabfaApi::$item->Stock===7,'Inventory was changed.');
check(HesabfaApi::$item->NodeFamily===$path,'Wrong target category.');
check(HesabfaCategorySyncService::preservedValuesMatch($payload,HesabfaApi::$item),'Preservation check rejected unchanged accounting fields.');
$changed=clone HesabfaApi::$item;$changed->BuyPrice=0;
check(!HesabfaCategorySyncService::preservedValuesMatch($payload,$changed),'Verification missed a price reset.');
check((new HesabfaCategorySyncService($module))->syncProduct(1),'An already-correct item should be a no-op.');
check(count(HesabfaApi::$saved)===1,'An already-correct item was rewritten.');

Db::$mappings=array();$gets=HesabfaApi::$gets;
check((new HesabfaCategorySyncService($module))->syncProduct(2),'Unmapped product should be skipped.');
check(HesabfaApi::$gets===$gets && count(HesabfaApi::$saved)===1,'An unmapped item was read or written.');

Db::$mappings=array(array('id_hesabfa'=>1,'id_ps_attribute'=>0));
HesabfaApi::$item=clone $original;HesabfaApi::$item->Tag='{"id_product":999}';
check(!(new HesabfaCategorySyncService($module))->syncProduct(1),'Conflicting identity was accepted.');
check(count(HesabfaApi::$saved)===1,'Conflicting item was written.');
HesabfaApi::$item=clone $original;HesabfaMappingRepository::$code=2;
check(!(new HesabfaCategorySyncService($module))->syncProduct(1),'Changed mapping was accepted.');
check(count(HesabfaApi::$saved)===1,'Stale mapping was written.');
HesabfaMappingRepository::$code=1;HesabfaApi::$missing=true;
check(!(new HesabfaCategorySyncService($module))->syncProduct(1),'Missing remote item was accepted.');
check(count(HesabfaApi::$saved)===1,'A missing item was recreated.');
HesabfaApi::$missing=false;

$ids=HesabfaCategorySyncService::descendantCategoryIds(array(
    array('id_category'=>12,'id_parent'=>11),array('id_category'=>11,'id_parent'=>10),
    array('id_category'=>10,'id_parent'=>2),array('id_category'=>99,'id_parent'=>2),
),10);sort($ids);
check($ids===array(10,11,12),'Descendants of a renamed ancestor were missed.');

$service=new HesabfaCategorySyncService($module);Db::$queries=array();
$service->rememberCategory(22);
check($service->queueChangedCategory(22),'Unchanged category update failed.');
check(count(Db::$queries)===0 && count(HesabfaJobRepository::$jobs)===0,'Description-only edit queued unnecessary item writes.');
$service->rememberCategory(22);Db::$fingerprint['name']='Updated accessories';
Db::$categories=array(array('id_category'=>22,'id_parent'=>2),array('id_category'=>54,'id_parent'=>22));
Db::$products=array(array('id_product'=>1));
check($service->queueChangedCategory(22),'Category rename was not queued.');
check(count(HesabfaJobRepository::$jobs)===1 && HesabfaJobRepository::$jobs[0][0]==='sync_product_category','A full product export was queued.');
check(strpos(Db::$queries[1],'h.obj_type="product" AND h.id_hesabfa>0')!==false,'Queue did not require an existing product mapping.');

echo "PASS category paths, category-only field preservation, queue dispatch, identity guards, unmapped skips and ancestor rename\n";
