<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Optional integration check against a PrestaShop 9 installation; uses only in-memory fixtures.
// php tests/admin_post_csrf_native.php /path/to/prestashop [module/path] [baseline]
$shopRoot = $argv[1] ?? getenv('PRESTASHOP_ROOT');
if (!$shopRoot || !is_file($shopRoot . '/vendor/autoload.php')) {
    echo "SKIP: supply a PrestaShop 9 root to exercise the native CSRF manager\n";
    exit;
}
$moduleRoot = $argv[2] ?? dirname(__DIR__);
require $shopRoot . '/vendor/autoload.php';

use PrestaShopBundle\Security\Admin\SessionEmployeeProvider;
use PrestaShopBundle\Security\Admin\UserTokenManager;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;

class TokenProbeContainerAccess {
    public static $container;
    public static function getInstance() { return self::$container; }
}
class_alias('TokenProbeContainerAccess', 'PrestaShop\\PrestaShop\\Adapter\\SymfonyContainer');
class Tools {
    public static $manager;
    public static function getValue($key) { return $_POST[$key] ?? $_GET[$key] ?? false; }
    public static function getAdminTokenLite($controller) { return self::$manager->getSymfonyToken(); }
}
function ensureProbe($value, $message) { if (!$value) { throw new RuntimeException($message); } }
define('_PS_VERSION_', '9.2.1');
require $moduleRoot . '/classes/HesabfaSecurity.php';

$request = Request::create('https://example.invalid/admin1/', 'POST');
$request->setSession(new Session(new MockArraySessionStorage()));
$stack = new RequestStack(); $stack->push($request);
$csrf = new CsrfTokenManager(null, new SessionTokenStorage($stack), '');
$container = new Container();
$authentication = new TokenStorage();
$user = new InMemoryUser('csrf-employee-fixture', 'unused-fixture', array('ROLE_USER'));
$authentication->setToken(new UsernamePasswordToken($user, 'admin', array('ROLE_USER')));
$container->set('security.token_storage', $authentication);
$security = new Security($container);
// This dependency is unused because the fixture employee is already authenticated.
$employeeProvider = (new ReflectionClass(SessionEmployeeProvider::class))->newInstanceWithoutConstructor();
$native = new UserTokenManager($csrf, $stack, $security, $employeeProvider);
$container->set(UserTokenManager::class, $native);
TokenProbeContainerAccess::$container = $container;
Tools::$manager = $native;

$formToken = $native->getSymfonyToken();
$native->clear(); // A new HTTP request gets a different mask for the same session token.
$nextToken = $native->getSymfonyToken();
ensureProbe($formToken !== $nextToken, 'The fixture did not reproduce per-request masks.');
ensureProbe($csrf->isTokenValid(new CsrfToken($user->getUserIdentifier(), $formToken)), 'Form token is not valid in the real Symfony manager.');
$_GET = array(); $_POST = array('token'=>$formToken); $_SERVER['REQUEST_METHOD'] = 'POST';
$request->request->set('token', $formToken);
$controller = 'AdminSsbHesabfaManualPayment';
if (($argv[3] ?? '') === 'baseline') {
    ensureProbe(!HesabfaSecurity::validAdminPost($controller), 'Baseline no longer rejects a valid previous mask.');
    echo "PASS: reproduced valid same-session token rejection before the fix\n";
    exit;
}
ensureProbe(HesabfaSecurity::validAdminPost($controller), 'Valid previous-request mask was rejected.');
$_POST['token'] = 'wrong-token'; $request->request->set('token', 'wrong-token');
ensureProbe(!HesabfaSecurity::validAdminPost($controller), 'Invalid token was accepted.');

$otherRequest = Request::create('https://example.invalid/admin1/', 'POST');
$otherRequest->setSession(new Session(new MockArraySessionStorage()));
$otherStack = new RequestStack(); $otherStack->push($otherRequest);
$otherCsrf = new CsrfTokenManager(null, new SessionTokenStorage($otherStack), '');
$foreignToken = $otherCsrf->getToken($user->getUserIdentifier())->getValue();
$_POST['token'] = $foreignToken; $request->request->set('token', $foreignToken);
ensureProbe(!HesabfaSecurity::validAdminPost($controller), 'Token from another session was accepted.');

foreach (array('', false, array('invalid')) as $value) {
    $_POST['token'] = $value; $request->request->set('token', $value);
    ensureProbe(!HesabfaSecurity::validAdminPost($controller), 'Malformed token was accepted.');
}
$_POST = array(); $request->request->remove('token');
ensureProbe(!HesabfaSecurity::validAdminPost($controller), 'Missing token was accepted.');
$_POST = array('token'=>$formToken); $request->request->set('token', $formToken);
$_SERVER['REQUEST_METHOD'] = 'GET';
ensureProbe(!HesabfaSecurity::validAdminPost($controller), 'GET was accepted.');
$_SERVER['REQUEST_METHOD'] = 'POST';
$authentication->setToken(null);
ensureProbe(!HesabfaSecurity::validAdminPost($controller), 'Unauthenticated request was accepted.');
echo "PASS: real PrestaShop UserTokenManager and Symfony CSRF accept the prior mask; reject invalid, foreign-session, malformed, missing, GET and unauthenticated requests\n";
