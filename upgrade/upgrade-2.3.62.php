<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_2_3_62($module)
{
    require_once dirname(__DIR__) . '/classes/HesabfaLegacyQueueMigration.php';
    require_once dirname(__DIR__) . '/classes/HesabfaWebhookChangeRepository.php';

    return HesabfaLegacyQueueMigration::run()
        && HesabfaWebhookChangeRepository::installPullSignal();
}
