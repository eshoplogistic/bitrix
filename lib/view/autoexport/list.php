<?php
/** Журнал автовыгрузки заказов в ТК (Agent\AutoExportHandler, таблица Internals\AutoExportTable):
 * текущее состояние каждого заказа, попавшего в автовыгрузку, причина ошибки, повтор.
 * История попыток - в журнале событий (AUTO_EXPORT), если включено логирование.
 * Страница: /bitrix/admin/eshoplogistic_delivery_autoexport.php (install/view), пункт меню
 * "Магазин" - admin/menu.php.
 */

use Bitrix\Main\Application;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Sale\Internals\OrderTable;
use Bitrix\Sale\Internals\StatusLangTable;
use Eshoplogistic\Delivery\Agent\AutoExportHandler;
use Eshoplogistic\Delivery\Api\Site;
use Eshoplogistic\Delivery\Config;
use Eshoplogistic\Delivery\Helpers\ShippingHelper;
use Eshoplogistic\Delivery\Internals\AutoExportTable;

require_once($_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/prolog_admin_before.php");

Loader::includeModule('sale');
Loader::includeModule('eshoplogistic.delivery');
Loc::loadMessages(__FILE__);

/** @global CMain $APPLICATION */
global $APPLICATION;
$saleRight = $APPLICATION->GetGroupRight('sale');
if ($saleRight < 'R') {
    $APPLICATION->AuthForm(Loc::getMessage('ACCESS_DENIED'));
}
$canEdit = $saleRight >= 'W';
$msg = static function ($code, $replace = null) {
    return (string)Loc::getMessage('ESHOP_LOGISTIC_AE_LIST_' . $code, $replace);
};

// Таблица появляется при установке/обновлении модуля; на всякий случай - без фатальной ошибки
AutoExportTable::createTableIfMissing();

$tableId = 'tbl_esl_auto_export';
$sorting = new CAdminSorting($tableId, 'UPDATED_AT', 'desc');
$lAdmin = new CAdminList($tableId, $sorting);

$states = array(
    AutoExportTable::STATE_QUEUED => $msg('STATE_QUEUED'),
    AutoExportTable::STATE_PROCESSING => $msg('STATE_PROCESSING'),
    AutoExportTable::STATE_CHECKING => $msg('STATE_CHECKING'),
    AutoExportTable::STATE_DONE => $msg('STATE_DONE'),
    AutoExportTable::STATE_ERROR => $msg('STATE_ERROR'),
    AutoExportTable::STATE_SKIPPED => $msg('STATE_SKIPPED'),
);

// Названия ТК: из кабинета eShopLogistic (кэш статуса авторизации), иначе код
$carriers = array();
$authStatus = (new Site())->getAuthStatus();
foreach (ShippingHelper::UNLOADING_CODES as $code) {
    $carriers[$code] = (string)($authStatus['settings'][$code]['name'] ?? $code);
}

// Фильтр
$filterFields = array('find_order_id', 'find_state', 'find_carrier', 'find_updated_from', 'find_updated_to');
$lAdmin->InitFilter($filterFields);
/** @var string $find_order_id @var string $find_state @var string $find_carrier
 *  @var string $find_updated_from @var string $find_updated_to */
$filter = array();
if ((int)$find_order_id > 0) {
    $filter['=ORDER_ID'] = (int)$find_order_id;
}
if (isset($states[$find_state])) {
    $filter['=STATE'] = $find_state;
}
if ((string)$find_carrier !== '') {
    $filter['=CARRIER'] = (string)$find_carrier;
}
if ((string)$find_updated_from !== '' && DateTime::isCorrect($find_updated_from)) {
    $filter['>=UPDATED_AT'] = new DateTime($find_updated_from);
}
if ((string)$find_updated_to !== '' && DateTime::isCorrect($find_updated_to)) {
    $to = new DateTime($find_updated_to);
    // Дата без времени - до конца дня
    if (!preg_match('/\d{1,2}:\d{2}/', $find_updated_to)) {
        $to->add('+1 day')->add('-1 second');
    }
    $filter['<=UPDATED_AT'] = $to;
}

// Групповые и строчные действия
if ($canEdit && ($ids = $lAdmin->GroupAction())) {
    if ($lAdmin->IsGroupActionToAll()) {
        $ids = array_column(AutoExportTable::getList(array('filter' => $filter, 'select' => array('ORDER_ID')))->fetchAll(), 'ORDER_ID');
    }
    $action = (string)$lAdmin->GetAction();
    foreach ($ids as $id) {
        $id = (int)$id;
        if ($id <= 0) {
            continue;
        }
        if ($action === 'retry') {
            $row = AutoExportTable::getByPrimary($id)->fetch();
            $state = (string)($row['STATE'] ?? '');
            // В очереди, выгружаемые и ждущие подтверждения ТК - уже в работе, повторять нечего
            if (in_array($state, array(AutoExportTable::STATE_QUEUED, AutoExportTable::STATE_PROCESSING, AutoExportTable::STATE_CHECKING), true)) {
                continue;
            }
            // Заказ удалён - выгружать нечего
            if (!OrderTable::getList(array('filter' => array('=ID' => $id), 'select' => array('ID')))->fetch()) {
                $lAdmin->AddGroupError($msg('RETRY_NO_ORDER', array('#ID#' => $id)), $id);
                continue;
            }
            if (!AutoExportHandler::enqueue($id, true)) {
                $lAdmin->AddGroupError($msg('RETRY_FAILED', array('#ID#' => $id)), $id);
            }
        } elseif ($action === 'delete') {
            if ((string)(AutoExportTable::getByPrimary($id)->fetch()['STATE'] ?? '') === AutoExportTable::STATE_PROCESSING) {
                $lAdmin->AddGroupError($msg('DELETE_PROCESSING', array('#ID#' => $id)), $id);
                continue;
            }
            AutoExportTable::delete($id);
        }
    }
}

$lAdmin->AddHeaders(array(
    array('id' => 'ORDER_ID', 'content' => $msg('COL_ORDER'), 'sort' => 'ORDER_ID', 'default' => true),
    array('id' => 'STATE', 'content' => $msg('COL_STATE'), 'sort' => 'STATE', 'default' => true),
    array('id' => 'CARRIER', 'content' => $msg('COL_CARRIER'), 'sort' => 'CARRIER', 'default' => true),
    array('id' => 'ERROR', 'content' => $msg('COL_ERROR'), 'default' => true),
    array('id' => 'ORDER_STATUS', 'content' => $msg('COL_ORDER_STATUS'), 'default' => true),
    array('id' => 'TK_NUMBER', 'content' => $msg('COL_TK_NUMBER'), 'default' => true),
    array('id' => 'ATTEMPTS', 'content' => $msg('COL_ATTEMPTS'), 'sort' => 'ATTEMPTS', 'default' => false),
    array('id' => 'NEXT_TRY_AT', 'content' => $msg('COL_NEXT_TRY'), 'sort' => 'NEXT_TRY_AT', 'default' => true),
    array('id' => 'UPDATED_AT', 'content' => $msg('COL_UPDATED'), 'sort' => 'UPDATED_AT', 'default' => true),
));

$by = strtoupper((string)$sorting->getField());
$order = strtolower((string)$sorting->getOrder()) === 'asc' ? 'ASC' : 'DESC';
if (!in_array($by, array('ORDER_ID', 'STATE', 'CARRIER', 'ATTEMPTS', 'NEXT_TRY_AT', 'UPDATED_AT'), true)) {
    $by = 'UPDATED_AT';
}

$result = new CAdminResult(AutoExportTable::getList(array(
    'filter' => $filter,
    'order' => array($by => $order, 'ORDER_ID' => 'DESC'),
)), $tableId);
$result->NavStart();
$lAdmin->NavText($result->GetNavPrint($msg('NAV_TITLE')));

$rows = array();
while ($row = $result->Fetch()) {
    $rows[(int)$row['ORDER_ID']] = $row;
}

// Данные заказов страницы - одним запросом: номер, статус, сохранённый ответ ТК
$orders = array();
$tkNumbers = array();
$statusNames = array();
if ($rows) {
    $orderRes = OrderTable::getList(array(
        'filter' => array('@ID' => array_keys($rows)),
        'select' => array('ID', 'ACCOUNT_NUMBER', 'STATUS_ID'),
    ));
    while ($item = $orderRes->fetch()) {
        $orders[(int)$item['ID']] = $item;
    }
    $statusRes = StatusLangTable::getList(array(
        'filter' => array('=LID' => LANGUAGE_ID),
        'select' => array('STATUS_ID', 'NAME'),
    ));
    while ($item = $statusRes->fetch()) {
        $statusNames[$item['STATUS_ID']] = $item['NAME'];
    }
    $connection = Application::getConnection();
    $propRes = $connection->query(
        "SELECT ORDER_ID, VALUE FROM b_sale_order_props_value WHERE CODE = 'ESHOPLOGISTIC_SHIPPING_METHODS'"
        . ' AND ORDER_ID IN (' . implode(',', array_map('intval', array_keys($rows))) . ')'
    );
    while ($item = $propRes->fetch()) {
        $value = json_decode((string)$item['VALUE'], true);
        $answer = is_array($value) ? ($value['answer'] ?? array()) : array();
        $number = (string)($answer['state']['number'] ?? $answer['order']['number'] ?? $answer['order']['id'] ?? '');
        if ($number !== '') {
            $tkNumbers[(int)$item['ORDER_ID']] = $number;
        }
    }
}

$stateClass = array(
    AutoExportTable::STATE_CHECKING => 'esl-ae-state--checking',
    AutoExportTable::STATE_DONE => 'esl-ae-state--done',
    AutoExportTable::STATE_ERROR => 'esl-ae-state--error',
    AutoExportTable::STATE_SKIPPED => 'esl-ae-state--skipped',
);
foreach ($rows as $orderId => $row) {
    $listRow = $lAdmin->AddRow($orderId, $row);
    $orderData = $orders[$orderId] ?? null;
    $orderUrl = 'sale_order_view.php?ID=' . $orderId . '&lang=' . LANGUAGE_ID;

    $listRow->AddViewField('ORDER_ID', $orderData
        ? '<a href="' . htmlspecialcharsbx($orderUrl) . '">' . htmlspecialcharsbx($msg('ORDER_NUMBER', array('#NUMBER#' => $orderData['ACCOUNT_NUMBER']))) . '</a>'
        : htmlspecialcharsbx($msg('ORDER_DELETED', array('#ID#' => $orderId))));
    $listRow->AddViewField('STATE', '<span class="esl-ae-state ' . ($stateClass[$row['STATE']] ?? '') . '">'
        . htmlspecialcharsbx($states[$row['STATE']] ?? $row['STATE']) . '</span>');
    $carrier = (string)$row['CARRIER'];
    $listRow->AddViewField('CARRIER', htmlspecialcharsbx($carrier === '' ? '' : ($carriers[$carrier] ?? $carrier)));
    $listRow->AddViewField('ERROR', nl2br(htmlspecialcharsbx((string)$row['ERROR'])));
    $statusId = (string)($orderData['STATUS_ID'] ?? '');
    $listRow->AddViewField('ORDER_STATUS', htmlspecialcharsbx($statusId === '' ? '' : (($statusNames[$statusId] ?? $statusId) . ' [' . $statusId . ']')));
    $listRow->AddViewField('TK_NUMBER', htmlspecialcharsbx($tkNumbers[$orderId] ?? ''));
    $listRow->AddViewField('NEXT_TRY_AT', in_array($row['STATE'], array(AutoExportTable::STATE_QUEUED, AutoExportTable::STATE_CHECKING), true) && $row['NEXT_TRY_AT'] instanceof DateTime
        ? htmlspecialcharsbx($row['NEXT_TRY_AT']->toString()) : '');
    $listRow->AddViewField('UPDATED_AT', $row['UPDATED_AT'] instanceof DateTime ? htmlspecialcharsbx($row['UPDATED_AT']->toString()) : '');

    $actions = array();
    if ($orderData) {
        $actions[] = array('ICON' => 'view', 'DEFAULT' => true, 'TEXT' => $msg('ACTION_OPEN'), 'ACTION' => $lAdmin->ActionRedirect($orderUrl));
    }
    if ($canEdit && $orderData && !in_array($row['STATE'], array(AutoExportTable::STATE_QUEUED, AutoExportTable::STATE_PROCESSING, AutoExportTable::STATE_CHECKING), true)) {
        $actions[] = array('ICON' => 'move', 'TEXT' => $msg('ACTION_RETRY'), 'ACTION' => $lAdmin->ActionDoGroup($orderId, 'retry'));
    }
    if ($canEdit && $row['STATE'] !== AutoExportTable::STATE_PROCESSING) {
        $actions[] = array('ICON' => 'delete', 'TEXT' => $msg('ACTION_DELETE'),
            'ACTION' => "if(confirm('" . CUtil::JSEscape($msg('ACTION_DELETE_CONFIRM')) . "')) " . $lAdmin->ActionDoGroup($orderId, 'delete'));
    }
    $listRow->AddActions($actions);
}

$lAdmin->AddFooter(array(
    array('counter' => true, 'title' => $msg('FOOTER_SELECTED'), 'value' => '0'),
));
if ($canEdit) {
    $lAdmin->AddGroupActionTable(array(
        'retry' => $msg('ACTION_RETRY'),
        'delete' => $msg('ACTION_DELETE'),
    ));
}
$lAdmin->AddAdminContextMenu(array(
    array(
        'TEXT' => $msg('SETTINGS'),
        'LINK' => 'settings.php?mid=' . urlencode(Config::MODULE_ID) . '&lang=' . LANGUAGE_ID . '&tabControl_active_tab=unloading',
        'ICON' => 'btn_settings',
    ),
), false, true);

$lAdmin->CheckListMode();

$APPLICATION->SetTitle($msg('TITLE'));
require($_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/prolog_admin_after.php");
?>
<style>
    .esl-ae-state { white-space: nowrap; }
    .esl-ae-state--done { color: #2e7d32; }
    .esl-ae-state--checking { color: #b26a00; }
    .esl-ae-state--error { color: #c62828; font-weight: bold; }
    .esl-ae-state--skipped { color: #757575; }
</style>
<?php
if (!AutoExportHandler::isEnabled()) {
    CAdminMessage::ShowMessage(array('TYPE' => 'OK', 'MESSAGE' => $msg('DISABLED'), 'DETAILS' => $msg('DISABLED_DETAILS'), 'HTML' => true));
}

$filterForm = new CAdminFilter($tableId . '_filter', array(
    $msg('COL_STATE'),
    $msg('COL_CARRIER'),
    $msg('COL_UPDATED'),
));
?>
<form name="find_form" method="get" action="<?= htmlspecialcharsbx($APPLICATION->GetCurPage()) ?>">
    <?php $filterForm->Begin(); ?>
    <tr>
        <td><?= htmlspecialcharsbx($msg('COL_ORDER_ID')) ?>:</td>
        <td><input type="text" name="find_order_id" size="10" value="<?= htmlspecialcharsbx((string)$find_order_id) ?>"></td>
    </tr>
    <tr>
        <td><?= htmlspecialcharsbx($msg('COL_STATE')) ?>:</td>
        <td>
            <select name="find_state">
                <option value=""><?= htmlspecialcharsbx($msg('FILTER_ANY')) ?></option>
                <?php foreach ($states as $code => $name): ?>
                    <option value="<?= htmlspecialcharsbx($code) ?>"<?= $find_state === $code ? ' selected' : '' ?>><?= htmlspecialcharsbx($name) ?></option>
                <?php endforeach; ?>
            </select>
        </td>
    </tr>
    <tr>
        <td><?= htmlspecialcharsbx($msg('COL_CARRIER')) ?>:</td>
        <td>
            <select name="find_carrier">
                <option value=""><?= htmlspecialcharsbx($msg('FILTER_ANY')) ?></option>
                <?php foreach ($carriers as $code => $name): ?>
                    <option value="<?= htmlspecialcharsbx($code) ?>"<?= $find_carrier === $code ? ' selected' : '' ?>><?= htmlspecialcharsbx($name) ?></option>
                <?php endforeach; ?>
            </select>
        </td>
    </tr>
    <tr>
        <td><?= htmlspecialcharsbx($msg('COL_UPDATED')) ?>:</td>
        <td><?= CalendarPeriod('find_updated_from', htmlspecialcharsbx((string)$find_updated_from), 'find_updated_to', htmlspecialcharsbx((string)$find_updated_to), 'find_form', 'Y') ?></td>
    </tr>
    <?php
    $filterForm->Buttons(array('table_id' => $tableId, 'url' => $APPLICATION->GetCurPage(), 'form' => 'find_form'));
    $filterForm->End();
    ?>
</form>
<?php
$lAdmin->DisplayList();

echo BeginNote();
echo $msg('NOTE', array('#DAYS#' => AutoExportHandler::RETENTION_DAYS));
echo EndNote();

require($_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/epilog_admin.php");
