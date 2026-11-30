<?php
if (!defined('_PS_VERSION_')) { exit; }
function upgrade_module_2_3_59($module)
{
    // Route settings are independent; the upgrade never changes or replays accounting entries.
    return ($module->name ?? '') === 'ssbhesabfa';
}
