<?php

use Bitrix\Main,
    Bitrix\Sale,
    Bitrix\Main\Loader,
    Eshoplogistic\Delivery\Event\Unloading,
    Eshoplogistic\Delivery\Config;
use Bitrix\Main\Localization\Loc;

require_once($_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/prolog_admin_before.php");

Loader::includeModule("sale");
Loader::includeModule("eshoplogistic.delivery");
IncludeModuleLangFile(__FILE__);

$request = \Bitrix\Main\Application::getInstance()->getContext()->getRequest();

$SALE_RIGHT = $APPLICATION->GetGroupRight('sale');
if ($SALE_RIGHT !== 'W') {
    $APPLICATION->AuthForm(GetMessage('ACCESS_DENIED'));
}

$ID = (int)$request->getQuery('elementId');
if ($ID <= 0) {
    die('Bad request');
}

// Страница меняет статус заказа (updateStatusById) — без sessid её можно было бы вызвать
// чужой ссылкой (CSRF). sessid добавляется в content_url при построении меню
// (Unloading::OrderDetailAdminContextMenuShow).
if (!check_bitrix_sessid()) {
    die('Access denied');
}

$unloading = new Unloading();
$status = $unloading->infoOrder($ID);
// Заявка ждала подтверждения ТК (ПЭК) — подтверждение пришло, снимаем флаг и сохраняем номер/статус.
if (is_array($status['data'] ?? null) && Unloading::isExportConfirmed($status['data']) && $unloading->getPendingConfirmation($ID)) {
    $unloading->clearPendingConfirmation($ID);
    $unloading->saveStatusAnswer($ID, $status['data']);
}

if (isset($status['success']) && $status['success'] === false) {
    $type = 'error';
    $apiMessages = $status['data']['messages'] ?? null;
    $message = $apiMessages
        ? Loc::GetMessage("ESHOP_LOGISTIC_VIEW_UPDATESTATUS_ERROR") . ': ' . (is_array($apiMessages) ? implode('; ', $apiMessages) : $apiMessages)
        : Loc::GetMessage("ESHOP_LOGISTIC_VIEW_UPDATESTATUS_ERROR");
} else {
    $result = $unloading->updateStatusById($status['data'], $ID);
    if (!$result) {
        $type = 'warning';
        $message = Loc::GetMessage("ESHOP_LOGISTIC_VIEW_UPDATESTATUS_NOT_FOUND");
    } else {
        $type = $result['type'];
        $message = $result['message'];
    }
}

$icons = ['success' => '&#10003;', 'error' => '&#10005;', 'warning' => '!', 'info' => 'i'];
$icon = $icons[$type] ?? $icons['info'];
$modifier = isset($icons[$type]) ? $type : 'info';

?>
<?= \CUtil::InitJSCore(['dialog_lib'], true) ?>
<div class="esl-dialog">
    <div class="esl-status-result esl-status-result--<?= $modifier ?>">
        <div class="esl-status-result__icon"><?= $icon ?></div>
        <div class="esl-status-result__text"><?= htmlspecialchars($message) ?></div>
    </div>
</div>
