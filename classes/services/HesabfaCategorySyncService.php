<?php
/**
 * Synchronize category paths for mapped items without exporting product values.
 */
if (!defined('_PS_VERSION_')) { exit; }

class HesabfaCategorySyncService
{
    private $module;
    private static $before = array();

    public function __construct($module) { $this->module = $module; }

    public function rememberCategory($idCategory)
    {
        self::$before[(int) $idCategory] = $this->categoryFingerprint($idCategory);
        return true;
    }

    public function queueChangedCategory($idCategory)
    {
        $idCategory = (int) $idCategory;
        $before = isset(self::$before[$idCategory]) ? self::$before[$idCategory] : null;
        unset(self::$before[$idCategory]);
        if ($before !== null && $before === $this->categoryFingerprint($idCategory)) {
            return true;
        }
        return $this->queueCategory($idCategory);
    }

    private function categoryFingerprint($idCategory)
    {
        $row = Db::getInstance()->getRow(
            'SELECT c.id_parent, cl.name FROM ' . _DB_PREFIX_ . 'category c'
            . ' INNER JOIN ' . _DB_PREFIX_ . 'category_lang cl ON cl.id_category=c.id_category'
            . ' AND cl.id_lang=' . (int) Configuration::get('PS_LANG_DEFAULT')
            . ' AND cl.id_shop=' . (int) Configuration::get('PS_SHOP_DEFAULT')
            . ' WHERE c.id_category=' . (int) $idCategory,
            false
        );
        return is_array($row) ? json_encode($row) : null;
    }

    public static function descendantCategoryIds(array $categories, $idCategory)
    {
        $ids = array((int) $idCategory => (int) $idCategory);
        do {
            $previousCount = count($ids);
            foreach ($categories as $row) {
                if (isset($ids[(int) $row['id_parent']])) {
                    $ids[(int) $row['id_category']] = (int) $row['id_category'];
                }
            }
        } while (count($ids) !== $previousCount);
        return array_values($ids);
    }

    public function queueCategory($idCategory)
    {
        if ((int) $idCategory <= 0) { return false; }
        $categories = Db::getInstance()->executeS(
            'SELECT id_category,id_parent FROM ' . _DB_PREFIX_ . 'category',
            true,
            false
        );
        if (!is_array($categories)) { return false; }
        $ids = self::descendantCategoryIds($categories, $idCategory);
        $products = Db::getInstance()->executeS(
            'SELECT DISTINCT p.id_product FROM ' . _DB_PREFIX_ . 'product p'
            . ' INNER JOIN ' . _DB_PREFIX_ . 'ssb_hesabfa h ON h.id_ps=p.id_product'
            . ' AND h.obj_type="product" AND h.id_hesabfa>0'
            . ' WHERE p.id_category_default IN (' . implode(',', $ids) . ')',
            true,
            false
        );
        if (!is_array($products)) { return false; }
        foreach ($products as $product) {
            $idProduct = (int) $product['id_product'];
            if (!HesabfaJobRepository::enqueue(
                'sync_product_category',
                array('id_product' => $idProduct, 'source_hook' => 'category_path_changed'),
                'Product',
                $idProduct
            )) { return false; }
        }
        return true;
    }

    public static function categoryPayload($remote, $path)
    {
        $values = is_object($remote) ? get_object_vars($remote) : $remote;
        if (!is_array($values) || empty($values['Code']) || !isset($values['Name'], $values['ItemType'])
            || trim((string) $path) === '') {
            throw new InvalidArgumentException('An existing item and a category path are required.');
        }
        $allowed = array(
            'Code','Name','ItemType','Unit','SubUnit','ConversionFactor','Barcode',
            'BuyPrice','SellPrice','PurchasesTitle','SalesTitle','Tag','Description',
            'ProductCode','Active','SalesTaxable','PurchaseTaxable','TaxType','TaxId',
            'TaxUnit','ReorderPoint','LeadTime','MinimumOrder','PriceList',
        );
        $payload = array_intersect_key($values, array_flip($allowed));
        $payload['NodeFamily'] = (string) $path;
        return $payload;
    }

