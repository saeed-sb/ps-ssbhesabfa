<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('_PS_VERSION_', '8.2.9');
define('_DB_NAME_', 'manual_receivable_fixture');
class Db { public static function getInstance() { return new self(); } public function getValue($sql, $cache) { return 1; } }
class Configuration {
    public static $values;
    public static function get($key) { return self::$values[$key] ?? false; }
}
class Tools {
    public static $values;
    public static function getValue($key, $default = false) { return self::$values[$key] ?? $default; }
}
class Validate { public static function isDateFormat($value) { return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $value); } }
class Currency { public $iso_code = 'IRR'; public $name = 'Rial'; public function __construct($id) {} }
class HesabfaOperationRepository { public static function releaseOwned() {} }
class HesabfaApi {
    public static $receipts, $documents, $writes, $failFee, $readFail, $missingNumber;
    public static function ok($result) { return json_decode(json_encode(array('Success' => true, 'Result' => $result))); }
    public function receiptGetReceipts($type, $query) {
        if (self::$readFail) { return (object) array('Success' => false, 'ErrorMessage' => 'offline'); }
        $list = array_slice(self::$receipts, $query['skip'], $query['take']);
        return self::ok(array('List' => $list, 'FilteredCount' => count(self::$receipts)));
    }
    public function invoiceSavePayment($invoice, $target, $date, $amount, $ref, $description, $fee, $project) {
        self::$writes[] = array('receipt', $target, $amount, $fee, $description);
        $number = 7001 + count(self::$receipts);
        self::$receipts[] = array('Number' => $number, 'DateTime' => $date . 'T00:00:00', 'Currency' => 'IRR',
            'Invoice' => array('Number' => $invoice, 'InvoiceType' => 0),
            'Transactions' => array(array('Bank' => null, 'Cash' => null, 'PettyCash' => null,
                'Contact' => array('Code' => $target['contactCode']), 'Account' => $target['accountPath'],
                'Reference' => $ref, 'Amount' => $amount, 'TransactionFee' => $fee)));
        return self::ok(self::$missingNumber ? array() : array('Number' => $number));
    }
    public function documentSave($d) {
        self::$writes[] = array('expense', $d);
        if (self::$failFee) { return (object) array('Success' => false, 'ErrorMessage' => 'fee failed'); }
        $number = 9001 + count(self::$documents);
        $doc = array('Number' => $number, 'Date' => $d['date'], 'Debit' => $d['debit'], 'Credit' => $d['credit'], 'Transactions' => array());
        foreach ($d['transactions'] as $t) {
            $line = array('BankCode' => '', 'ContactCode' => '');
            foreach ($t as $key => $value) { $line[ucfirst($key)] = $value; }
            $doc['Transactions'][] = $line;
        }
        self::$documents[$number] = $doc;
        return self::ok(array('Number' => $number));
    }
    public function documentGet($number) {
        return isset(self::$documents[$number]) ? self::ok(self::$documents[$number]) : (object) array('Success' => false, 'ErrorCode' => 112);
    }
}
require dirname(__DIR__) . '/classes/HesabfaFreightPerson.php';
require dirname(__DIR__) . '/classes/services/HesabfaPaymentFeeService.php';
require dirname(__DIR__) . '/classes/traits/HesabfaPaymentTrait.php';
require dirname(__DIR__) . '/classes/traits/HesabfaAdminUiTrait.php';
class ManualReceivableSubject {
    use HesabfaPaymentTrait, HesabfaAdminUiTrait;
    const HESABFA_QESTYAR_RECEIVABLE_ACCOUNT_PATH = 'Assets : Current : Receivable';
    const HESABFA_DEFAULT_BANK_ACCOUNT_PATH = 'Assets:Bank';
    public $operations = array(), $claim = true, $issues = array();
    public function submit() { return $this->processManualGatewayPayment(); }
    public function options() { return $this->getManualGatewayPaymentMethodOptions(); }
    public function form() { return $this->getManualGatewayPaymentForm(); }
    public function getPaymentMethodsName() { return array(array('id' => 'TEST', 'name' => 'Gateway')); }
    public function l($text) { return $text; }
    public static function getPriceInHesabfaDefaultCurrency($amount) { return $amount * 10; }
    public function getOperationByKey($key) { return $this->operations[$key] ?? false; }
    public function getCompletedOperation($key) { $row = $this->getOperationByKey($key); return $row && $row['status'] === 'success' ? $row : false; }
    public function buildOperationKey($type, $parts) { return $type . ':' . implode(':', $parts); }
    public function startOperation($key, $type, $object, $id, ?array $plan = null) {
        $row = $this->getOperationByKey($key);
        if (!$this->claim || ($row && !in_array($row['status'], array('failed', 'pending'), true))) { return false; }
        $this->operations[$key] = array_merge($row ?: array('payment_plan' => $plan === null ? null : json_encode($plan)), array('status' => 'pending'));
        return true;
    }
    public function finishOperation($key, $status, $message, $ref = null) {
        $this->operations[$key] = array_merge($this->operations[$key], array('status' => $status, 'external_reference' => $ref));
        return true;
    }
    public function normalizeHesabfaResponse($r) { return $r; }
    public function isHesabfaSuccess($r) { return !empty($r->Success); }
    public function getHesabfaErrorMessage($r) { return $r->ErrorMessage ?? ''; }
    public function addFollowUpIssue($type, $message, $object, $id, $key, $level) { $this->issues[] = $message; }
    public static function addModuleLog($message, $level, $code, $type, $id) {}
}
function fresh() {
    Configuration::$values = array('TEST_QESTYAR_RECEIVABLE_FROM_PAYMENT' => 31360, 'TEST_RECEIVABLE_CONTACT_CODE' => '098132',
        'TEST_FEE_TYPE' => 'percent', 'TEST_FEE_PERCENT' => 7.7, 'TEST_CUSTOMER_CHARGE_PERCENT' => 10,
        'TEST_FEE_PAYER' => 'customer', 'TEST_EXPENSE_ACCOUNT_PATH' => 'Expenses:Gateway', 'TEST_MANUAL_ACCOUNTING_METHOD' => 'gross_expense');
    Tools::$values = array('SSBHESABFA_MANUAL_PAYMENT_METHOD' => 'TEST', 'SSBHESABFA_MANUAL_INVOICE_NUMBER' => 42,
        'SSBHESABFA_MANUAL_GATEWAY_PAID_AMOUNT' => 1100, 'SSBHESABFA_MANUAL_TRANSACTION_NUMBER' => 'gateway-ref-42',
        'SSBHESABFA_MANUAL_PAYMENT_DATE' => '2026-11-29');
    HesabfaApi::$receipts = HesabfaApi::$documents = HesabfaApi::$writes = array();
    HesabfaApi::$failFee = HesabfaApi::$readFail = HesabfaApi::$missingNumber = false;
    return new ManualReceivableSubject();
}
$checks = 0;
function check($ok, $label) { global $checks; ++$checks; if (!$ok) { throw new RuntimeException($label); } }
$s = fresh(); check(count($s->options()) === 1, 'Contact gateway is available without any bank');
check($s->submit()['success'], 'Credit receipt succeeds');
check(count(HesabfaApi::$writes) === 2 && HesabfaApi::$writes[0][2] === 11000.0 && HesabfaApi::$writes[0][3] === 0, 'Full gross goes to receipt without a transaction fee');
check(HesabfaApi::$writes[0][1] === array('accountPath' => ManualReceivableSubject::HESABFA_QESTYAR_RECEIVABLE_ACCOUNT_PATH, 'contactCode' => '098132'), 'Receipt targets the gateway contact');
$doc = HesabfaApi::$documents[9001];
check($doc['Debit'] === 847.0 && $doc['Transactions'][0]['AccountPath'] === 'Expenses:Gateway', 'Full gateway fee is debited as expense');
check($doc['Transactions'][1]['ContactCode'] === '098132' && $doc['Transactions'][1]['BankCode'] === '' && $doc['Transactions'][1]['Amount'] === 847.0, 'Fee credit reduces the same gateway contact');
check(strpos(HesabfaApi::$writes[0][4], 'دریافت') !== false && strpos(HesabfaApi::$writes[1][1]['description'], 'کارمزد') !== false, 'Descriptions are Persian');
HesabfaApi::$writes = array(); check($s->submit()['success'] && !HesabfaApi::$writes, 'Duplicate verifies and writes nothing');
HesabfaApi::$receipts[0]['Transactions'][0]['Contact']['Code'] = '98132';
check($s->submit()['success'], 'Equivalent contact code padding is accepted');
foreach (array('contact', 'amount', 'date', 'currency', 'account', 'bank', 'reference', 'number') as $edit) {
    $s = fresh(); $s->submit(); HesabfaApi::$writes = array();
    $receipt =& HesabfaApi::$receipts[0]; $t =& $receipt['Transactions'][0];
    if ($edit === 'contact') { $t['Contact']['Code'] = '123'; }
    if ($edit === 'amount') { $t['Amount'] = 10000; }
    if ($edit === 'date') { $receipt['DateTime'] = '2026-11-28T00:00:00'; }
    if ($edit === 'currency') { $receipt['Currency'] = 'IRT'; }
    if ($edit === 'account') { $t['Account'] = 'Other'; }
    if ($edit === 'bank') { $t['Bank'] = array('Code' => 3); }
    if ($edit === 'reference') { $t['Reference'] = 'edited'; }
    if ($edit === 'number') { $receipt['Number'] = 7777; }
    check(!$s->submit()['success'] && !HesabfaApi::$writes, 'Edited receipt blocks replay: ' . $edit);
    unset($receipt, $t);
}
$s = fresh(); HesabfaApi::$failFee = true; check(!$s->submit()['success'], 'Fee failure is visible');
Configuration::$values['TEST_FEE_PERCENT'] = 50; Configuration::$values['TEST_RECEIVABLE_CONTACT_CODE'] = '76543';
Configuration::$values['TEST_EXPENSE_ACCOUNT_PATH'] = 'Expenses:Changed'; Configuration::$values['TEST_QESTYAR_RECEIVABLE_FROM_PAYMENT'] = 0;
HesabfaApi::$failFee = false; HesabfaApi::$writes = array();
check($s->submit()['success'] && count(HesabfaApi::$writes) === 1 && (float) HesabfaApi::$documents[9001]['Debit'] === 847.0
    && HesabfaApi::$documents[9001]['Transactions'][1]['ContactCode'] === '098132', 'Fee retry preserves original plan after settings and mode change');
