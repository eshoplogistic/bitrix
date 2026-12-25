<?php
/** Пункт "Журнал автовыгрузки в ТК" в меню "Магазин" (CAdminMenu подключает admin/menu.php
 * установленных модулей сам) */

use Bitrix\Main\Localization\Loc;

/** @global CMain $APPLICATION */
global $APPLICATION;

Loc::loadMessages(__FILE__);

if ($APPLICATION->GetGroupRight('sale') < 'R') {
    return false;
}

return array(
    'parent_menu' => 'global_menu_store',
    'section' => 'eshoplogistic_delivery',
    'sort' => 1500,
    'text' => Loc::getMessage('ESHOP_LOGISTIC_MENU_AUTO_EXPORT'),
    'title' => Loc::getMessage('ESHOP_LOGISTIC_MENU_AUTO_EXPORT_TITLE'),
    'url' => 'eshoplogistic_delivery_autoexport.php?lang=' . LANGUAGE_ID,
    'icon' => 'sale_menu_icon_orders',
    'items_id' => 'menu_eshoplogistic_delivery_autoexport',
    'more_url' => array('eshoplogistic_delivery_autoexport.php'),
);
