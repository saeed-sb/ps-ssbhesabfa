<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_2_3_57($module)
{
    // No setting migrations or accounting writes: each gateway retains its current default.
    return ($module->name ?? '') === 'ssbhesabfa';
}