$s = fresh(); Configuration::$values['TEST_FEE_PERCENT'] = 0;
check($s->submit()['success'] && count(HesabfaApi::$writes) === 1, 'No fee creates only receipt');
$s = fresh(); Configuration::$values['TEST_FEE_TYPE'] = 'fixed'; Configuration::$values['TEST_FEE_FIXED'] = 750;
check(count($s->options()) === 1 && $s->submit()['success'] && HesabfaApi::$documents[9001]['Debit'] === 750.0, 'Fixed fee contact mode works');
foreach (array('TEST_RECEIVABLE_CONTACT_CODE' => '', 'TEST_EXPENSE_ACCOUNT_PATH' => '', 'TEST_FEE_PERCENT' => 101) as $key => $value) {
    $s = fresh(); Configuration::$values[$key] = $value;
    check(!$s->submit()['success'] && !HesabfaApi::$writes, 'Invalid settings cannot partially write: ' . $key);
}
$s = fresh(); HesabfaApi::$readFail = true;
check(!$s->submit()['success'] && !HesabfaApi::$writes, 'Unavailable receipt verification cannot authorize a payment');
$s = fresh(); HesabfaApi::$missingNumber = true;
check(!$s->submit()['success'], 'Missing receipt number is ambiguous');
HesabfaApi::$missingNumber = false; HesabfaApi::$writes = array();
check(!$s->submit()['success'] && !HesabfaApi::$writes, 'Ambiguous receipt response cannot create another receipt');
$s = fresh(); Tools::$values['SSBHESABFA_MANUAL_TRANSACTION_NUMBER'] = '';
check($s->submit()['success'], 'Empty reference generates a reference'); HesabfaApi::$writes = array();
check($s->submit()['success'] && !HesabfaApi::$writes, 'Empty reference double submission is idempotent');
$s = fresh(); $key = 'manual_invoice_payment:42:TEST:gateway-ref-42';
$s->operations[$key] = array('status' => 'success', 'external_reference' => 'receipt:123');
check(!$s->submit()['success'] && !HesabfaApi::$writes, 'Historical bank payment cannot become a second credit receipt');
$s = fresh(); $s->claim = false;
check(!$s->submit()['success'] && !HesabfaApi::$writes, 'Failed claim prevents payment');
$s = fresh(); $s->submit(); HesabfaApi::$receipts = HesabfaApi::$writes = array();
check(!$s->submit()['success'] && !HesabfaApi::$writes, 'Deleted receipt requires fee reconciliation');
$s = fresh(); $s->submit(); Tools::$values['SSBHESABFA_MANUAL_GATEWAY_PAID_AMOUNT'] = 1200; HesabfaApi::$writes = array();
check(!$s->submit()['success'] && !HesabfaApi::$writes, 'Changed amount cannot bypass persisted plan');
$s = fresh(); check(strpos($s->form()['form']['submit']['title'], 'income') === false, 'Form describes accounting documents');