    public static function preservedValuesMatch(array $payload, $remote)
    {
        $values = is_object($remote) ? get_object_vars($remote) : $remote;
        if (!is_array($values)) { return false; }
        foreach ($payload as $key => $value) {
            if ($key === 'NodeFamily') { continue; }
            if (!array_key_exists($key, $values)) { return false; }
            if ($key === 'PriceList' && empty($value) && empty($values[$key])) { continue; }
            if (json_encode($value) !== json_encode($values[$key])) { return false; }
        }
        return true;
    }

    private function fail($code, $message)
    {
        HesabfaApiResponse::normalize((object) array(
            'Success' => false, 'ErrorCode' => $code, 'ErrorMessage' => $message,
        ));
        return false;
    }

    public function syncProduct($idProduct)
    {
        $idProduct = (int) $idProduct;
        if ($idProduct <= 0) { return false; }
        $product = new Product($idProduct, false, null, (int) Configuration::get('PS_SHOP_DEFAULT'));
        if (!Validate::isLoadedObject($product)) { return true; }
        $rows = Db::getInstance()->executeS(
            'SELECT id_hesabfa,id_ps_attribute FROM ' . _DB_PREFIX_ . 'ssb_hesabfa'
            . ' WHERE obj_type="product" AND id_ps=' . $idProduct . ' AND id_hesabfa>0',
            true,
            false
        );
        if (!is_array($rows)) { return false; }
        $api = new HesabfaApi();
        foreach ($rows as $row) {
            $code = (int) $row['id_hesabfa'];
            $attribute = (int) $row['id_ps_attribute'];
            $response = $api->itemGet($code);
            if (!is_object($response) || empty($response->Success) || !isset($response->Result)) {
                return false;
            }
            $remote = $response->Result;
            if ((int) $remote->Code !== $code) {
                return $this->fail('CATEGORY_SYNC_IDENTITY_MISMATCH', 'The remote item code changed.');
            }
            if (!empty($remote->Tag)) {
                $tag = json_decode($remote->Tag, true);
                if (!is_array($tag) || (isset($tag['id_product'])
                    && ((int) $tag['id_product'] !== $idProduct
                        || (int) ($tag['id_attribute'] ?? 0) !== $attribute))) {
                    return $this->fail('CATEGORY_SYNC_IDENTITY_MISMATCH', 'The item Tag conflicts with its current mapping.');
                }
            }
            if ((int) HesabfaMappingRepository::getHesabfaCode('product', $idProduct, $attribute) !== $code) {
                return $this->fail('CATEGORY_SYNC_MAPPING_CHANGED', 'The product mapping changed while reading the item.');
            }
            $path = $this->module->getCategoryPathForExport((int) $product->id_category_default);
            if (preg_match('/:\\s*$/u', $path)) {
                return $this->fail('CATEGORY_SYNC_CATEGORY_MISSING', 'The product has no usable default category path.');
            }
            if ((int) $remote->ItemType === 1) {
                $path = preg_replace('/^[^:]+/u', 'خدمات ', $path, 1);
            }
            if ((string) $remote->NodeFamily === (string) $path) { continue; }
            $payload = self::categoryPayload($remote, $path);
            $saved = $api->itemSave($payload);
            if (!is_object($saved) || empty($saved->Success) || !isset($saved->Result)) {
                return false;
            }
            if ((string) $saved->Result->Code !== (string) $remote->Code
                || (string) $saved->Result->Id !== (string) $remote->Id
                || (string) $saved->Result->NodeFamily !== $path
                || !self::preservedValuesMatch($payload, $saved->Result)) {
                return $this->fail('CATEGORY_SYNC_VERIFY_FAILED', 'The saved category or preserved item values did not match.');
            }
            Ssbhesabfa::addLegacyLog(
                'Hesabfa item category updated. Code: ' . $remote->Code . '. From: '
                    . $remote->NodeFamily . '. To: ' . $path,
                1, 'PRODUCT_CATEGORY_SYNCED', 'Product', $idProduct, true
            );
        }
        return true;
    }
}
