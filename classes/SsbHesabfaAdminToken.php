<?php
if (!defined('_PS_VERSION_')) { exit; }

/** Validate the submitted field itself, including PrestaShop 9 masked CSRF tokens. */
final class SsbHesabfaAdminToken
{
    public static function isValid($value, $context, $expected)
    {
        if (!is_string($value) || $value === '' || !is_object($context)
            || empty($context->employee->id)) {
            return false;
        }
        if (is_string($expected) && $expected !== '' && hash_equals($expected, $value)) {
            return true;
        }
        $identifier = $context->employee->email ?? '';
        if (!is_string($identifier) || $identifier === ''
            || !class_exists('PrestaShop\\PrestaShop\\Adapter\\SymfonyContainer')) {
            return false;
        }
        try {
            $container = \PrestaShop\PrestaShop\Adapter\SymfonyContainer::getInstance();
            if ($container === null) { return false; }
            $service = 'Symfony\\Component\\Security\\Csrf\\CsrfTokenManagerInterface';
            if (!$container->has($service)) { $service = 'security.csrf.token_manager'; }
            if (!$container->has($service)) { return false; }

            return (bool) $container->get($service)->isTokenValid(
                new \Symfony\Component\Security\Csrf\CsrfToken($identifier, $value)
            );
        } catch (\Throwable $e) { return false; }
    }
}
