<?php

use Bitrix\Main,
    Bitrix\Sale,
    Bitrix\Main\Loader,
    Eshoplogistic\Delivery\Event\Unloading,
    Eshoplogistic\Delivery\Helpers\Table,
    Eshoplogistic\Delivery\Config,
    Eshoplogistic\Delivery\Helpers\ShippingHelper;
use Bitrix\Main\Config\Option;
use Eshoplogistic\Delivery\Api\Site;
use Eshoplogistic\Delivery\Helpers\ExportFileds;
use Eshoplogistic\Delivery\Api\Additional;
use Eshoplogistic\Delivery\Helpers\AddressParser;
use Eshoplogistic\Delivery\Helpers\LocationHandler;
use Eshoplogistic\Delivery\Helpers\SenderCities;

require_once($_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/prolog_admin_before.php");

Loader::includeModule("sale");
Loader::includeModule("eshoplogistic.delivery");
IncludeModuleLangFile(__FILE__);

// Ключ динамического поля кодируется как "name||type" либо "name||type||Подпись" (см.
// exportfileds.php). Общая подпись ADDFIELDS_<name> одна на все ТК, а у МС одно и то же
// имя поля подписывается по-разному в разных службах (например "type" — то "Тип
// получателя", то "Тип заказа", то "Тип отправителя") — необязательный 3-й сегмент
// переопределяет подпись для конкретной ТК, когда общей недостаточно.
function eslFieldLabel(array $explodeKey, string $name): string
{
    return $explodeKey[2] ?? GetMessage("ADDFIELDS_" . $name);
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

$order = Sale\Order::load($ID);
if (!$order) {
    $APPLICATION->AuthForm(GetMessage("ACCESS_DENIED"));
}
$basket = $order->getBasket();
$basketItems = $basket->getBasketItems();
$orderItems = [];
$orderData = CSaleOrder::GetByID($ID);
$propertyCollection = $order->getPropertyCollection();
$shipmentCollection = $order->getShipmentCollection()->getNotSystemItems();


foreach ($basket as $item) {
    // getWeight()/DIMENSIONS могут вернуть числовую строку вида "0.00" — она не empty(),
    // поэтому сравниваем как числа, а не через empty()/приведение к bool.
    $weight = (float)$item->getWeight();
    $dimensionsField = $item->getField('DIMENSIONS');
    $dimensions = $dimensionsField ? unserialize($dimensionsField, ['allowed_classes' => false]) : [];
    $width = (float)($dimensions['WIDTH'] ?? 0);
    $length = (float)($dimensions['LENGTH'] ?? 0);
    $height = (float)($dimensions['HEIGHT'] ?? 0);

    // Вес/габариты в корзине заказа — это снимок на момент добавления товара в
    // корзину. Если на карточке товара их выставили/изменили позже, в уже
    // оформленном заказе они остаются пустыми — подтягиваем актуальные значения
    // с карточки товара.
    if ($weight <= 0 || $width <= 0 || $length <= 0 || $height <= 0) {
        $catalogProduct = \CCatalogProduct::GetByID($item->getProductId());
        if ($catalogProduct) {
            if ($weight <= 0) {
                $weight = (float)$catalogProduct['WEIGHT'];
            }
            if ($width <= 0) {
                $width = (float)$catalogProduct['WIDTH'];
            }
            if ($length <= 0) {
                $length = (float)$catalogProduct['LENGTH'];
            }
            if ($height <= 0) {
                $height = (float)$catalogProduct['HEIGHT'];
            }
        }
    }

    $orderItems[] = [
        "product_id" => $item->getProductId(),
        "name" => $item->getField('NAME'),
        "quantity" => $item->getQuantity(),
        "price" => $item->getPrice(),
        "weight" => $weight > 0 ? $weight / 1000 : 1,
        "width" => $width > 0 ? $width / 10 : 0,
        "length" => $length > 0 ? $length / 10 : 0,
        "height" => $height > 0 ? $height / 10 : 0,
    ];
}

foreach ($shipmentCollection as $shipment) {
    $orderShipping = [
        'id' => $shipment->getField('DELIVERY_ID'),
        'name' => $orderData['DELIVERY_ID'],
        'title' => $shipment->getField('DELIVERY_NAME'),
        'total' => $shipment->getField('BASE_PRICE_DELIVERY'),
        'tax' => $shipment->getField('DISCOUNT_PRICE'),
    ];
}

$checkDelivery = stripos($orderData['DELIVERY_ID'], Config::DELIVERY_CODE);
if ($checkDelivery === false) {
    return false;
}

$propertyAddress = '';
$propertyAddressPVZ = '';
$propertyCodeValue = [];
foreach ($propertyCollection as $propertyItem) {
    $propertyCode = $propertyItem->getField("CODE");
    if ($propertyCode == 'ADDRESS') {
        $propertyAddress = $propertyItem->getValue();
    }
    if ($propertyCode == 'ESHOPLOGISTIC_PVZ') {
        $propertyAddressPVZ = $propertyItem->getValue();
    }
    if ($propertyCode == 'ESHOPLOGISTIC_SHIPPING_METHODS') {
        $shippingMethods = $propertyItem->getValue();
        if ($shippingMethods) {
            $shippingMethods = json_decode($shippingMethods, true);
        }
    }
    $propertyCodeValue[$propertyCode] = $propertyItem->getValue();
}

// Dostavista считает доставку по адресу из своего поля на чекауте (ESHOPLOGISTIC_FULL_ADDRESS),
// он и должен уйти в ТК - свойства "Адрес доставки" на сайте может не быть или там другой адрес.
$fullAddress = trim((string)($propertyCodeValue['ESHOPLOGISTIC_FULL_ADDRESS'] ?? ''));
if ($fullAddress !== '') {
    $propertyAddress = $fullAddress;
    $propertyCodeValue['ADDRESS'] = $fullAddress;
}

$propertyCodeValue['FIO'] = $propertyCodeValue['name'] ?? $propertyCodeValue['FIO'];
$propertyCodeValue['PHONE'] = $propertyCodeValue['phone'] ?? $propertyCodeValue['PHONE'];
$propertyCodeValue['EMAIL'] = $propertyCodeValue['email'] ?? $propertyCodeValue['EMAIL'];

$shippingHelper = new ShippingHelper();
$typeMethodTitle = $shippingHelper->getTypeMethod($orderShipping['name']);
$nameCurrectDelivery = $shippingHelper->getSlugMethod($orderShipping['name']);

$typeMethod = [
    'name' => $nameCurrectDelivery,
    'type' => $typeMethodTitle,
];

// region_to сохраняется в ESHOPLOGISTIC_SHIPPING_METHODS только если заказ прошёл расчёт
// доставки на чекауте (calculatehandler.php). Для заказов без такого расчёта (например,
// оформленных вручную в админке) региона там нет - резолвим его по городу заказа через тот
// же API (locality/search), что и при расчёте.
$regionTo = (string)($shippingMethods['region_to'] ?? '');
if ($regionTo === '' && (string)($propertyCodeValue['CITY'] ?? '') !== '') {
    $resolvedCity = LocationHandler::resolveCityFromText((string)$propertyCodeValue['CITY']);
    $regionTo = (string)($resolvedCity['parsedCity']['region'] ?? '');
}

// В заказе адрес хранится одной строкой (покупатель пишет улицу/дом/квартиру как придётся
// на чекауте) - для ПВЗ дом/квартира не нужны, поэтому разбираем строку только для доставки
// курьером. Полю "Улица" в форме оставляем разобранную улицу, а не всю строку целиком.
$parsedAddress = ['street' => '', 'building' => '', 'room' => ''];
if ($typeMethod['type'] === 'door' && $propertyAddress !== '') {
    $parsedAddress = AddressParser::parse(
        (string)$propertyAddress,
        '',
        (string)($propertyCodeValue['CITY'] ?? ''),
        $regionTo
    );
}

// Значения по умолчанию из настроек ТК (options.php, раздел "Настройки транспортных компаний").
$paymentTypeDefault = Option::get(Config::MODULE_ID, 'payment_type-' . $typeMethod['name']);
$pickupDefault = Config::isCarrierFeatureEnabled('pickup_terminal', $typeMethod['name'])
    ? Option::get(Config::MODULE_ID, 'type_delivery_from_tk-' . $typeMethod['name'])
    : null;

// Данные отправителя по умолчанию — из настроек модуля. Если у заказа свой
// город-отправитель (Helpers\SenderCities) и он не совпадает с городом из настроек, адрес
// и терминал отправки из настроек относятся к другому складу: подставляем город и регион
// профиля, а улицу/дом/офис и терминал оставляем пустыми — их заполняет менеджер.
$senderDefaults = [
    'region' => (string)Option::get(Config::MODULE_ID, 'sender-region'),
    'city' => (string)Option::get(Config::MODULE_ID, 'sender-city'),
    'street' => (string)Option::get(Config::MODULE_ID, 'sender-street'),
    'house' => (string)Option::get(Config::MODULE_ID, 'sender-house'),
    'room' => (string)Option::get(Config::MODULE_ID, 'sender-room'),
    'terminal' => Config::isCarrierFeatureEnabled('pickup_terminal', $typeMethod['name'])
        ? (string)Option::get(Config::MODULE_ID, 'sender-terminal-' . $typeMethod['name'])
        : '',
];
// В режиме виджета город отправки выбирает покупатель — он сохранён в
// ESHOPLOGISTIC_SHIPPING_METHODS.sender_fias (пусто — город из ЛК) и главнее параметра профиля.
$profileSenderCity = is_array($shippingMethods ?? null) && array_key_exists('sender_fias', $shippingMethods)
    ? SenderCities::getByFias((string)$shippingMethods['sender_fias'])
    : SenderCities::getByDeliveryId($orderShipping['id'] ?? 0);
if ($profileSenderCity && mb_strtolower(trim($senderDefaults['city'])) !== mb_strtolower($profileSenderCity['name'])) {
    $senderDefaults = [
        'region' => $profileSenderCity['region'],
        'city' => $profileSenderCity['name'],
        'street' => '',
        'house' => '',
        'room' => '',
        'terminal' => '',
    ];
} else {
    $profileSenderCity = null;
}

$cutAddressShipping = [
    'terminal' => '',
    'terminal_address' => '',
];
if ($typeMethod['type'] === 'door') {
    $addressShipping['terminal_address'] = $propertyAddress;
    $addressShipping['terminal_code'] = explode(',', $propertyAddressPVZ)[0];
}

if ($typeMethod['type'] === 'terminal') {
    // ESHOPLOGISTIC_PVZ хранится как "код, адрес" (см. script.js: e.dataset.code+', '+pvzTitle) -
    // код нужен отдельно для terminal_code, в адрес его дублировать не нужно.
    $pvzParts = explode(',', $propertyAddressPVZ, 2);
    $addressShipping['terminal_code'] = trim($pvzParts[0] ?? '');
    $addressShipping['terminal_address'] = trim($pvzParts[1] ?? '');
}
$additional = [
    'service' => mb_strtolower($typeMethod['name']),
    'detail' => true,
];

$methodDelivery = new ExportFileds();
$fieldDelivery = $methodDelivery->exportFields(mb_strtolower($typeMethod['name']), $shippingMethods, (string)$typeMethod['type']);

$exportFields = new Additional();
$additionalFields = $exportFields->sendExport($additional);

if ($typeMethod['name'] === 'dpd') {
    $fieldDelivery['receiver']['email||text||' . GetMessage('ADDFIELDS_EMAIL_RECEIVER')] = $propertyCodeValue['EMAIL'] ?? '';
}

// ПЭК: наименование компании получателя — из свойства заказа; есть компания — по умолчанию
// получатель юрлицо, иначе физлицо (как в WP 3.2.06).
if ($typeMethod['name'] === 'pecom') {
    $receiverCompany = trim((string)($propertyCodeValue['COMPANY'] ?? ''));
    foreach ($fieldDelivery['receiver'] ?? [] as $key => $value) {
        if (strpos($key, 'company||') === 0) {
            $fieldDelivery['receiver'][$key] = $receiverCompany;
        }
    }
    foreach ($fieldDelivery['receiver[identity]'] ?? [] as $key => $value) {
        if (strpos($key, 'type||') === 0 && is_array($value)) {
            $default = $receiverCompany !== '' ? '1' : '3';
            $fieldDelivery['receiver[identity]'][$key] = isset($value[$default]) ? [$default => $value[$default]] + $value : $value;
        }
    }
}

// Почта России: индекс адреса доставки по умолчанию — из индекса заказа (как в WP 3.2.15).
if ($typeMethod['name'] === 'postrf' && isset($fieldDelivery['delivery[location_to][address]'])) {
    $zipProperty = $propertyCollection->getDeliveryLocationZip();
    $zip = $zipProperty ? trim((string)$zipProperty->getValue()) : '';
    foreach ($fieldDelivery['delivery[location_to][address]'] as $key => $value) {
        if (strpos($key, 'index||') === 0 && $value === '') {
            $fieldDelivery['delivery[location_to][address]'][$key] = $zip;
        }
    }
}

$additionalFieldsRu = GetMessage("ADDITIONAL_FIELDS");

$siteClass = new Site();
$authStatus = $siteClass->getAuthStatus();
$fulfillment = false;
if (isset($authStatus['settings']['pochtalion'])) {
    if ($typeMethod['name'] == 'sdek' || $typeMethod['name'] == 'boxberry' || $typeMethod['name'] == 'postrf') {
        $fulfillment = $authStatus['settings']['pochtalion'];
    }
}


$orderShipping = $orderShipping ?? [];
$address = $address ?? [];
$addressShipping = $addressShipping ?? [];
$typeMethod = $typeMethod ?? [];
$additionalFields = $additionalFields ?? [];
$exportFormSettings = $exportFormSettings ?? [];
$shippingMethods = $shippingMethods ?? [];
$fieldDelivery = $fieldDelivery ?? [];
$orderShippingId = $orderShippingId ?? '';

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
      name="unloading_form">
    <div class="error-msg"></div>

    <?php
    echo bitrix_sessid_post(); ?>
    <?php
    $tabControl->Begin(); ?>
    <?php
    $tabControl->BeginNextTab(); ?>
    <?php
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
            echo GetMessage("TYPE_DELIVERY") ?>:
        </td>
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
        <td><span class="required">*</span><?php
            echo GetMessage("TERMINAL_CODE") ?></td>
        <td><input type="text" name="terminal-code" value="<?= htmlspecialcharsbx((string)($addressShipping['terminal_code'] ?? '')) ?>"></td>
    </tr>
    <tr>
        <td><span class="required">*</span><?php
            echo GetMessage("TERMINAL_ADDRESS") ?></td>
        <td><input type="text" name="terminal-address" value="<?= htmlspecialcharsbx((string)($addressShipping['terminal_address'] ?? '')) ?>"></td>
    </tr>
    <tr>
        <td><span class="required">*</span><?php
            echo GetMessage("RECEIVER_REGION") ?></td>
        <td><input type="text" name="receiver-region"
                   value="<?= htmlspecialcharsbx($regionTo) ?>">
        </td>
    </tr>
    <tr>
        <td><span class="required">*</span><?php
            echo GetMessage("RECEIVER_CITY") ?></td>
        <td><input type="text" name="receiver-city" value="<?= htmlspecialcharsbx((string)($propertyCodeValue['CITY'] ?? '')) ?>"></td>
    </tr>
    <tr>
        <td><span class="required">*</span><?php
            echo GetMessage("RECEIVER_STREET") ?></td>
        <td><input type="text" name="receiver-street" value="<?= htmlspecialcharsbx((string)($parsedAddress['street'] !== '' ? $parsedAddress['street'] : ($propertyCodeValue['ADDRESS'] ?? ''))) ?>"></td>
    </tr>
    <tr>
        <td><span class="required">*</span><?php
            echo GetMessage("RECEIVER_HOUSE") ?></td>
        <td><input type="text" name="receiver-house" value="<?= htmlspecialcharsbx((string)$parsedAddress['building']) ?>"></td>
    </tr>
    <tr>
        <td><span class="required">*</span><?php
            echo GetMessage("RECEIVER_ROOM") ?></td>
        <td><input type="text" name="receiver-room" value="<?= htmlspecialcharsbx((string)$parsedAddress['room']) ?>"></td>
    </tr>
    <tr>
        <td><span class="required">*</span><?php
            echo GetMessage("RECEIVER_NAME") ?></td>
        <td><input type="text" name="receiver-name" value="<?= htmlspecialcharsbx((string)($propertyCodeValue['FIO'] ?? '')) ?>"></td>
    </tr>
    <tr>
        <td><span class="required">*</span><?php
            echo GetMessage("RECEIVER_PHONE") ?></td>
        <td><input type="text" name="receiver-phone" value="<?= htmlspecialcharsbx((string)($propertyCodeValue['PHONE'] ?? '')) ?>"></td>
    </tr>
    <tr>
        <td><?php
            echo GetMessage("PAYMENT_TYPE") ?>:
        </td>
        <td>
            <select name="payment_type">
                <option value="already_paid" <?= ($paymentTypeDefault === 'already_paid') ? 'selected' : '' ?>><?php
                    echo GetMessage("ALREADY_PAID") ?></option>
                <option value="cash_on_receipt" <?= ($paymentTypeDefault === 'cash_on_receipt' || (in_array($paymentTypeDefault, ['', 'not_selected'], true) && !$order->isPaid())) ? 'selected' : '' ?>><?php
                    echo GetMessage("CASH_RECEIPT") ?></option>
            </select>
        </td>
    </tr>

    <tr>
        <td><?= GetMessage('CARRIER_ORDER_ID') ?></td>
        <td><input type="text" name="sender-custom-order-id" value="<?= htmlspecialcharsbx((string)$order->getField('ACCOUNT_NUMBER')) ?>"></td>
    </tr>
    <?php // DPD — e-mail в своих полях ТК; Почта России — без e-mail получателя (как в МойСклад). ?>
    <?php if ($typeMethod['name'] !== 'dpd' && $typeMethod['name'] !== 'postrf'): ?>
    <tr>
        <td><?= GetMessage('RECEIVER_EMAIL') ?></td>
        <td><input type="email" name="receiver-email" value="<?= htmlspecialcharsbx((string)($propertyCodeValue['EMAIL'] ?? '')) ?>"></td>
    </tr>
    <?php endif; ?>
    <tr>
        <td><?= GetMessage('RECEIVER_DISTRICT') ?></td>
        <td><input type="text" name="receiver-district"></td>
    </tr>
    <tr>
        <td><?= GetMessage('RECEIVER_CITY_FIAS') ?></td>
        <td><input type="text" name="delivery-location_to-city_fias"></td>
    </tr>
    <?php
    // Динамические поля выгрузки текущей ТК (lib/helpers/exportfileds.php). Группы с ключом
    // "sender"/"sender[...]"/"delivery[location_from]..." относятся к отправителю и рендерятся
    // на вкладке «Данные отправителя» (см. ниже); здесь — всё, что относится к получателю/заказу.
    // "order[combine_places]" рендерится отдельно на вкладке «Места», сразу под таблицей.
    foreach ($fieldDelivery as $nameArr => $arr):
        if ($nameArr === 'hr' || $nameArr === 'hr2' || $nameArr === 'hr3') {
            continue;
        }
        if ($nameArr === 'order[combine_places]') {
            continue;
        }
        if ($nameArr === 'sender' || strpos($nameArr, 'sender[') === 0 || strpos($nameArr, 'delivery[location_from') === 0) {
            continue;
        }
        ?>

        <?php
        foreach ($arr as $key => $value):
            $explodeKey = explode('||', $key);
            $name = $explodeKey[0];
            $type = $explodeKey[1];
            ?>

            <?php
            $fieldValue  = htmlspecialcharsbx((string)$value);
            $fieldName   = htmlspecialcharsbx((string)$name);
            $fieldArr    = htmlspecialcharsbx((string)$nameArr);
            if ($type === 'hidden'): ?>
                <tr hidden><td colspan="2"><input type="hidden" name="<?= $fieldArr ?>[<?= $fieldName ?>]" value="<?= $fieldValue ?>"></td></tr>
            <?php endif;
            if ($type === 'readonly'): ?>
                <tr><td><?= eslFieldLabel($explodeKey, $name) ?></td><td><?= $fieldValue ?></td></tr>
            <?php endif;
            if ($type === 'text'): ?>
                <tr>
                    <td><?php
                        echo eslFieldLabel($explodeKey, $name) ?></td>
                    <td><input type="text" name="<?= $fieldArr ?>[<?= $fieldName ?>]" value="<?= $fieldValue ?>"></td>
                </tr>
            <?php
            endif; ?>
            <?php
            if ($type === 'date'): ?>
                <tr>
                    <td><?php
                        echo eslFieldLabel($explodeKey, $name) ?></td>
                    <td><input type="date" name="<?= $fieldArr ?>[<?= $fieldName ?>]" value="<?= $fieldValue ?>"></td>
                </tr>
            <?php
            endif; ?>
            <?php
            if ($type === 'time'): ?>
                <tr>
                    <td><?php
                        echo eslFieldLabel($explodeKey, $name) ?></td>
                    <td><input type="time" name="<?= $fieldArr ?>[<?= $fieldName ?>]" value="<?= $fieldValue ?>"></td>
                </tr>
            <?php
            endif; ?>
            <?php
            if ($type === 'textarea'): ?>
                <tr>
                    <td><?php
                        echo eslFieldLabel($explodeKey, $name) ?></td>
                    <td><textarea class="typearea" name="<?= $fieldArr ?>[<?= $fieldName ?>]" cols="45" rows="3"><?= $fieldValue ?></textarea></td>
                </tr>
            <?php
            endif; ?>
            <?php
            if ($type === 'checkbox'):
                ?>
                <tr>
                    <td><?php
                        echo eslFieldLabel($explodeKey, $name) ?></td>
                    <td>
                        <label class="esl-toggle">
                            <input type="checkbox" name="<?php
                            echo $fieldArr ?>[<?php
                            echo $fieldName ?>]" <?php echo $value ?>>
                            <span class="esl-toggle__track"></span>
                        </label>
                    </td>
                </tr>
            <?php
            endif; ?>
            <?php
            if ($type === 'select'): ?>
                <tr>
                    <td><?php
                        echo eslFieldLabel($explodeKey, $name) ?>:
                    </td>
                    <td>
                        <select name="<?php
                        echo $fieldArr ?>[<?php
                        echo $fieldName ?>]">
                            <?php
                            foreach ($value as $k => $v): ?>
                                <option value="<?php
                                echo htmlspecialcharsbx((string)$k) ?>"><?php
                                    echo htmlspecialcharsbx((string)$v) ?></option>
                            <?php
                            endforeach; ?>
                        </select>
                    </td>
                </tr>
            <?php
            endif; ?>
            <?php
            if ($type === 'hr'): ?>
                <tr>
                    <td></td>
                    <td>
                        <hr>
                        <h3><?php
                            echo GetMessage("ADDFIELDS_HR_" . $name) ?></h3></td>
                </tr>
            <?php
            endif; ?>

        <?php
        endforeach; ?>
    <?php
    endforeach; ?>

    <tr>
        <td><?php
            echo GetMessage("UNLOAD_PRICE") ?></td>
        <td><input type="text" name="esl-unload-price" readonly="readonly" value="<?php
            echo $orderData['PRICE_DELIVERY'] ?>"></td>
    </tr>
    <?php
    // В МС комментарий заказа скрыт для dpd/5POST/ПЭК (там его некуда девать в API
    // этих служб) и для Яндекс.Доставки — кроме случая доставки курьером (door).
    $showOrderComment = !in_array($typeMethod['name'], ['dpd', 'fivepost', 'pecom'], true)
        && ($typeMethod['name'] !== 'yandex' || $typeMethod['type'] === 'door');
    if ($showOrderComment): ?>
    <tr>
        <td><?php
            echo GetMessage("COMMENT") ?></td>
        <td><textarea class="typearea" name="comment" cols="45" rows="5" wrap="VIRTUAL"><?= $typeMethod['name'] === 'delline' ? htmlspecialcharsbx((string)Option::get(Config::MODULE_ID, 'order-comment-delline')) : '' ?></textarea></td>
    </tr>
    <?php endif; ?>

    <?php
    $tabControl->BeginNextTab(); ?>
    <?php
    // 5POST и Почта России — этот блок в МС скрыт целиком (unloading.html.php), груз
    // передаётся иначе (постамат/отделение), способ отгрузки в ТК/код терминала
    // отгрузки для них не запрашиваются.
    $showPickupSelect = Config::isCarrierFeatureEnabled('pickup_select', $typeMethod['name']);
    if ($showPickupSelect): ?>
    <tr>
        <td><?php
            echo GetMessage("DELIVERY_METHOD_TERMINAL") ?>:
        </td>
        <td>
            <select name="pick_up">
                <?php if ($typeMethod['name'] !== 'halva'): ?>
                <option value="0" <?= ($pickupDefault === '0') ? 'selected' : '' ?>><?php
                    echo GetMessage("BRING_OURSELVES") ?></option>
                <?php endif; ?>
                <option value="1" <?= ($typeMethod['name'] === 'halva' || $pickupDefault === '1') ? 'selected' : '' ?>><?php
                    echo GetMessage("TRANSPORT_COMPANY_PICK") ?></option>
            </select>
        </td>
    </tr>
    <?php endif; ?>
    <?php
    // Деловые линии: имя и телефон отправителя — контактное лицо контрагента
    // (поля sender[counteragent][contact|phone] ниже), отдельные поля не нужны.
    if ($typeMethod['name'] !== 'delline'):
        // Яндекс: имя и телефон отправителя скрыты, но отправляются из настроек (как в МойСклад).
        $senderContactRowAttr = $typeMethod['name'] === 'yandex' ? ' style="display:none"' : ''; ?>
    <tr<?= $senderContactRowAttr ?>>
        <td><span class="required">*</span><?php
            echo GetMessage("SENDER_NAME") ?></td>
        <td><input type="text" name="sender-name"
                   value="<?php
                   echo htmlspecialcharsbx(Option::get(Config::MODULE_ID, 'sender-name')) ?>"></td>
    </tr>
    <tr<?= $senderContactRowAttr ?>>
        <td><span class="required">*</span><?php
            echo GetMessage("SENDER_PHONE") ?></td>
        <td><input type="text" name="sender-phone"
                   value="<?php
                   echo htmlspecialcharsbx(Option::get(Config::MODULE_ID, 'sender-phone')) ?>"></td>
    </tr>
    <?php endif; ?>
    <tr>
        <td><span class="required">*</span><?php
            echo GetMessage("SENDER_EMAIL") ?></td>
        <td><input type="text" name="sender-email"
                   value="<?php
                   echo htmlspecialcharsbx(Option::get(Config::MODULE_ID, 'sender-email')) ?>"></td>
    </tr>
    <?php if ($showPickupSelect): ?>
    <tr>
        <td><span class="required">*</span><?php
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
    <tr>
        <td><span class="required">*</span><?php
            echo GetMessage("SENDER_REGION") ?></td>
        <td><input type="text" name="sender-region"
                   value="<?php
                   echo htmlspecialcharsbx($senderDefaults['region']) ?>"></td>
    </tr>
    <tr>
        <td><span class="required">*</span><?php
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
        <td><span class="required">*</span><?php
            echo GetMessage("SENDER_STREET") ?></td>
        <td><input type="text" name="sender-street"
                   value="<?php
                   echo htmlspecialcharsbx($senderDefaults['street']) ?>"></td>
    </tr>
    <tr>
        <td><span class="required">*</span><?php
            echo GetMessage("SENDER_HOUSE") ?></td>
        <td><input type="text" name="sender-house" value="<?php
            echo htmlspecialcharsbx($senderDefaults['house']) ?>">
        </td>
    </tr>
    <tr>
        <td><span class="required">*</span><?php
            echo GetMessage("SENDER_ROOM") ?></td>
        <td><input type="text" name="sender-room" value="<?php
            echo htmlspecialcharsbx($senderDefaults['room']) ?>">
        </td>
    </tr>

    <?php
    // Динамические поля отправителя (группы "sender"/"sender[...]"/"delivery[location_from]...",
    // отфильтрованные из общего цикла на вкладке «Данные получателя» выше).
    foreach ($fieldDelivery as $nameArr => $arr):
        if ($nameArr === 'hr' || $nameArr === 'hr2' || $nameArr === 'hr3') {
            continue;
        }
        if (!($nameArr === 'sender' || strpos($nameArr, 'sender[') === 0 || strpos($nameArr, 'delivery[location_from') === 0)) {
            continue;
        }
        ?>

        <?php
        foreach ($arr as $key => $value):
            $explodeKey = explode('||', $key);
            $name = $explodeKey[0];
            $type = $explodeKey[1];
            ?>

            <?php
            $fieldValue  = htmlspecialcharsbx((string)$value);
            $fieldName   = htmlspecialcharsbx((string)$name);
            $fieldArr    = htmlspecialcharsbx((string)$nameArr);
            if ($type === 'text'): ?>
                <tr>
                    <td><?php
                        echo eslFieldLabel($explodeKey, $name) ?></td>
                    <td><input type="text" name="<?= $fieldArr ?>[<?= $fieldName ?>]" value="<?= $fieldValue ?>"></td>
                </tr>
            <?php
            endif; ?>
            <?php
            if ($type === 'date'): ?>
                <tr>
                    <td><?php
                        echo eslFieldLabel($explodeKey, $name) ?></td>
                    <td><input type="date" name="<?= $fieldArr ?>[<?= $fieldName ?>]" value="<?= $fieldValue ?>"></td>
                </tr>
            <?php
            endif; ?>
            <?php
            if ($type === 'time'): ?>
                <tr>
                    <td><?php
                        echo eslFieldLabel($explodeKey, $name) ?></td>
                    <td><input type="time" name="<?= $fieldArr ?>[<?= $fieldName ?>]" value="<?= $fieldValue ?>"></td>
                </tr>
            <?php
            endif; ?>
            <?php
            if ($type === 'textarea'): ?>
                <tr>
                    <td><?php
                        echo eslFieldLabel($explodeKey, $name) ?></td>
                    <td><textarea class="typearea" name="<?= $fieldArr ?>[<?= $fieldName ?>]" cols="45" rows="3"><?= $fieldValue ?></textarea></td>
                </tr>
            <?php
            endif; ?>
            <?php
            if ($type === 'checkbox'):
                ?>
                <tr>
                    <td><?php
                        echo eslFieldLabel($explodeKey, $name) ?></td>
                    <td>
                        <label class="esl-toggle">
                            <input type="checkbox" name="<?php
                            echo $fieldArr ?>[<?php
                            echo $fieldName ?>]" <?php echo $value ?>>
                            <span class="esl-toggle__track"></span>
                        </label>
                    </td>
                </tr>
            <?php
            endif; ?>
            <?php
            if ($type === 'select'): ?>
                <tr>
                    <td><?php
                        echo eslFieldLabel($explodeKey, $name) ?>:
                    </td>
                    <td>
                        <select name="<?php
                        echo $fieldArr ?>[<?php
                        echo $fieldName ?>]">
                            <?php
                            foreach ($value as $k => $v): ?>
                                <option value="<?php
                                echo htmlspecialcharsbx((string)$k) ?>"><?php
                                    echo htmlspecialcharsbx((string)$v) ?></option>
                            <?php
                            endforeach; ?>
                        </select>
                    </td>
                </tr>
            <?php
            endif; ?>

        <?php
        endforeach; ?>
    <?php
    endforeach; ?>

    <?php
    $tabControl->BeginNextTab(); ?>
    <?php
    if (isset($additionalFields['data']) && $additionalFields['data']): ?>
        <tr>
            <td colspan="2" class="esl-services-td">
                <div class="esl-services-container">
                    <?php
                    foreach ($additionalFields['data'] as $key => $value): ?>
                        <div class="esl-services-group">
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
                                    $addFieldDefault = Option::get(Config::MODULE_ID, 'addfield-' . $typeMethod['name'] . '-' . $k);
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
                        </div>
                    <?php
                    endforeach; ?>
                </div>
            </td>
        </tr>
    <?php
    else: ?>
        <tr>
            <td width="100%"><?php
                echo GetMessage("ERROR_SERVICES") ?></td>
        </tr>
    <?php
    endif; ?>

    <?php
    $tabControl->BeginNextTab(); ?>
    <tr>
        <td colspan="2">
            <?php
            $eslTable->prepare_items($orderItems);
            $eslTable->display();
            ?>
        </td>
    </tr>

    <?php
    // "Объединить все грузовые места в одно" — под таблицей мест, а не среди полей получателя
    // (как в МС/WP: unloading.html.php / unloading-form.php, секция с таблицей мест).
    // Тело вкладки — table.edit-table, поэтому свой блок тоже оборачиваем в <tr><td colspan="2">,
    // иначе браузер выносит "голый" <div> из <tbody> и рвёт границы вкладок (foster parenting).
    if (isset($fieldDelivery['order[combine_places]'])): ?>
        <tr>
            <td colspan="2">
                <h3><?= GetMessage('COMBINE_PLACES_TITLE') ?></h3>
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
            // "Применить" убран — на этой форме нет отдельного смысла "сохранить и остаться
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

    <?php
    echo BeginNote(); ?>
    <span class="required">*</span><?php
    echo GetMessage("REQUIRED_FIELDS") ?>
    <?php
    echo EndNote(); ?>
</form>
<script>
    eslUnloadingFormInit('eslUnloadngForm', '/bitrix/services/main/ajax.php?action=eshoplogistic:delivery.api.ajaxhandler.unloadingForm');
</script>
<?php
require($_SERVER["DOCUMENT_ROOT"] . "/bitrix/modules/main/include/epilog_admin.php"); ?>