$s = fresh(); unset(Configuration::$values['TEST_MANUAL_ACCOUNTING_METHOD']);
Configuration::$values['TEST_INCOME_ACCOUNT_PATH'] = 'Income:Gateway';
check($s->submit()['success'] && HesabfaApi::$writes[0][2] === 10000.0
    && HesabfaApi::$documents[9001]['Debit'] === 153.0,
    'Manual defaults to base receipt and net income even when website checkout uses gross accounting');

$s = fresh(); Configuration::$values['TEST_MANUAL_ACCOUNTING_METHOD'] = 'net_income';
Configuration::$values['TEST_INCOME_ACCOUNT_PATH'] = 'Income:Gateway';
check(strpos($s->options()[0]['name'], 'net fee income') !== false, 'Manual list shows the selected method');
check($s->submit()['success'] && HesabfaApi::$writes[0][2] === 10000.0, 'Net method posts the base amount to the invoice');
$income = HesabfaApi::$documents[9001];
check($income['Debit'] === 153.0 && $income['Transactions'][0]['ContactCode'] === '098132'
    && $income['Transactions'][0]['AccountPath'] === ManualReceivableSubject::HESABFA_QESTYAR_RECEIVABLE_ACCOUNT_PATH
    && $income['Transactions'][0]['BankCode'] === ''
    && $income['Transactions'][1]['AccountPath'] === 'Income:Gateway' && $income['Transactions'][1]['Type'] === 1,
    'Net income debits the same gateway contact and credits the configured income account');
