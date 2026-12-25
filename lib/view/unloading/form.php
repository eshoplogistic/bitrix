<?php

use Bitrix\Main,
    Bitrix\Sale,
    Bitrix\Main\Loader,
    Eshoplogistic\Delivery\Event\Unloading,
    Eshoplogistic\Delivery\Helpers\Table,
    Eshoplogistic\Delivery\Config;
use Bitrix\Main\Config\Option;
use Eshoplogistic\Delivery\Helpers\ExportDataBuilder;

require_once($_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/prolog_admin_before.php");

Loader::includeModule("sale");
Loader::includeModule("eshoplogistic.delivery");
IncludeModuleLangFile(__FILE__);

// Ключ динамического поля кодируется как "name||type" либо "name||type||Подпись" (см.
// exportfileds.php). Общая подпись ADDFIELDS_<name> одна на все ТК, а у МС одно и то же
// имя поля подписывается по-разному в разных службах (например "type" - то "Тип
// получателя", то "Тип заказа", то "Тип отправителя") - необязательный 3-й сегмент
// переопределяет подпись для конкретной ТК, когда общей недостаточно.
function eslFieldLabel(array $explodeKey, string $name): string
{
    return $explodeKey[2] ?? GetMessage("ADDFIELDS_" . $name);
}

// Группы динамических полей, относящиеся к отправителю: рендерятся на вкладке
// «Данные отправителя», остальные - на вкладке «Данные получателя».
function eslIsSenderGroup(string $group): bool
{
    return in_array(ExportDataBuilder::groupSection($group), ['sender', 'location_from'], true);
}

// Строка-заголовок карточки: в install/js/admin.js (eslUnloadingBuildCards) из неё
// и следующих за ней строк собирается карточка в стиле страницы настроек.
function eslCardHeading(string $title): string
{
    return '<tr class="esl-card-heading"><td colspan="2">' . htmlspecialcharsbx($title) . '</td></tr>';
}

// Выводит динамические поля выгрузки текущей ТК (lib/helpers/exportfileds.php) из групп,
// для которых $filter вернул true. Группы-разделители hr/hr2/hr3 не выводятся: их роль
// теперь выполняют карточки.
function eslRenderDynamicGroups(array $fieldDelivery, callable $filter): void
{
    foreach ($fieldDelivery as $nameArr => $arr) {
        $nameArr = (string)$nameArr;
        if (in_array($nameArr, ['hr', 'hr2', 'hr3'], true) || !is_array($arr) || !$filter($nameArr)) {
            continue;
        }
        foreach ($arr as $key => $value) {
            eslRenderDynamicField($nameArr, (string)$key, $value);
        }
    }
}

function eslRenderDynamicField(string $nameArr, string $key, $value): void
{
    $explodeKey = explode('||', $key);
    $name = $explodeKey[0];
    $type = $explodeKey[1] ?? '';
    $label = eslFieldLabel($explodeKey, $name);
    $inputName = htmlspecialcharsbx($nameArr) . '[' . htmlspecialcharsbx($name) . ']';
    $fieldValue = is_array($value) ? '' : htmlspecialcharsbx((string)$value);

    switch ($type) {
        case 'hidden':
            echo '<tr hidden><td colspan="2"><input type="hidden" name="' . $inputName . '" value="' . $fieldValue . '"></td></tr>';
            break;
        case 'readonly':
            echo '<tr><td>' . $label . '</td><td><div class="esl-readonly-value">' . $fieldValue . '</div></td></tr>';
            break;
        case 'text':
        case 'date':
        case 'time':
            echo '<tr><td>' . $label . '</td><td><input type="' . $type . '" name="' . $inputName . '" value="' . $fieldValue . '"></td></tr>';
            break;
        case 'textarea':
            echo '<tr><td>' . $label . '</td><td><textarea class="typearea" name="' . $inputName . '" cols="45" rows="3">' . $fieldValue . '</textarea></td></tr>';
            break;
        case 'checkbox':
            // Значение - готовый атрибут ("checked" или пустая строка) из exportfileds.php.
            echo '<tr><td>' . $label . '</td><td><label class="esl-toggle">'
                . '<input type="checkbox" name="' . $inputName . '" ' . ($value === 'checked' ? 'checked' : '') . '>'
                . '<span class="esl-toggle__track"></span></label></td></tr>';
            break;
        case 'select':
            echo '<tr><td>' . $label . '</td><td><select name="' . $inputName . '">';
            foreach ((array)$value as $k => $v) {
                echo '<option value="' . htmlspecialcharsbx((string)$k) . '">' . htmlspecialcharsbx((string)$v) . '</option>';
            }
            echo '</select></td></tr>';
            break;
    }
}

global $USER;
$moduleRight = $APPLICATION->GetGroupRight(Config::MODULE_ID);
$saleRight   = $APPLICATION->GetGroupRight("sale");
if ($moduleRight < "R" || $saleRight < "R") {
    $APPLICATION->AuthForm(GetMessage("ACCESS_DENIED"));
}

$aTabs = [
    [
        "DIV" => "edit1",
        "TAB" => GetMessage("FORM_SECTION_1"),
        "ICON" => "main_user_edit",
        "TITLE" => GetMessage("FORM_SECTION_1"),
    ],
    [
        "DIV" => "edit2",
        "TAB" => GetMessage("FORM_SECTION_2"),
        "ICON" => "main_user_edit",
        "TITLE" => GetMessage("FORM_SECTION_2"),
    ],
    [
        "DIV" => "edit4",
        "TAB" => GetMessage("FORM_SECTION_4"),
        "ICON" => "main_user_edit",
        "TITLE" => GetMessage("FORM_SECTION_4"),
    ],
    [
        "DIV" => "edit3",
        "TAB" => GetMessage("FORM_SECTION_3"),
        "ICON" => "main_user_edit",
        "TITLE" => GetMessage("FORM_SECTION_3"),
    ],
];
$tabControl = new CAdminTabControl("tabControl", $aTabs);
$ID = (int)($_REQUEST['elementId'] ?? 0);
if ($ID <= 0) {
    $APPLICATION->AuthForm(GetMessage("ACCESS_DENIED"));
}
$message = null;
$bVarsFromForm = false;

// Все значения по умолчанию (из заказа и настроек модуля) считает Helpers\ExportDataBuilder -
// тот же класс собирает данные для автовыгрузки, поэтому форма и автовыгрузка не расходятся.
// Меняете поля формы ниже - поменяйте и ExportDataBuilder::toFormFields().
$builder = ExportDataBuilder::create($ID);
if (!$builder) {
    if (!Sale\Order::load($ID)) {
        $APPLICATION->AuthForm(GetMessage("ACCESS_DENIED"));
    }
    // Доставка заказа не от eShopLogistic
    return false;
}

$order = $builder->getOrder();
$orderData = $builder->getOrderData();
$orderItems = $builder->getOrderItems();
$propertyCodeValue = $builder->getProperties();
$typeMethod = $builder->getTypeMethod();
$regionTo = $builder->getRegionTo();
$cityTo = $builder->getCityTo();
$cityFiasTo = $builder->getCityFiasTo();
$parsedAddress = $builder->getParsedAddress();
$addressShipping = $builder->getAddressShipping();
$senderDefaults = $builder->getSenderDefaults();
$profileSenderCity = $builder->getProfileSenderCity();
$fieldDelivery = $builder->getFieldDelivery();
$additionalFields = $builder->getAdditionalFields();
$fulfillment = $builder->getFulfillment();
$paymentTypeDefault = $builder->getDefaultPaymentType();
$pickupDefault = $builder->getDefaultPickUp();

$additionalFieldsRu = GetMessage("ADDITIONAL_FIELDS");

$APPLICATION->SetTitle(($ID > 0 ? GetMessage("UNLOADING_TITLE_EDIT") . $ID : ''));

$unloading = new Unloading();
$eslTable = new Table();

\CUtil::InitJSCore(['unloading_lib']);


require($_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/prolog_admin_after.php");

?>
<?php
// если есть сообщения об ошибках или об успешном сохранении - выведем их.
if ($_GET['UNLOADING_SAVED']) {
    CAdminMessage::ShowMessage(["MESSAGE" => GetMessage("UNLOADING_SAVED"), "TYPE" => "OK"]);
}
?>

<form method="POST" id="eslUnloadngForm" action="<?php
echo htmlspecialcharsbx($APPLICATION->GetCurPage()) ?>?elementId=<?php
echo (int)$ID ?>"
      ENCTYPE="multipart/form-data"
      name="unloading_form"
      novalidate>
    <div class="error-msg"></div>

    <?php
    echo bitrix_sessid_post(); ?>
    <?php
    $tabControl->Begin(); ?>
    <?php
    $tabControl->BeginNextTab(); ?>
    <?php
    // Вкладка разбита на карточки, как страница настроек модуля: строка-заголовок
    // tr.esl-card-heading открывает карточку, все строки до следующего заголовка
    // попадают в неё (собирает eslUnloadingBuildCards() в install/js/admin.js).
    // Карточка, в которой не осталось видимых полей, скрывается целиком.
    echo eslCardHeading(GetMessage('CARD_DELIVERY'));
    if ($fulfillment): ?>
        <tr>
            <td><?php
                echo GetMessage("FULFILLMENT") ?></td>
            <td>
                <label class="esl-toggle">
                    <input type="checkbox" name="fulfillment" value="">
                    <span class="esl-toggle__track"></span>
                </label>
            </td>
        </tr>
    <?php
    endif; ?>
    <tr>
        <td><?php
            echo GetMessage("TYPE_DELIVERY") ?></td>
        <td>
            <select name="delivery_type">
                <option value="door" <?php
                echo ($typeMethod['type'] === 'door') ? 'selected' : '' ?>>
                    <?php
                    echo GetMessage("COURIER") ?>
                </option>
                <option value="terminal" <?php
                echo ($typeMethod['type'] === 'terminal') ? 'selected' : '' ?>>
                    <?php
                    echo GetMessage("PICKUP_POINT") ?>
                </option>
            </select>
        </td>
    </tr>
    <tr>
        <td><?php
            echo GetMessage("TERMINAL_CODE") ?></td>
        <td><input type="text" name="terminal-code" value="<?= htmlspecialcharsbx((string)($addressShipping['terminal_code'] ?? '')) ?>"></td>
    </tr>
    <tr class="esl-unl-field--wide">
        <td><?php
            echo GetMessage("TERMINAL_ADDRESS") ?></td>
        <td><input type="text" name="terminal-address" value="<?= htmlspecialcharsbx((string)($addressShipping['terminal_address'] ?? '')) ?>"></td>
    </tr>

    <?php echo eslCardHeading(GetMessage('CARD_RECEIVER_ADDRESS')); ?>
    <tr>
        <td><?php
            echo GetMessage("RECEIVER_REGION") ?></td>
        <td><input type="text" name="receiver-region"
                   value="<?= htmlspecialcharsbx($regionTo) ?>">
        </td>
    </tr>
    <tr>
        <td><?php
            echo GetMessage("RECEIVER_CITY") ?></td>
        <td><input type="text" name="receiver-city" value="<?= htmlspecialcharsbx($cityTo) ?>"></td>
    </tr>
    <tr>
        <td><?php
            echo GetMessage("RECEIVER_STREET") ?></td>
        <td><input type="text" name="receiver-street" value="<?= htmlspecialcharsbx((string)($parsedAddress['street'] !== '' ? $parsedAddress['street'] : ($propertyCodeValue['ADDRESS'] ?? ''))) ?>"></td>
    </tr>
    <tr>
        <td><?php
            echo GetMessage("RECEIVER_HOUSE") ?></td>
        <td><input type="text" name="receiver-house" value="<?= htmlspecialcharsbx((string)$parsedAddress['building']) ?>"></td>
    </tr>
    <tr>
        <td><?php
            echo GetMessage("RECEIVER_ROOM") ?></td>
        <td><input type="text" name="receiver-room" value="<?= htmlspecialcharsbx((string)$parsedAddress['room']) ?>"></td>
    </tr>
    <tr>
        <td><?= GetMessage('RECEIVER_DISTRICT') ?></td>
        <td><input type="text" name="receiver-district"></td>
    </tr>
    <tr>
        <td><?= GetMessage('RECEIVER_CITY_FIAS') ?></td>
        <td><input type="text" name="delivery-location_to-city_fias" value="<?= htmlspecialcharsbx($cityFiasTo) ?>"></td>
    </tr>
    <?php
    // Динамические поля адреса доставки (например индекс у Почты России).
    eslRenderDynamicGroups($fieldDelivery, static function (string $group): bool {
        return strpos($group, 'delivery[location_to') === 0;
    }); ?>

    <?php echo eslCardHeading(GetMessage('CARD_RECEIVER')); ?>
    <tr>
        <td><?php
            echo GetMessage("RECEIVER_NAME") ?></td>
        <td><input type="text" name="receiver-name" value="<?= htmlspecialcharsbx((string)($propertyCodeValue['FIO'] ?? '')) ?>"></td>
    </tr>
    <tr>
        <td><?php
            echo GetMessage("RECEIVER_PHONE") ?></td>
        <td><input type="text" name="receiver-phone" value="<?= htmlspecialcharsbx((string)($propertyCodeValue['PHONE'] ?? '')) ?>"></td>
    </tr>
    <?php // DPD - e-mail в своих полях ТК; Почта России - без e-mail получателя (как в МойСклад). ?>
    <?php if ($builder->showReceiverEmail()): ?>
    <tr>
        <td><?= GetMessage('RECEIVER_EMAIL') ?></td>
        <td><input type="email" name="receiver-email" value="<?= htmlspecialcharsbx((string)($propertyCodeValue['EMAIL'] ?? '')) ?>"></td>
    </tr>
    <?php endif; ?>
    <?php
    // Динамические поля получателя (тип, фамилия, документы, реквизиты и т.п.).
    eslRenderDynamicGroups($fieldDelivery, static function (string $group): bool {
        return $group === 'receiver' || strpos($group, 'receiver[') === 0;
    }); ?>

    <?php echo eslCardHeading(GetMessage('CARD_ORDER')); ?>
    <tr>
        <td><?php
            echo GetMessage("PAYMENT_TYPE") ?></td>
        <td>
            <select name="payment_type">
                <option value="already_paid" <?= ($paymentTypeDefault === 'already_paid') ? 'selected' : '' ?>><?php
                    echo GetMessage("ALREADY_PAID") ?></option>
                <option value="cash_on_receipt" <?= ($paymentTypeDefault === 'cash_on_receipt') ? 'selected' : '' ?>><?php
                    echo GetMessage("CASH_RECEIPT") ?></option>
            </select>
        </td>
    </tr>
    <tr>
        <td><?= GetMessage('CARRIER_ORDER_ID') ?></td>
        <td><input type="text" name="sender-custom-order-id" value="<?= htmlspecialcharsbx((string)$order->getField('ACCOUNT_NUMBER')) ?>"></td>
    </tr>
    <tr>
        <td><?php
            echo GetMessage("UNLOAD_PRICE") ?></td>
        <td><input type="text" name="esl-unload-price" readonly="readonly" value="<?php
            echo htmlspecialcharsbx((string)$orderData['PRICE_DELIVERY']) ?>"></td>
    </tr>
    <?php
    // Комментарий есть не у всех ТК - см. ExportDataBuilder::showOrderComment().
    if ($builder->showOrderComment()): ?>
    <tr>
        <td><?php
            echo GetMessage("COMMENT") ?></td>
        <td><textarea class="typearea" name="comment" cols="45" rows="4" wrap="VIRTUAL"><?= htmlspecialcharsbx($builder->getDefaultComment()) ?></textarea></td>
    </tr>
    <?php endif; ?>

    <?php
    // Остальные динамические поля выгрузки текущей ТК (lib/helpers/exportfileds.php):
    // тариф, параметры доставки, заказа и т.п. Группы отправителя ("sender"/"sender[...]"/
    // "delivery[location_from]...") рендерятся на вкладке «Данные отправителя», а
    // "order[combine_places]" - на вкладке «Грузовые места», под таблицей мест.
    echo eslCardHeading(GetMessage('CARD_DELIVERY_PARAMS'));
    eslRenderDynamicGroups($fieldDelivery, static function (string $group): bool {
        return !eslIsSenderGroup($group)
            && $group !== 'order[combine_places]'
            && $group !== 'receiver' && strpos($group, 'receiver[') !== 0
            && strpos($group, 'delivery[location_to') !== 0;
    }); ?>

    <?php
    $tabControl->BeginNextTab(); ?>
    <?php
    // Способ отгрузки есть не у всех ТК - см. ExportDataBuilder::showPickupSelect().
    echo eslCardHeading(GetMessage('CARD_SHIPMENT'));
    if ($builder->showPickupSelect()): ?>
    <tr>
        <td><?php
            echo GetMessage("DELIVERY_METHOD_TERMINAL") ?></td>
        <td>
            <select name="pick_up">
                <?php if (in_array('0', $builder->getPickUpOptions(), true)): ?>
                <option value="0" <?= ($pickupDefault === '0') ? 'selected' : '' ?>><?php
                    echo GetMessage("BRING_OURSELVES") ?></option>
                <?php endif; ?>
                <option value="1" <?= ($pickupDefault === '1') ? 'selected' : '' ?>><?php
                    echo GetMessage("TRANSPORT_COMPANY_PICK") ?></option>
            </select>
        </td>
    </tr>
    <tr>
        <td><?php
            echo GetMessage("SENDER_TERMINAL") ?></td>
        <td><input type="text" name="sender-terminal"
                   value="<?php
                   echo htmlspecialcharsbx($senderDefaults['terminal']) ?>"></td>
    </tr>
    <?php endif; ?>
    <?php if ($typeMethod['name'] === 'yandex' || $typeMethod['name'] === 'fivepost'): ?>
    <tr>
        <td><?php
            echo GetMessage($typeMethod['name'] === 'fivepost' ? 'FIVEPOST_WAREHOUSE' : 'PLATFORM_ID') ?></td>
        <td><input type="text" name="platform_id"
                   value="<?php
                   echo htmlspecialcharsbx((string)Option::get(Config::MODULE_ID, 'platform_id-' . $typeMethod['name'])) ?>"></td>
    </tr>
    <?php endif; ?>
    <?php
    // Дата/время забора груза и прочие параметры отгрузки (группы "delivery[location_from]...").
    eslRenderDynamicGroups($fieldDelivery, static function (string $group): bool {
        return strpos($group, 'delivery[location_from') === 0;
    }); ?>

    <?php
    echo eslCardHeading(GetMessage('CARD_SENDER_CONTACTS'));
    // Деловые линии: имя и телефон отправителя - контактное лицо контрагента
    // (поля sender[counteragent][contact|phone] ниже), отдельные поля не нужны.
    if ($typeMethod['name'] !== 'delline'):
        // Яндекс: имя и телефон отправителя скрыты, но отправляются из настроек (как в МойСклад).
        $senderContactRowAttr = $typeMethod['name'] === 'yandex' ? ' style="display:none"' : ''; ?>
    <tr<?= $senderContactRowAttr ?>>
        <td><?php
            echo GetMessage("SENDER_NAME") ?></td>
        <td><input type="text" name="sender-name"
                   value="<?php
                   echo htmlspecialcharsbx(Option::get(Config::MODULE_ID, 'sender-name')) ?>"></td>
    </tr>
    <tr<?= $senderContactRowAttr ?>>
        <td><?php
            echo GetMessage("SENDER_PHONE") ?></td>
        <td><input type="text" name="sender-phone"
                   value="<?php
                   echo htmlspecialcharsbx(Option::get(Config::MODULE_ID, 'sender-phone')) ?>"></td>
    </tr>
    <?php endif; ?>
    <tr>
        <td><?php
            echo GetMessage("SENDER_EMAIL") ?></td>
        <td><input type="text" name="sender-email"
                   value="<?php
                   echo htmlspecialcharsbx(Option::get(Config::MODULE_ID, 'sender-email')) ?>"></td>
    </tr>

    <?php echo eslCardHeading(GetMessage('CARD_SENDER_ADDRESS')); ?>
    <tr>
        <td><?php
            echo GetMessage("SENDER_REGION") ?></td>
        <td><input type="text" name="sender-region"
                   value="<?php
                   echo htmlspecialcharsbx($senderDefaults['region']) ?>"></td>
    </tr>
    <tr>
        <td><?php
            echo GetMessage("SENDER_CITY") ?></td>
        <td><input type="text" name="sender-city" value="<?php
            echo htmlspecialcharsbx($senderDefaults['city']) ?>">
            <?php if ($profileSenderCity): ?>
                <div class="esl-field-note"><?php
                    echo GetMessage("SENDER_CITY_FROM_PROFILE") ?></div>
            <?php endif; ?>
        </td>
    </tr>
    <tr>
        <td><?php
            echo GetMessage("SENDER_STREET") ?></td>
        <td><input type="text" name="sender-street"
                   value="<?php
                   echo htmlspecialcharsbx($senderDefaults['street']) ?>"></td>
    </tr>
    <tr>
        <td><?php
            echo GetMessage("SENDER_HOUSE") ?></td>
        <td><input type="text" name="sender-house" value="<?php
            echo htmlspecialcharsbx($senderDefaults['house']) ?>">
        </td>
    </tr>
    <tr>
        <td><?php
            echo GetMessage("SENDER_ROOM") ?></td>
        <td><input type="text" name="sender-room" value="<?php
            echo htmlspecialcharsbx($senderDefaults['room']) ?>">
        </td>
    </tr>

    <?php
    // Динамические поля отправителя: группы "sender"/"sender[...]" (реквизиты, документ,
    // контрагент и т.п.).
    echo eslCardHeading(GetMessage('CARD_SENDER_PARAMS'));
    eslRenderDynamicGroups($fieldDelivery, static function (string $group): bool {
        return eslIsSenderGroup($group) && strpos($group, 'delivery[location_from') !== 0;
    }); ?>

    <?php
    $tabControl->BeginNextTab(); ?>
    <?php
    if (isset($additionalFields['data']) && $additionalFields['data']): ?>
        <tr>
            <td colspan="2" class="esl-services-td">
                <div class="esl-services-container">
                    <?php
                    foreach ($additionalFields['data'] as $key => $value): ?>
                        <section class="esl-services-group">
                            <p class="titleBox"><?php
                                // Название группы/поля и код поля приходят из ответа внешнего API
                                // (Additional::sendExport()) - экранируем как непроверенные данные,
                                // как и на соседней странице настроек (settings/additionalservices.php).
                                echo htmlspecialcharsbx(($additionalFieldsRu[$key]) ?? $key) ?></p>
                            <div class="esl-services-grid">
                                <?php
                                foreach ($value as $k => $v):
                                    if (!isset($v['name'])) {
                                        continue;
                                    }
                                    // Значение по умолчанию берётся из настроек ТК (options.php,
                                    // кнопка "Настройка дополнительных услуг"), чтобы не отмечать
                                    // одни и те же услуги вручную в каждом заказе.
                                    $addFieldDefault = $builder->getAdditionalServiceDefault($k);
                                    ?>
                                    <div class="form-field_add">
                                        <label class="label" for="esl-field-<?php echo htmlspecialcharsbx($k) ?>"><?php
                                            echo htmlspecialcharsbx($v['name']) ?></label>
                                        <?php
                                        if ($v['type'] === 'integer'): ?>
                                            <input class="form-value_add form-value_number"
                                                   id="esl-field-<?php echo htmlspecialcharsbx($k) ?>"
                                                   name="complement[<?php echo htmlspecialcharsbx($k) ?>]"
                                                   type="number"
                                                   value="<?= htmlspecialcharsbx((string)($addFieldDefault !== '' ? $addFieldDefault : 0)) ?>"
                                                   max="<?php echo htmlspecialcharsbx((string)($v['max_value'] ?? '')) ?>">
                                        <?php
                                        else: ?>
                                            <label class="esl-toggle" for="esl-field-<?php echo htmlspecialcharsbx($k) ?>">
                                                <input class="form-value_add form-value_check"
                                                       id="esl-field-<?php echo htmlspecialcharsbx($k) ?>"
                                                       name="complement[<?php echo htmlspecialcharsbx($k) ?>]"
                                                       type="checkbox" <?= ($addFieldDefault === 'Y') ? 'checked' : '' ?>>
                                                <span class="esl-toggle__track"></span>
                                            </label>
                                        <?php
                                        endif; ?>
                                    </div>
                                <?php
                                endforeach; ?>
                            </div>
                        </section>
                    <?php
                    endforeach; ?>
                </div>
            </td>
        </tr>
    <?php
    else: ?>
        <tr>
            <td colspan="2" class="esl-services-td">
                <div class="esl-services-empty"><?php
                    echo GetMessage("ERROR_SERVICES") ?></div>
            </td>
        </tr>
    <?php
    endif; ?>

    <?php
    $tabControl->BeginNextTab(); ?>
    <?php echo eslCardHeading(GetMessage('FORM_SECTION_3')); ?>
    <tr>
        <td colspan="2">
            <?php
            $eslTable->prepare_items($orderItems);
            $eslTable->display();
            ?>
        </td>
    </tr>

    <?php
    // "Объединить все грузовые места в одно" - под таблицей мест, а не среди полей получателя
    // (как в МС/WP: unloading.html.php / unloading-form.php, секция с таблицей мест).
    // Тело вкладки - table.edit-table, поэтому свой блок тоже оборачиваем в <tr><td colspan="2">,
    // иначе браузер выносит "голый" <div> из <tbody> и рвёт границы вкладок (foster parenting).
    if (isset($fieldDelivery['order[combine_places]'])):
        echo eslCardHeading(GetMessage('COMBINE_PLACES_TITLE')); ?>
        <tr>
            <td colspan="2">
                <div class="esl-combine-places">
                    <?php foreach ($fieldDelivery['order[combine_places]'] as $key => $value):
                        $explodeKey = explode('||', $key);
                        $name = $explodeKey[0];
                        $type = $explodeKey[1];
                        $fieldId = 'esl-combine-places-' . htmlspecialcharsbx($name);
                        ?>
                        <div class="esl-combine-places__field<?= $type === 'checkbox' ? ' esl-combine-places__field--checkbox' : '' ?>">
                            <label class="esl-combine-places__label" for="<?= $fieldId ?>"><?php
                                echo eslFieldLabel($explodeKey, $name) ?></label>
                            <?php if ($type === 'checkbox'): ?>
                                <label class="esl-toggle">
                                    <input id="<?= $fieldId ?>" type="checkbox" name="order[combine_places][<?= htmlspecialcharsbx($name) ?>]" <?php echo $value ?>>
                                    <span class="esl-toggle__track"></span>
                                </label>
                            <?php else: ?>
                                <input id="<?= $fieldId ?>" type="text" name="order[combine_places][<?= htmlspecialcharsbx($name) ?>]" value="<?= htmlspecialcharsbx((string)$value) ?>">
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </td>
        </tr>
    <?php endif; ?>

    <?php
    $tabControl->Buttons(
        [
            "disabled" => ($saleRight < "W"),
            "back_url" => "/bitrix/admin/sale_order_view.php?ID=" . $orderData['ID'] . "&lang=" . LANG,
            // "Применить" убран - на этой форме нет отдельного смысла "сохранить и остаться
            // редактировать": "Сохранить" (в admin.js переименована в "Выгрузить в ТК") и так
            // остаётся на странице и показывает результат,
            // а вернуться к заказу можно явной кнопкой ниже (переименована в admin.js, см.
            // eslUnloadingFormInit, вызов внизу файла).
            "btnApply" => false,
        ],
    );
    ?>
    <input type="hidden" name="lang" value="<?= LANG ?>">
    <input type="hidden" name="delivery_id" value="<?php
    echo $typeMethod['name'] ?>">
    <input type="hidden" name="order_id" value="<?php
    echo $orderData['ID'] ?>">
    <input type="hidden" name="order_status" value="<?php
    echo $orderData['STATUS_ID'] ?>">
    <input type="hidden" name="order_shipping_id" value="<?php
    echo $orderData['DELIVERY_ID'] ?>">
    <?php if ($typeMethod['name'] !== 'yandex' && $typeMethod['name'] !== 'fivepost'): ?>
    <input type="hidden" name="platform_id" value="<?= htmlspecialcharsbx((string)Option::get(Config::MODULE_ID, 'platform_id-' . $typeMethod['name'])) ?>">
    <?php endif; ?>
    <?php
    if ($ID > 0): ?>
        <input type="hidden" name="ID" value="<?= $ID ?>">
    <?php
    endif; ?>
    <?php
    $tabControl->End(); ?>
    <?php
    $tabControl->ShowWarnings("post_form", $message); ?>

</form>
<script>
    eslUnloadingFormInit('eslUnloadngForm', '/bitrix/services/main/ajax.php?action=eshoplogistic:delivery.api.ajaxhandler.unloadingForm');
</script>
<?php
require($_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/epilog_admin.php"); ?>
