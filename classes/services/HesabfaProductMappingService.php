<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

class HesabfaProductMappingService
{
    protected $module;

    public function __construct($module)
    {
        $this->module = $module;
    }

    public function syncFromAdminRequest($idProduct, Product $product)
    {
        $result = array(
            'has_input' => false,
            'success' => true,
            'messages' => array(),
            'errors' => array(),
            'removed' => false,
        );

        // Product editors may save ordinary product changes without Sync privileges.
        // Mapping fields from such requests have no authority.
        if (!$this->module->canAdminAction('Sync', 'edit')) {
            return $result;
        }
        $this->processField($result, (int) $idProduct, 0, 'ssbhesabfa_hesabfa_item_code_0', $this->module->l('Base product', 'ssbhesabfa'));

        if ($product->hasAttributes() > 0) {
            $combinations = $product->getAttributesResume((int) $this->module->id_default_lang);
            if (is_array($combinations)) {
                foreach ($combinations as $combination) {
                    $idAttribute = (int) $combination['id_product_attribute'];
                    $label = isset($combination['attribute_designation']) && $combination['attribute_designation'] !== ''
                        ? (string) $combination['attribute_designation']
                        : $this->module->l('Combination', 'ssbhesabfa') . ' #' . $idAttribute;
                    $this->processField(
                        $result,
                        (int) $idProduct,
                        $idAttribute,
                        'ssbhesabfa_hesabfa_item_code_' . $idAttribute,
                        $label
                    );
                }
            }
        }

        return $result;
    }

    protected function processField(array &$result, $idProduct, $idAttribute, $fieldName, $label)
    {
        if (!Tools::getIsset($fieldName)) {
            return;
        }

        $result['has_input'] = true;
        $raw = trim($this->normalizeDigits((string) Tools::getValue($fieldName, '')));
        $current = HesabfaMappingRepository::getProductMappingRow((int) $idProduct, (int) $idAttribute);

        if ($raw === '') {
            // Product forms can submit this field empty even when the operator did
            // not explicitly edit the mapping. Empty therefore means "unchanged".
            // Removing a mapping implicitly is unsafe because the next outbound
            // sync would create a second Hesabfa item.
            return;
        }

        if (!ctype_digit($raw) || (int) $raw <= 0) {
            $result['success'] = false;
            $result['errors'][] = sprintf($this->module->l('The Hesabfa item code for %s must be a positive integer.', 'ssbhesabfa'), $label);
            return;
        }

        $code = (int) $raw;
        $conflict = HesabfaMappingRepository::getProductMappingByHesabfaCode($code);
        if ($conflict && ((int) $conflict['id_ps'] !== (int) $idProduct || (int) $conflict['id_ps_attribute'] !== (int) $idAttribute)) {
            $result['success'] = false;
            $result['errors'][] = sprintf(
                $this->module->l('Hesabfa item code %1$s is already assigned to product %2$s, combination %3$s.', 'ssbhesabfa'),
                $code,
                (int) $conflict['id_ps'],
                (int) $conflict['id_ps_attribute']
            );
            return;
        }

        if ($current && (int) $current['id_hesabfa'] === $code) {
            return;
        }

        if (!self::verifyBindings(new HesabfaApi(), array($code => array((int) $idProduct, (int) $idAttribute)))) {
            $result['success'] = false;
            $result['errors'][] = sprintf($this->module->l('Could not verify that Hesabfa item %1$s belongs to %2$s. Check the item tag and connection.', 'ssbhesabfa'), $code, $label);
            return;
        }

        $saved = $this->module->withProductSyncLock($idProduct, function () use ($idProduct, $idAttribute, $current, $code) {
            return HesabfaMappingRepository::claimProductMapping($idProduct, $idAttribute, $current, $code);
        });
        if (!$saved) {
            $result['success'] = false;
            $result['errors'][] = sprintf($this->module->l('Could not save the Hesabfa mapping for %s.', 'ssbhesabfa'), $label);
            return;
        }

        Ssbhesabfa::addModuleLog('Product mapping verified and changed from ' . ($current ? (int) $current['id_hesabfa'] : 0) . ' to ' . $code . '.', 'INFO', null, 'Product', $idProduct . '-' . $idAttribute);
        $result['messages'][] = sprintf($this->module->l('The Hesabfa mapping for %s was saved.', 'ssbhesabfa'), $label);
    }

    public static function productIdentity($tag)
    {
        $data = is_string($tag) ? json_decode($tag, true) : null;
        if (!is_array($data) || !isset($data['id_product'])) {
            return false;
        }
        $product = $data['id_product'];
        $attribute = array_key_exists('id_attribute', $data) ? $data['id_attribute'] : 0;
        foreach (array($product, $attribute) as $value) {
            if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value)
                || ltrim((string) $value, '0') !== ltrim((string) (int) $value, '0')) {
                return false;
            }
        }
        return (int) $product > 0 ? array((int) $product, (int) $attribute) : false;
    }

    // Numeric mapping codes in PrestaShop may be zero-padded by Hesabfa.
    public static function verifyBindings($api, array $expected, array $remoteIds = array())
    {
        if (!$expected) {
            return true;
        }
        $response = $api->itemGetItemsByCodes(array_keys($expected), true);
        if (!is_object($response) || empty($response->Success)) {
            return false;
        }
        if (!isset($response->Result->List) || !is_array($response->Result->List)) {
            return self::bindingChanged(key($expected));
        }
        foreach ($response->Result->List as $remote) {
            if (!isset($remote->Code) || (!is_string($remote->Code) && !is_int($remote->Code)) || !ctype_digit((string) $remote->Code)) {
                return self::bindingChanged(key($expected));
            }
            $code = (int) $remote->Code;
            if (!isset($expected[$code])
                || (isset($remoteIds[$code]) && (!isset($remote->Id) || (string) $remote->Id !== $remoteIds[$code]))
                || self::productIdentity(isset($remote->Tag) ? $remote->Tag : null) !== $expected[$code]) {
                return self::bindingChanged($code);
            }
            unset($expected[$code]);
        }
        return !$expected || self::bindingChanged(key($expected));
    }

    public static function bindingChanged($code)
    {
        $message = 'Product mapping could not be verified. Review the local mapping and remote item tag for code ' . (int) $code . '.';
        HesabfaApiResponse::normalize((object) array('Success' => false, 'ErrorCode' => 'PRODUCT_MAPPING_REVIEW_REQUIRED', 'ErrorMessage' => $message));
        Ssbhesabfa::addModuleLog($message, 'WARNING', 'PRODUCT_MAPPING_REVIEW_REQUIRED', 'Product', null);
        return false;
    }

    protected function normalizeDigits($value)
    {
        $persianDigits = json_decode('["\\u06f0","\\u06f1","\\u06f2","\\u06f3","\\u06f4","\\u06f5","\\u06f6","\\u06f7","\\u06f8","\\u06f9"]', true);
        $arabicDigits = json_decode('["\\u0660","\\u0661","\\u0662","\\u0663","\\u0664","\\u0665","\\u0666","\\u0667","\\u0668","\\u0669"]', true);
        $latinDigits = array('0', '1', '2', '3', '4', '5', '6', '7', '8', '9');

        if (!is_array($persianDigits) || !is_array($arabicDigits)) {
            return (string) $value;
        }

        return str_replace(array_merge($persianDigits, $arabicDigits), array_merge($latinDigits, $latinDigits), (string) $value);
    }
}
