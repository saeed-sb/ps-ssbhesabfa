<?php
/**
* 2007-2020 PrestaShop
*
* NOTICE OF LICENSE
*
* This source file is subject to the Academic Free License (AFL 3.0)
* that is bundled with this package in the file LICENSE.txt.
* It is also available through the world-wide-web at this URL:
* http://opensource.org/licenses/afl-3.0.php
* If you did not receive a copy of the license and are unable to
* obtain it through the world-wide-web, please send an email
* to license@prestashop.com so we can send you a copy immediately.
*
* DISCLAIMER
*
* Do not edit or add to this file if you wish to upgrade PrestaShop to newer
* versions in the future. If you wish to customize PrestaShop for your
* needs please refer to http://www.prestashop.com for more information.
*
*  @author    PrestaShop SA <contact@prestashop.com>
*  @copyright 2007-2020 PrestaShop SA
*  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*  International Registered Trademark & Property of PrestaShop SA
*/

/**
 * In some cases you should not drop the tables.
 * Maybe the merchant will just try to reset the module
 * but does not want to loose all of the data associated to the module.
 */


$query = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'ssb_hesabfa_webhook_signal`';
if (!Db::getInstance()->execute($query)) { return false; }

$query = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'ssb_hesabfa_webhook_change`';
if (!Db::getInstance()->execute($query)) { return false; }
$query = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'ssb_hesabfa_rate_limit`';
if (!Db::getInstance()->execute($query)) { return false; }

$query = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'ssb_hesabfa`';

if (Db::getInstance()->execute($query) == false) {
    return false;
}


$query = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'ssb_hesabfa_log`';

if (Db::getInstance()->execute($query) == false) {
    return false;
}

$query = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'ssb_hesabfa_operation`';
if (Db::getInstance()->execute($query) == false) {
    return false;
}

$query = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'ssb_hesabfa_issue`';
if (Db::getInstance()->execute($query) == false) {
    return false;
}

$query = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'ssb_hesabfa_job`';
if (Db::getInstance()->execute($query) == false) {
    return false;
}

$query = 'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'ssb_hesabfa_api_request`';
if (Db::getInstance()->execute($query) == false) {
    return false;
}

return true;
