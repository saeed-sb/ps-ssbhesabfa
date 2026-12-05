<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// php tests/native_admin_token.php /path/to/prestashop
// This integration test uses only in-memory fixtures; it does not boot the shop or send requests.
$root = $argv[1] ?? getenv('PRESTASHOP_ROOT');
if (!$root || !is_file($root . '/vendor/autoload.php')) {
    echo "SKIP: supply a PrestaShop root for the native CSRF integration test\n";
    exit;
}
require $root . '/vendor/autoload.php';
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;
class NativeTokenContainerFixture {
    public static $container;
    public static function getInstance() { return self::$container; }
}
class_alias('NativeTokenContainerFixture', 'PrestaShop\\PrestaShop\\Adapter\\SymfonyContainer');
class UnavailableCsrfFixture { public function isTokenValid($value) { throw new RuntimeException('unavailable'); } }
function checkNativeToken($ok, $message) { if (!$ok) { throw new RuntimeException($message); } }
define('_PS_VERSION_', '9.2.1');
require dirname(__DIR__) . '/classes/SsbHesabfaAdminToken.php';
$context = (object) array('employee'=>(object) array('id'=>6, 'email'=>'csrf-fixture@example.invalid'));
checkNativeToken(SsbHesabfaAdminToken::isValid('legacy-fixture', $context, 'legacy-fixture'), 'Legacy token rejected');
checkNativeToken(!SsbHesabfaAdminToken::isValid('wrong', $context, 'legacy-fixture'), 'Invalid legacy token accepted');
$request = Request::create('https://example.invalid/admin1/', 'POST');
$request->setSession(new Session(new MockArraySessionStorage()));
$stack = new RequestStack(); $stack->push($request);
$manager = new CsrfTokenManager(null, new SessionTokenStorage($stack), '');
$identifier = $context->employee->email;
$form = $manager->getToken($identifier)->getValue();
$next = $manager->getToken($identifier)->getValue();
checkNativeToken($form !== $next, 'Per-request masks were not reproduced');
$container = new Container();
$service = 'Symfony\\Component\\Security\\Csrf\\CsrfTokenManagerInterface';
$container->set($service, $manager); NativeTokenContainerFixture::$container = $container;
$_GET['token'] = $next; // A valid URL token must not authorize a bad submitted field.
checkNativeToken(SsbHesabfaAdminToken::isValid($form, $context, $next), 'Valid prior mask rejected');
checkNativeToken(!SsbHesabfaAdminToken::isValid('wrong', $context, $next), 'Invalid field accepted through valid URL token');
foreach (array('', null, false, 1, array('invalid')) as $bad) {
    checkNativeToken(!SsbHesabfaAdminToken::isValid($bad, $context, $next), 'Malformed token accepted');
}
$context->employee->email = 'other-employee@example.invalid';
checkNativeToken(!SsbHesabfaAdminToken::isValid($form, $context, $next), 'Other employee accepted');
$context->employee->email = $identifier;
$otherRequest = Request::create('https://example.invalid/admin1/', 'POST');
$otherRequest->setSession(new Session(new MockArraySessionStorage()));
$otherStack = new RequestStack(); $otherStack->push($otherRequest);
$otherManager = new CsrfTokenManager(null, new SessionTokenStorage($otherStack), '');
$foreign = $otherManager->getToken($identifier)->getValue();
checkNativeToken(!SsbHesabfaAdminToken::isValid($foreign, $context, $next), 'Foreign session accepted');
$context->employee->id = 0;
checkNativeToken(!SsbHesabfaAdminToken::isValid($form, $context, $next), 'Missing employee accepted');
$context->employee->id = 6;
$container->set($service, null); $container->set('security.csrf.token_manager', $manager);
checkNativeToken(SsbHesabfaAdminToken::isValid($form, $context, $next), 'Legacy CSRF service ID rejected');
$container->set('security.csrf.token_manager', new UnavailableCsrfFixture());
checkNativeToken(!SsbHesabfaAdminToken::isValid($form, $context, $next), 'Validator failure accepted');
echo "PASS: SsbHesabfaAdminToken legacy, native masks, strict field, malformed tokens, employee/session isolation and validator failure\n";