HesabfaApi::$writes = array(); Configuration::$values['TEST_MANUAL_ACCOUNTING_METHOD'] = 'gross_expense';
Configuration::$values['TEST_CUSTOMER_CHARGE_PERCENT'] = 30;
check($s->submit()['success'] && !HesabfaApi::$writes, 'Changing the selected method does not re-post an existing net receipt or income');
$s = fresh(); Configuration::$values['TEST_MANUAL_ACCOUNTING_METHOD'] = 'net_income';
Configuration::$values['TEST_INCOME_ACCOUNT_PATH'] = 'Income:Gateway'; HesabfaApi::$failFee = true;
check(!$s->submit()['success'], 'Income failure is reported after the receipt');
HesabfaApi::$failFee = false; HesabfaApi::$writes = array();
Configuration::$values['TEST_MANUAL_ACCOUNTING_METHOD'] = 'gross_expense';
Configuration::$values['TEST_INCOME_ACCOUNT_PATH'] = 'Income:Changed';
Configuration::$values['TEST_RECEIVABLE_CONTACT_CODE'] = '76543';
check($s->submit()['success'] && count(HesabfaApi::$writes) === 1
    && (float) HesabfaApi::$documents[9001]['Debit'] === 153.0
    && HesabfaApi::$documents[9001]['Transactions'][1]['AccountPath'] === 'Income:Gateway'
    && HesabfaApi::$documents[9001]['Transactions'][0]['ContactCode'] === '098132',
    'Income retry completes the saved plan despite changes to method, contact and income account');
