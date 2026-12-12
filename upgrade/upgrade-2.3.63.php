<?php
if (!defined('_PS_VERSION_')) { exit; }

function upgrade_module_2_3_63($module)
{
    return $module->registerHook('actionObjectCategoryUpdateBefore')
        && $module->registerHook('actionObjectCategoryUpdateAfter')
        && $module->registerHook('actionObjectCategoryDeleteBefore');
}