foreach (array('amount', 'contact', 'account', 'date', 'currency', 'reference', 'bank', 'deleted') as $edit) {
    $s = fresh(); Configuration::$values['TEST_MANUAL_ACCOUNTING_METHOD'] = 'net_income';
    Configuration::$values['TEST_INCOME_ACCOUNT_PATH'] = 'Income:Gateway'; $s->submit(); HesabfaApi::$writes = array();
    if ($edit === 'amount') { HesabfaApi::$documents[9001]['Transactions'][0]['Amount'] = 1; }
    if ($edit === 'contact') { HesabfaApi::$documents[9001]['Transactions'][0]['ContactCode'] = '123'; }
    if ($edit === 'account') { HesabfaApi::$documents[9001]['Transactions'][1]['AccountPath'] = 'Income:Other'; }
    if ($edit === 'date') { HesabfaApi::$documents[9001]['Date'] = '2026-11-28'; }
    if ($edit === 'currency') { HesabfaApi::$documents[9001]['Transactions'][0]['Currency'] = 'IRT'; }
    if ($edit === 'reference') { HesabfaApi::$documents[9001]['Transactions'][0]['Info'] = 'other'; }
    if ($edit === 'bank') { HesabfaApi::$documents[9001]['Transactions'][0]['BankCode'] = '0019'; }
    if ($edit === 'deleted') { HesabfaApi::$documents = array(); }
    check(!$s->submit()['success'] && !HesabfaApi::$writes, 'Changed income prevents duplicate writes: ' . $edit);
}
$s = fresh(); Configuration::$values['TEST_MANUAL_ACCOUNTING_METHOD'] = 'net_income';
check(!$s->submit()['success'] && !HesabfaApi::$writes, 'Missing income path is rejected before recording a receipt');
$s = fresh(); Configuration::$values['TEST_MANUAL_ACCOUNTING_METHOD'] = 'net_income';
Configuration::$values['TEST_CUSTOMER_CHARGE_PERCENT'] = 0;
check($s->submit()['success'] && HesabfaApi::$documents[9001]['Debit'] === 847.0,
    'A net method loss records the uncovered fee expense on the same contact');
$s = fresh(); Configuration::$values['TEST_MANUAL_ACCOUNTING_METHOD'] = 'invalid';
check(!$s->submit()['success'] && !HesabfaApi::$writes, 'An invalid selection cannot post accounting entries');
$s = fresh(); Configuration::$values['TEST_MANUAL_ACCOUNTING_METHOD'] = 'net_income';
Configuration::$values['TEST_INCOME_ACCOUNT_PATH'] = 'Income:Gateway';
Configuration::$values['TEST_QESTYAR_RECEIVABLE_FROM_PAYMENT'] = 0;
check($s->submit()['success'] && HesabfaApi::$receipts[0]['Transactions'][0]['Bank'] === null,
    'Explicit net mode posts to the contact independently of the automatic Qestyar setting');
$s = fresh(); $s->submit();
$key = 'manual_invoice_payment:42:TEST:gateway-ref-42';
$oldPlan = json_decode($s->operations[$key]['payment_plan'], true);
foreach (array('accounting_method', 'gross_amount', 'income', 'income_path', 'income_contact', 'income_description') as $field) { unset($oldPlan[$field]); }
$s->operations[$key]['payment_plan'] = json_encode($oldPlan);
Configuration::$values['TEST_MANUAL_ACCOUNTING_METHOD'] = 'net_income'; HesabfaApi::$writes = array();
check($s->submit()['success'] && !HesabfaApi::$writes, 'Plans created before the selector retain their original gross accounting');
echo json_encode(array('success' => true, 'checks' => $checks, 'external_operations' => 0)), "\n";
