<?php

namespace Eshoplogistic\Delivery\Event;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sale\Delivery\Services\Manager;
use CSaleOrder;
use Eshoplogistic\Delivery\Api\Export;
use Eshoplogistic\Delivery\Api\Site;
use Eshoplogistic\Delivery\Config;
use Bitrix\Sale;
use Eshoplogistic\Delivery\Helpers\ExportFileds;
use Eshoplogistic\Delivery\Helpers\ShippingHelper;
use Eshoplogistic\Delivery\Logger\Logger;
use Eshoplogistic\Delivery\Agent\UnloadingHandler;
use Eshoplogistic\Delivery\Agent\AutoExportHandler;
use Eshoplogistic\Delivery\Internals\AutoExportTable;
use Eshoplogistic\Delivery\Controller\AdminDelivery;

class Unloading
{

    private $deliveryEsl = false;
    private $shippingMethods = [];
    /** Текст ошибки последнего saveShippingMethodsAnswer(), null - сохранено успешно */
    private $lastSaveError = null;
    /** Причина, по которой defaultFieldApiCreate() не собрал запрос (текст для менеджера). */
    private $lastBuildError = null;

    public $defaultFields = array(
        'key' => '', //Ключ доступа
        'action' => '', //Значение: create
        'cms' => '',
        'service' => '',
        'order' => array(
            'id' => '', //Идентификатор заказа на сайте.
            'comment' => '',
        ),
        'places' => array(
            'article' => '',
            'name' => '',
            'count' => '',
            'price' => '',
            'weight' => '', //Вес, в кг.
            'dimensions' => '', //Габариты. Формат: строка вида «Д*Ш*В», в сантиметрах. Например: 15*25*10
            'vat_rate' => '' //Значение ставки НДС Возможные варианты:0, 10, 20, -1 (без НДС)
        ),
        'receiver' => array( //Данные получателя
            'name' => '',
            'phone' => ''
        ),
        'sender' => array(
            'name' => '',
            'phone' => '',
        ),
        'delivery' => array(
            'type' => '',
            'location_from' => array( //Адрес отправителя (при заборе груза от отправителя)
                'pick_up' => '', //Забор груза от отправителя
                'terminal' => '', //Идентификатор пункта приёма груза Обязательно, если delivery.location_from.pick_up === false
                'address' => array( //Адрес забора груза Обязательно, если delivery.location_from.pick_up === true
                    'region' => '', //Регион. Например: Московская область
                    'city' => '', //Населённый пункт
                    'street' => '', //Улица
                    'house' => '', //Номер строения
                    'room' => '' //Квартира / офис / помещение
                ),
            ),
            'payment' => '',
            'cost' => '', //Стоимость доставки, рубли.
            'location_to' => array(
                'terminal' => '',
                'address' => array(
                    'region' => '',
                    'city' => '',
                    'street' => '',
                    'house' => '',
                    'room' => '',
                ),
            ),
        ),
    );

    public static function OrderDetailAdminContextMenuShow(&$items)
    {
        $moduleId = Config::MODULE_ID;
        $elementId = (int)$_REQUEST['ID'];
        // ?esl_debug=1 на странице заказа - показывает в диалоге сброса выгрузки тестовую
        // кнопку "Сбросить локально" (без отмены заказа у ТК), см. clearstatus.php.
        $debugParam = (($_GET['esl_debug'] ?? '') === '1') ? '&esl_debug=1' : '';
        $currectDeliveryEsl = null;
        $checkUnloading = false;

        // OnAdminContextMenuShow - общее событие ядра для контекстного меню ЛЮБОГО
        // списка в админке (сайты, каталог, пользователи и т.д.), не только заказов.
        // Без этой проверки loadShippingMethodsAnswer() ниже вызывает Sale\Order::load()
        // с чужим ID (или 0 на страницах без параметра ID), а тот бросает
        // ArgumentNullException - страница вроде "Список сайтов" падает с ошибкой.
        $isOrderPage = $_SERVER['REQUEST_METHOD'] == 'GET' && $elementId > 0
            && in_array($GLOBALS['APPLICATION']->GetCurPage(), array(
                '/bitrix/admin/sale_order_edit.php',
                '/bitrix/admin/sale_order_view.php',
            ), true);
        if (!$isOrderPage) {
            return;
        }

        $arReports = array();
        $exportAnswer = self::loadShippingMethodsAnswer($elementId);
        $isUnloaded = !empty($exportAnswer['order']['id']);

        if (!$isUnloaded) {
            $arReports[] = array(
                "TEXT" => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_ORDER"),
                "LINK" => "/bitrix/admin/eshoplogistic_delivery_form.php?elementId=" . $elementId . "",
            );
        } else {
            // Обновление/проверка статуса, печать и удаление работают только с заказом,
            // уже созданным у ТК (нужен order.id из ответа), - до выгрузки их не показываем.
            $arReports[] = array(
                "TEXT" => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_ORDER_UPDATE"),
                "ACTION" => "(new BX.CAdminDialog({
				'content_url': '/bitrix/admin/eshoplogistic_delivery_updatestatus.php?elementId=" . $elementId . "&sessid=" . bitrix_sessid() . "',
				'draggable': true,
				'resizable': true,
				'width' : 800,
				'height' : 400
			})).Show();",
            );
            $arReports[] = array(
                "TEXT" => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_CHECK_STATUS"),
                "ACTION" => "(new BX.CAdminDialog({
				'content_url': '/bitrix/admin/eshoplogistic_delivery_checkstatus.php?elementId=" . $elementId . "&sessid=" . bitrix_sessid() . "',
				'draggable': true,
				'resizable': true,
				'width' : 1200,
				'height' : 400
			})).Show();",
            );
            $arReports[] = array(
                "TEXT" => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_PRINT"),
                "ACTION" => "(new BX.CAdminDialog({
				'content_url': '/bitrix/admin/eshoplogistic_delivery_print.php?elementId=" . $elementId . "',
				'draggable': true,
				'resizable': true,
				'width' : 700,
				'height' : 500
			})).Show();",
            );
            $arReports[] = array(
                "TEXT" => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_CLEAR"),
                "ACTION" => "(new BX.CAdminDialog({
				'content_url': '/bitrix/admin/eshoplogistic_delivery_clearstatus.php?elementId=" . $elementId . $debugParam . "',
				'draggable': true,
				'resizable': true,
				'width' : 600,
				'height' : 260
    			})).Show();",
            );
        }

        if ($_SERVER['REQUEST_METHOD'] == 'GET' && $GLOBALS['APPLICATION']->GetCurPage() == '/bitrix/admin/sale_order_edit.php' && $_REQUEST['ID'] > 0
            || $_SERVER['REQUEST_METHOD'] == 'GET' && $GLOBALS['APPLICATION']->GetCurPage() == '/bitrix/admin/sale_order_view.php' && $_REQUEST['ID'] > 0) {
            // Скрывает строку свойства ESHOPLOGISTIC_SHIPPING_METHODS в таблице свойств заказа -
            // сама логика в install/js/admin.js (unloading_lib), тут только подключение файла.
            \CUtil::InitJSCore(['unloading_lib']);
            $order = Sale\Order::load($elementId);
            // Перерасчёт доставки менеджером (окно с виджетом, Controller\AdminDelivery) - для
            // любой службы модуля, не только поддерживающих выгрузку, и только до выгрузки в ТК.
            if ($order && AdminDelivery::canShowButton($order)) {
                \CUtil::InitJSCore(['admin_delivery_lib']);
                $items[] = array(
                    "TEXT" => Loc::GetMessage("ESHOP_LOGISTIC_ADMIN_DELIVERY_BUTTON"),
                    "TITLE" => Loc::GetMessage("ESHOP_LOGISTIC_ADMIN_DELIVERY_BUTTON_TITLE"),
                    "ONCLICK" => "BX.EShopLogistic.AdminDelivery.open(" . $elementId . ");",
                );
            }
            $deliveryIds = $order->getDeliverySystemId();
            $shippingHelper = new ShippingHelper();
            foreach ($deliveryIds as $delivery) {
                $deliveryService = Manager::getObjectById($delivery);
                if ($deliveryService) {
                    $deliveryCode = $deliveryService->getCode();
                    $currectDeliveryEsl = $shippingHelper->getSlugMethod($deliveryCode);
                    if($currectDeliveryEsl)
                        $checkUnloading = $shippingHelper->checkUnloadingDelivery($currectDeliveryEsl);
                }
            }
        }

        if ($_SERVER['REQUEST_METHOD'] == 'GET' && $GLOBALS['APPLICATION']->GetCurPage() == '/bitrix/admin/sale_order_edit.php' && $_REQUEST['ID'] > 0 && $currectDeliveryEsl && $checkUnloading) {
            $items[] = array(
                "TEXT" => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_ORDER_ASSEMBLY"),
                "LINK" => "button.php",
                "TITLE" => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_ORDER_ASSEMBLY"),
                "ICON" => "btn_new",
                "MENU" => $arReports
            );
        }
        if ($_SERVER['REQUEST_METHOD'] == 'GET' && $GLOBALS['APPLICATION']->GetCurPage() == '/bitrix/admin/sale_order_view.php' && $_REQUEST['ID'] > 0 && $currectDeliveryEsl && $checkUnloading) {
            $items[] = array(
                "TEXT" => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_ORDER_2"),
                "TITLE" => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_ORDER_2"),
                "ICON" => "btn_new",
                "MENU" => $arReports
            );

        }
    }

    /** sale:onSaleAdminOrderInfoBlockShow - строка "Выгрузка в ТК" в верхнем блоке
     * просмотра/редактирования заказа (под Ф.И.О./E-Mail/Телефон): без неё по странице
     * заказа не видно, выгружен ли он, - только по составу пунктов меню "Выгрузка заказов".
     * @param \Bitrix\Main\Event $event
     * @return EventResult|null
     */
    public static function orderInfoBlockShow(Event $event)
    {
        /** @var Sale\Order $order */
        $order = $event->getParameter('ORDER');
        if (!$order instanceof Sale\Order || !$order->getId()) {
            return null;
        }

        $shippingHelper = new ShippingHelper();
        $isEslUnloadingDelivery = false;
        foreach ($order->getDeliverySystemId() as $deliveryId) {
            $deliveryService = Manager::getObjectById($deliveryId);
            $slug = $deliveryService ? $shippingHelper->getSlugMethod($deliveryService->getCode()) : null;
            if ($slug && $shippingHelper->checkUnloadingDelivery($slug)) {
                $isEslUnloadingDelivery = true;
            }
        }

        $shippingMethods = array();
        foreach ($order->getPropertyCollection() as $propertyItem) {
            if ($propertyItem->getField("CODE") == 'ESHOPLOGISTIC_SHIPPING_METHODS' && $propertyItem->getValue()) {
                $shippingMethods = json_decode($propertyItem->getValue(), true) ?: array();
            }
        }
        $answer = $shippingMethods['answer'] ?? array();
        $carrierOrderId = $answer['order']['id'] ?? '';

        if ($carrierOrderId === '' && !$isEslUnloadingDelivery) {
            return null;
        }

        if ($carrierOrderId === '') {
            $value = '<span style="color:#9a9a9a">' . Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_INFO_NOT_UNLOADED') . '</span>';
        } else {
            // Номер ТК (state.number) - тот, что видит менеджер в ЛК перевозчика; order.id
            // у части служб (СДЭК) - внутренний uuid, показываем его, только пока номера нет.
            $trackNumber = (string)($answer['state']['number'] ?? '');
            $parts = array(Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_INFO_UNLOADED', array(
                '#ID#' => htmlspecialcharsbx($trackNumber !== '' ? $trackNumber : (string)$carrierOrderId),
            )));
            if (!empty($answer['state']['status']['description'])) {
                $parts[] = htmlspecialcharsbx((string)$answer['state']['status']['description']);
            }
            if (!empty($shippingMethods['pending_confirmation'])) {
                $parts[] = Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_INFO_PENDING');
            }
            $value = '<span style="color:#3f8f1f;font-weight:bold">' . implode(', ', $parts) . '</span>';
        }

        $rows = array(
            array(
                'TITLE' => Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_INFO_TITLE'),
                'VALUE' => $value,
                'ID' => 'esl_unloading_info',
            ),
        );

        // Агент перестал опрашивать статус заказа (см. UnloadingHandler::MAX_FAILED_POLLS) -
        // пункта "Выгрузить заказ" у выгруженного заказа нет, поэтому без этой строки менеджер
        // не узнает, что статус больше не обновляется, и не сможет выгрузить заказ заново.
        $pollingBan = $carrierOrderId !== '' ? UnloadingHandler::getPollingBan($order->getId()) : null;
        if ($pollingBan !== null) {
            $dialogTitle = Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_SYNC_TITLE');
            $onclick = "(new BX.CAdminDialog({"
                . "'title': '" . \CUtil::JSEscape($dialogTitle) . "',"
                . "'content_url': '/bitrix/admin/eshoplogistic_delivery_clearstatus.php?elementId=" . (int)$order->getId() . "',"
                . "'draggable': true, 'resizable': true, 'width': 600, 'height': 300"
                . "})).Show(); return false;";
            $rows[] = array(
                'TITLE' => $dialogTitle . ':',
                'VALUE' => '<span style="color:#c0392b">'
                    . Loc::getMessage($pollingBan['credentials']
                        ? 'ESHOP_LOGISTIC_UNLOADING_SYNC_DISABLED_CREDENTIALS'
                        : 'ESHOP_LOGISTIC_UNLOADING_SYNC_DISABLED_NOT_FOUND')
                    . '</span><br><a href="#" onclick="' . htmlspecialcharsbx($onclick) . '">'
                    . Loc::getMessage($pollingBan['credentials']
                        ? 'ESHOP_LOGISTIC_UNLOADING_SYNC_RESUME'
                        : 'ESHOP_LOGISTIC_UNLOADING_SYNC_RESET')
                    . '</a>',
                'ID' => 'esl_sync_info',
            );
        }

        // Автовыгрузка (Agent\AutoExportHandler): пока заказ не выгружен - в очереди он, ошибка
        // или почему пропущен; выгруженный - пока ТК не подтвердила заказ. При ошибке -
        // "Повторить": заказ снова встаёт в очередь.
        $autoExport = AutoExportHandler::getState($order->getId());
        if ($autoExport && ($carrierOrderId === '' || $autoExport['STATE'] === AutoExportTable::STATE_CHECKING)
            && $autoExport['STATE'] !== AutoExportTable::STATE_DONE) {
            $state = (string)$autoExport['STATE'];
            $color = $state === AutoExportTable::STATE_ERROR ? '#c0392b' : '#9a9a9a';
            $value = '<span style="color:' . $color . '">';
            $nextTry = $autoExport['NEXT_TRY_AT'] ?? null;
            $nextTryText = $nextTry instanceof \Bitrix\Main\Type\DateTime
                ? htmlspecialcharsbx(FormatDate(
                    date('Y-m-d', $nextTry->getTimestamp()) === date('Y-m-d') ? 'H:i' : 'd.m.Y H:i',
                    $nextTry->getTimestamp()
                ))
                : '';
            if ($state === AutoExportTable::STATE_QUEUED && $nextTryText !== '' && $nextTry->getTimestamp() > time() + 60) {
                // Задержка перед выгрузкой (или повтор после блокировки) - когда уйдёт
                $value .= Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_AUTO_QUEUED_AT', array('#TIME#' => $nextTryText));
            } elseif ($state === AutoExportTable::STATE_CHECKING && $nextTryText !== '') {
                $value .= Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_AUTO_CHECKING_AT', array('#TIME#' => $nextTryText));
            } else {
                $value .= Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_AUTO_' . strtoupper($state));
            }
            if ((string)$autoExport['ERROR'] !== '' && $state !== AutoExportTable::STATE_PROCESSING) {
                $value .= ' ' . htmlspecialcharsbx((string)$autoExport['ERROR']);
            }
            $value .= '</span>';
            if ($state === AutoExportTable::STATE_ERROR) {
                $onclick = "BX.ajax.runAction('eshoplogistic:delivery.api.ajaxhandler.autoExportRetry', {data: {orderId: " . (int)$order->getId() . "}})"
                    . ".then(function () { location.reload(); }, function () { alert('" . \CUtil::JSEscape(Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_AUTO_RETRY_FAILED')) . "'); });"
                    . " return false;";
                $value .= '<br><a href="#" onclick="' . htmlspecialcharsbx($onclick) . '">'
                    . Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_AUTO_RETRY') . '</a>';
            }
            $rows[] = array(
                'TITLE' => Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_AUTO_TITLE'),
                'VALUE' => $value,
                'ID' => 'esl_auto_export_info',
            );
        }

        return new EventResult(EventResult::SUCCESS, $rows, 'sale');
    }

    /** Службы, у которых номер/трек-код приходят не сразу при создании заказа, а с задержкой,
     * поэтому после создания их нужно опрашивать повторно (action=get).
     * attempts   - сколько раз запрашивать статус
     * firstDelay - пауза перед первым запросом, сек.
     * retryDelay - пауза перед последующими попытками, сек.
     */
    private $pollAfterCreate = array(
        'sdek'  => array('attempts' => 1, 'firstDelay' => 3, 'retryDelay' => 3),
        // ПЭК: два запроса (3 с + 2 с) укладываются в окно синхронного AJAX; не дождались -
        // заявка остаётся "ожидает подтверждения", трек подхватит агент (как в WP 3.2.06).
        'pecom' => array('attempts' => 2, 'firstDelay' => 3, 'retryDelay' => 2),
        // Байкал Сервис: необязательный follow-up за номером/статусом (WP 3.2.07).
        'baikal' => array('attempts' => 1, 'firstDelay' => 3, 'retryDelay' => 3),
        // DPD: так же один follow-up за номером/статусом, ошибки не откатывают выгрузку (WP 3.2.12).
        'dpd' => array('attempts' => 1, 'firstDelay' => 3, 'retryDelay' => 3),
    );

    public function params_delivery_init($data)
    {
        // Защита от гонки при двойном клике/повторной отправке формы выгрузки: без неё
        // два параллельных запроса на один и тот же заказ могли независимо уйти в API
        // с 'action' => 'create' и создать у ТК два разных отправления на один заказ.
        $orderId = (int)($data['order_id'] ?? 0);
        $lockName = 'esl_unload_order_' . $orderId;
        $connection = $orderId > 0 ? Application::getConnection() : null;

        if ($connection && !$connection->lock($lockName, 0)) {
            // error_code - для автовыгрузки (Agent\AutoExportHandler): заказ занят, повторить позже
            return ['errors' => ['request' => Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_ORDER_LOCKED')], 'error_code' => 'locked'];
        }

        try {

        // Заказ уже выгружен (в свойстве есть номер заказа у ТК) - второй create создал бы
        // у ТК дубль. Кнопка "Выгрузить заказ" для такого заказа скрыта, но форму можно
        // отправить повторно (вторая вкладка, кнопка "Назад", повтор POST). Перевыгрузка -
        // только после удаления у ТК или сброса данных выгрузки.
        $unloadedId = $orderId > 0 ? $this->getUnloadedCarrierOrderId($orderId) : '';
        if ($unloadedId !== '') {
            return ['errors' => ['request' => Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_ALREADY_UNLOADED', array('#ID#' => $unloadedId))], 'error_code' => 'already_unloaded'];
        }

        $defaultParamsCreate = $this->defaultFieldApiCreate($data);
        if ($defaultParamsCreate === false) {
            // Запрос не собран (нет службы, ключа API, неверные габариты и т.п.) - в API
            // не обращаемся: раньше false уходил в sendExport() и запрос шёл с одним ключом.
            return ['errors' => ['request' => $this->lastBuildError ?: Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_BUILD_FAILED')]];
        }

        $export = new Export();
        $result = $export->sendExport($defaultParamsCreate);

        if (empty($result)) {
            // Client::request() возвращает null при сетевом сбое или невалидном/пустом
            // ответе API (например, из-за неверного ключа) - без этого такой результат
            // молча принимался за успех выгрузки заказа перевозчику.
            $result = ['errors' => ['request' => 'Empty or invalid API response']];
        }

        // API отдаёт ошибки create-запроса в двух разных формах в зависимости от типа
        // сбоя: настоящая ошибка валидации полей - 'errors' в корне ответа (проверено
        // вживую), а общая ошибка выгрузки (в т.ч. фейковая, см. Config::API_FAKE_MODE=3)
        // - 'errors' внутри 'data'. Раньше проверялся только корень, поэтому такой ответ
        // (http_status 422) молча принимался за успешную выгрузку.
        if (!empty($result['data']['errors']) && !isset($result['errors'])) {
            $result['errors'] = $result['data']['errors'];
        }
        // ПЭК может вернуть отказ уже в ответе create - в state.errors.
        if (($data['delivery_id'] ?? '') === 'pecom' && !empty($result['data']['state']['errors']) && !isset($result['errors'])) {
            $result['errors'] = $result['data']['state']['errors'];
        }

        if (!isset($result['errors'])) {
            if(!isset($data['order_id']))
                return false;

            $orderId = $data['order_id'];
            $deliveryId = $data['delivery_id'];

            // СДЭК: create возвращает внутренний uuid заказа (data.order.id), номер СДЭК
            // (state.number) приходит позже, во втором запросе get по этому uuid. "Успех" без
            // uuid - сбой ответа: get отправить не по чему, а сохранённый ответ выглядел бы
            // для менеджера успешной выгрузкой. В заказ ничего не пишем, сообщаем об ошибке.
            // Заказ у СДЭК при этом мог создаться - текст просит проверить кабинет ТК.
            if ($deliveryId === 'sdek' && (string)($result['data']['order']['id'] ?? '') === '') {
                Logger::error('UNLOADING_NO_ORDER_ID', Logger::pretty($result), $orderId);
                return ['errors' => ['request' => Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_NO_ORDER_ID')]];
            }

            $shippingMethods = $this->saveShippingMethodsAnswer($orderId, $result['data'] ?? null);

            if ($this->lastSaveError !== null) {
                // Заказ у ТК уже создан - сообщаем об этом явно, иначе пользователь
                // увидит в заказе "Выгрузить заказ" и выгрузит его в ТК второй раз.
                return ['errors' => ['save' => Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_SAVE_FAILED', array(
                    '#ID#' => $result['data']['order']['id'] ?? '-',
                    '#ERROR#' => $this->lastSaveError,
                ))]];
            }

            if (!isset($shippingMethods['answer']['order']['id'])) {
                // Без order.id заказ не считается выгруженным, поэтому статус "после выгрузки"
                // не ставим. Отложенный номер (СДЭК state.number, подтверждение ПЭК, Байкал,
                // DPD) сюда не попадает: там order.id есть, и статус ставится ниже.
                return $result;
            }

            $trackOrderId = $shippingMethods['answer']['order']['id'];
            // Остальные ТК - один best-effort get через 3 с (как в WP 3.2.15 и МС): номер и
            // трек у части служб (почта, Деловые линии и др.) появляются не сразу при создании.
            $poll = $this->pollAfterCreate[$deliveryId] ?? array('attempts' => 1, 'firstDelay' => 3, 'retryDelay' => 3);
            if ($deliveryId === 'pecom') {
                // Флаг ставим до опроса: таймаут PHP во время ожидания не должен оставить
                // заказ "выгруженным" без признака, что подтверждение ТК ещё не получено.
                $this->setPendingConfirmation($orderId, true);
            }
            $resultGet = $this->pollExportStatus($deliveryId, $trackOrderId, $poll['attempts'], $poll['firstDelay'], $poll['retryDelay']);

            $hasError = isset($resultGet['errors']) || !empty($resultGet['data']['state']['errors'])
                || (in_array($deliveryId, ['baikal', 'dpd'], true) && !empty($resultGet['data']['errors']));
            $hasNumber = isset($resultGet['data']['state']['number']);

            if ($deliveryId === 'sdek') {
                if ($hasError) {
                    // СДЭК принимает create() сразу ("accepted"), а валидирует заказ
                    // асинхронно: ошибка в get-ответе (например "выбранный тариф
                    // недоступен", http 422) означает, что ТК заказ отклонила и в ЛК его
                    // нет. Сохранённый выше ответ create() откатываем - иначе меню заказа
                    // считает его выгруженным и не даёт выгрузить заново после исправления.
                    $this->saveShippingMethodsAnswer($orderId, null);
                    if (!empty($resultGet['data']['state']['errors'])) {
                        $resultGet['errors'] = $resultGet['data']['state']['errors'];
                    }
                    return $resultGet;
                }

                if (!$hasNumber) {
                    // Как в МС (UnloadingOrder::unloadingInit): заказ у СДЭК создан, номер
                    // просто ещё не присвоен - это успешная выгрузка, а не ошибка. Раньше
                    // менеджер видел ошибку при уже выгруженном заказе и мог выгрузить его
                    // повторно. Номер подтянет "Проверить статус" или агент UnloadingHandler.
                    if (self::isExportConfirmed($resultGet['data'] ?? null)) {
                        $this->saveShippingMethodsAnswer($orderId, $resultGet['data']);
                    }
                    $this->applyAfterExportStatus($orderId);
                    return $result;
                }

                // Ответ create() содержит только внутренний uuid, номер СДЭК (по которому
                // заказ ищут в ЛК) приходит в get - сохраняем и его. Не удалось - не страшно:
                // uuid из create() уже записан, выгрузка при этом успешна.
                $this->saveShippingMethodsAnswer($orderId, $resultGet['data']);
                $this->applyAfterExportStatus($orderId);

                return $result;
            }

            // ПЭК отклонил заявку при асинхронной проверке - в ЛК её нет, откатываем
            // сохранённый ответ create(), чтобы заказ можно было выгрузить заново.
            if ($deliveryId === 'pecom' && !empty($resultGet['data']['state']['errors'])) {
                $this->saveShippingMethodsAnswer($orderId, null);
                $this->setPendingConfirmation($orderId, false);
                $resultGet['errors'] = $resultGet['data']['state']['errors'];
                return $resultGet;
            }

            // Остальные службы из pollAfterCreate (pecom, baikal): если трек/статус так и
            // не пришёл - это не ошибка, а асинхронное подтверждение на стороне ТК. У ПЭК
            // заказ остаётся с флагом "ожидает подтверждения" до следующей проверки статуса
            // (вручную либо агентом UnloadingHandler).
            if (!$hasError && self::isExportConfirmed($resultGet['data'] ?? null)) {
                if ($deliveryId === 'pecom') {
                    $this->setPendingConfirmation($orderId, false);
                }
                $this->saveShippingMethodsAnswer($orderId, $resultGet['data']);
            }
            $this->applyAfterExportStatus($orderId);
        }

        return $result;
        } finally {
            if ($connection) {
                $connection->unlock($lockName);
            }
        }
    }

    private function applyAfterExportStatus(int $orderId): void
    {
        $status = Option::get(Config::MODULE_ID, 'after-unloading-status');
        if ($status === '') {
            return;
        }
        $order = Sale\Order::load($orderId);
        if (!$order || $order->getField('STATUS_ID') === $status) {
            return;
        }

        $result = $order->setField('STATUS_ID', $status);
        if ($result->isSuccess()) {
            $result = $order->save();
        }
        if (!$result->isSuccess()) {
            Logger::log(
                'AFTER_EXPORT_STATUS',
                Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_STATUS_ERR') . ' ' . htmlspecialcharsbx(implode(' ', $result->getErrorMessages())),
                \CEventLog::SEVERITY_ERROR,
                $orderId
            );
        }
    }

    /** Сохраняет ответ ТК (create/get) в свойство заказа ESHOPLOGISTIC_SHIPPING_METHODS.answer
     * @param int $orderId
     * @param mixed $answerData
     * @return array текущее содержимое свойства после сохранения
     */
    private function saveShippingMethodsAnswer($orderId, $answerData)
    {
        // Ядро (Sale\Internals\OrderPropsTable::validateValue) жёстко ограничивает значение
        // любого свойства заказа 500 символами, независимо от MAXLENGTH в настройках, и
        // сообщает об этом лишь warning'ом: save() "успешен", а значение не записано.
        // Полный ответ create() (у СДЭК - точно) длиннее, поэтому заказ у ТК создавался,
        // а в админке выглядел невыгруженным - без печати/удаления и с кнопкой "Выгрузить
        // заказ" для повторной (дублирующей) выгрузки. Храним только нужные поля и
        // сверяем записанное с БД.
        $this->lastSaveError = null;
        $shippingMethods = array();
        $isPropertyFound = false;

        $order = Sale\Order::load($orderId);
        if (!$order) {
            $this->lastSaveError = 'Order #' . $orderId . ' not found';
        } else {
            $propertyCollection = $order->getPropertyCollection();
            foreach ($propertyCollection as $propertyItem) {
                if ($propertyItem->getField("CODE") == 'ESHOPLOGISTIC_SHIPPING_METHODS') {
                    $isPropertyFound = true;
                    $propertyCodeValue = $propertyItem->getValue();
                    if ($propertyCodeValue) {
                        $shippingMethods = json_decode($propertyCodeValue, true) ?: array();
                    }
                    $answer = self::compactAnswer($answerData);
                    // Ответ get (опрос после create, см. pollAfterCreate) может не содержать
                    // order.id - не теряем номер заказа у ТК, сохранённый из ответа create.
                    if (is_array($answer) && !isset($answer['order']['id']) && isset($shippingMethods['answer']['order']['id'])) {
                        $answer['order']['id'] = $shippingMethods['answer']['order']['id'];
                    }
                    $shippingMethods['answer'] = $answer;
                    $newValue = json_encode($shippingMethods, JSON_UNESCAPED_UNICODE);
                    $propertyItem->setValue($newValue);
                    $saveResult = $order->save();

                    $savedRow = Sale\Internals\OrderPropsValueTable::getList(array(
                        'filter' => array('=ORDER_ID' => $orderId, '=CODE' => 'ESHOPLOGISTIC_SHIPPING_METHODS'),
                        'select' => array('VALUE'),
                    ))->fetch();
                    if (!$saveResult->isSuccess() || !$savedRow || (string)$savedRow['VALUE'] !== $newValue) {
                        $messages = array_merge($saveResult->getErrorMessages(), $saveResult->getWarningMessages());
                        $this->lastSaveError = $messages ? implode('; ', $messages) : 'order property was not saved';
                    }
                }
            }
            if (!$isPropertyFound) {
                $this->lastSaveError = Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_PROPERTY_MISSING');
            }
        }

        if ($this->lastSaveError !== null) {
            Logger::log('UNLOADING_SAVE_FAILED', $this->lastSaveError, \CEventLog::SEVERITY_ERROR, $orderId);
        } else {
            $trackNumber = (string)($shippingMethods['answer']['state']['number'] ?? '');
            if ($trackNumber !== '') {
                self::syncShipmentTracking($orderId, $trackNumber);
            }
        }

        return $shippingMethods;
    }

    /** Номер ТК (state.number) - в стандартное поле отгрузки "Идентификатор отправления"
     * (TRACKING_NUMBER): его видно в блоке "Отгрузка" заказа, покупателю в личном кабинете,
     * доступен почтовым шаблонам. Отдельным сохранением, после записи ответа ТК: отказ
     * сохранить отгрузку не должен выглядеть как неудачная выгрузка.
     * @param int $orderId
     * @param string $trackNumber новый номер; '' - очистить
     * @param string $onlyIfEquals очищать/менять только поле с этим значением ('' - любое)
     */
    private static function syncShipmentTracking($orderId, $trackNumber, $onlyIfEquals = '')
    {
        $order = Sale\Order::load($orderId);
        if (!$order) {
            return;
        }
        $isChanged = false;
        foreach ($order->getShipmentCollection() as $shipment) {
            /** @var Sale\Shipment $shipment */
            if ($shipment->isSystem()) {
                continue;
            }
            $delivery = $shipment->getDelivery();
            if (!$delivery || strpos((string)$delivery->getCode(), Config::DELIVERY_CODE . ':') !== 0) {
                continue;
            }
            $current = (string)$shipment->getField('TRACKING_NUMBER');
            if ($current === $trackNumber || ($onlyIfEquals !== '' && $current !== $onlyIfEquals)) {
                continue;
            }
            $shipment->setField('TRACKING_NUMBER', $trackNumber);
            $isChanged = true;
        }
        if (!$isChanged) {
            return;
        }
        $result = $order->save();
        if (!$result->isSuccess()) {
            Logger::log('UNLOADING_TRACKING_SAVE_FAILED', implode('; ', $result->getErrorMessages()), \CEventLog::SEVERITY_WARNING, $orderId);
        }
    }

    /** Оставляет из ответа ТК только поля, которые модуль читает потом из свойства заказа
     * (номер заказа у ТК, трек, статус) - см. лимит 500 символов в saveShippingMethodsAnswer().
     * @param mixed $answerData
     * @return mixed
     */
    private static function compactAnswer($answerData)
    {
        if (!is_array($answerData)) {
            return $answerData;
        }

        $compact = array();
        if (isset($answerData['order']['id'])) {
            $compact['order']['id'] = $answerData['order']['id'];
        }
        if (isset($answerData['state']['number'])) {
            $compact['state']['number'] = $answerData['state']['number'];
        }
        if (isset($answerData['state']['status']['code'])) {
            $compact['state']['status']['code'] = $answerData['state']['status']['code'];
        }
        if (isset($answerData['state']['status']['description'])) {
            $compact['state']['status']['description'] = mb_substr((string)$answerData['state']['status']['description'], 0, 100);
        }

        return $compact ?: null;
    }

    /** Ставит/снимает флаг "ожидает подтверждения от ТК" в том же свойстве заказа.
     * @param int $orderId
     * @param bool $value
     */
    private function setPendingConfirmation($orderId, $value)
    {
        $order = Sale\Order::load($orderId);
        $propertyCollection = $order->getPropertyCollection();
        foreach ($propertyCollection as $propertyItem) {
            if ($propertyItem->getField("CODE") == 'ESHOPLOGISTIC_SHIPPING_METHODS') {
                $propertyCodeValue = $propertyItem->getValue();
                $shippingMethods = $propertyCodeValue ? (json_decode($propertyCodeValue, true) ?: array()) : array();
                if ($value) {
                    $shippingMethods['pending_confirmation'] = true;
                } else {
                    unset($shippingMethods['pending_confirmation']);
                }
                $propertyItem->setValue(json_encode($shippingMethods, JSON_UNESCAPED_UNICODE));
                $order->save();
            }
        }
    }

    /** @param int $orderId */
    public function clearPendingConfirmation($orderId)
    {
        $this->setPendingConfirmation($orderId, false);
    }

    /** @param int $orderId
     * @return bool
     */
    public function getPendingConfirmation($orderId)
    {
        $order = Sale\Order::load($orderId);
        if (!$order) {
            return false;
        }

        $propertyCollection = $order->getPropertyCollection();
        foreach ($propertyCollection as $propertyItem) {
            if ($propertyItem->getField("CODE") == 'ESHOPLOGISTIC_SHIPPING_METHODS') {
                $propertyCodeValue = $propertyItem->getValue();
                if ($propertyCodeValue) {
                    $shippingMethods = json_decode($propertyCodeValue, true);
                    return !empty($shippingMethods['pending_confirmation']);
                }
            }
        }

        return false;
    }

    /** Подтвердила ли ТК заявку: в ответе get есть код статуса или номер/трек.
     * @param mixed $data
     * @return bool
     */
    /** Номер заказа у ТК, если заказ уже выгружен (answer.order.id в свойстве), иначе ''.
     * @param int $orderId
     * @return string
     */
    public function getUnloadedCarrierOrderId($orderId)
    {
        $order = Sale\Order::load($orderId);
        if (!$order) {
            return '';
        }
        foreach ($order->getPropertyCollection() as $propertyItem) {
            if ($propertyItem->getField("CODE") == 'ESHOPLOGISTIC_SHIPPING_METHODS' && $propertyItem->getValue()) {
                $shippingMethods = json_decode($propertyItem->getValue(), true);
                $answer = is_array($shippingMethods) ? ($shippingMethods['answer'] ?? null) : null;
                if (is_array($answer) && isset($answer['order']['id']) && (string)$answer['order']['id'] !== '') {
                    return (string)($answer['state']['number'] ?? $answer['order']['id']);
                }
            }
        }
        return '';
    }

    /** Габариты места «Д*Ш*В» (см): три положительных числа через *, x или х, дробная часть
     * через точку или запятую. Возвращает нормализованную строку «Д*Ш*В» или null.
     * @param string $value
     * @return string|null
     */
    public static function normalizePlaceDimensions($value)
    {
        $parts = preg_split('/\s*[*xхXХ\x{00D7}]\s*/u', trim((string)$value));
        if (!is_array($parts) || count($parts) !== 3) {
            return null;
        }
        foreach ($parts as &$part) {
            $part = str_replace(',', '.', $part);
            if (!preg_match('/^\d+(\.\d+)?$/', $part) || (float)$part <= 0) {
                return null;
            }
        }
        unset($part);
        return implode('*', $parts);
    }

    public static function isExportConfirmed($data)
    {
        // Ошибки могут прийти и в data.errors (например, у DPD) - такой ответ не подтверждение.
        return is_array($data) && empty($data['state']['errors']) && empty($data['errors'])
            && (!empty($data['state']['status']['code']) || !empty($data['state']['number']));
    }

    /** Сохраняет ответ get (статус/номер у ТК), полученный агентом опроса статусов.
     * @param int $orderId
     * @param array $data
     */
    public function saveStatusAnswer($orderId, array $data)
    {
        if (!self::isExportConfirmed($data)) {
            return;
        }
        $this->saveShippingMethodsAnswer($orderId, $data);
    }

    /** Опрашивает статус заказа у ТК (action=get) с повторами - номер/трек у части служб
     * появляются не сразу при создании.
     * @param string $service
     * @param string|int $orderId идентификатор заказа в системе ТК (не ID заказа сайта)
     * @param int $attempts
     * @param int $firstDelay
     * @param int $retryDelay
     * @return array|null последний ответ Export::sendExport()
     */
    private function pollExportStatus($service, $orderId, $attempts, $firstDelay, $retryDelay)
    {
        $apiKey = Option::get(Config::MODULE_ID, 'api_key');
        $export = new Export();
        $resultGet = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            sleep($attempt === 1 ? $firstDelay : $retryDelay);

            $resultGet = $export->sendExport(array(
                'key' => $apiKey,
                'action' => 'get',
                'order_id' => $orderId,
                'service' => $service,
                'fake' => Config::API_FAKE_MODE,
            ));

            if (!empty($resultGet['data']['state']['errors'])) {
                break;
            }
            $hasError = isset($resultGet['errors']);
            if (!$hasError && isset($resultGet['data']) && ($service !== 'pecom' || self::isExportConfirmed($resultGet['data']))) {
                break;
            }
        }

        return $resultGet;
    }

    private function defaultFieldApiCreate($data)
    {
        $this->lastBuildError = null;

        if (empty($data['delivery_id'])) {
            $this->lastBuildError = Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_NO_SERVICE');
            return false;
        }

        $apiKey = Option::get(Config::MODULE_ID, 'api_key');

        if (empty($apiKey)) {
            $this->lastBuildError = Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_NO_API_KEY');
            return false;
        }

        $deliveryId = $data['delivery_id'];
        if (isset($data['fulfillment']))
            $deliveryId = 'pochtalion';

        $vatRate = $data['delivery-vat_rate'] ?? -1;
        $cost = $data['esl-unload-price'];
        $takePayment = Config::isCarrierFeatureEnabled('take_payment', $deliveryId)
            && ($data['payment_type'] ?? '') === 'already_paid'
            && !empty($data['delivery']['take_payment']);
        $customCost = $data['delivery']['delivery-custom-cost'] ?? '';
        if ($takePayment && $customCost !== '') {
            $vatRate = Option::get(Config::MODULE_ID, 'cost-custom-delivery-' . $deliveryId, $vatRate);
            $cost = $customCost;
        }
        unset($data['delivery']['delivery-custom-cost'], $data['delivery']['take_payment']);
        // delivery.take_payment - флаг API "оплата с получателя за доставку" (без него, например,
        // 5Post регистрирует предоплаченный заказ с нулевой суммой). Формат как в WP 3.2.15:
        // 5Post/Яндекс/DPD - строка "1" только при включённом флаге, остальные - bool всегда.
        if (Config::isCarrierFeatureEnabled('take_payment', $deliveryId)) {
            if (in_array($deliveryId, array('fivepost', 'yandex', 'dpd'), true)) {
                if ($takePayment) {
                    $data['delivery']['take_payment'] = '1';
                }
            } else {
                $data['delivery']['take_payment'] = $takePayment;
            }
        }

        // 5Post работает только с забором груза, код склада отправителя (поле формы
        // platform_id, настройка platform_id-fivepost) уходит в location_from.terminal (WP 3.2.15).
        if ($deliveryId === 'fivepost') {
            $data['pick_up'] = '1';
        }

        // Деловые линии: имя/телефон отправителя на форме - это контактное лицо
        // контрагента (sender[counteragent]), отдельных полей sender-name/phone там нет.
        if ($deliveryId === 'delline') {
            $data['sender-name'] = $data['sender']['counteragent']['contact'] ?? $data['sender-name'] ?? Option::get(Config::MODULE_ID, 'sender-name');
            $data['sender-phone'] = $data['sender']['counteragent']['phone'] ?? $data['sender-phone'] ?? Option::get(Config::MODULE_ID, 'sender-phone');
            $data['comment'] = $data['comment'] ?? Option::get(Config::MODULE_ID, 'order-comment-delline');
        }

        $defaultFields = array(
            'key' => $apiKey, //Ключ доступа
            'action' => 'create', //Значение: create
            'cms' => 'bitrix',
            'service' => $deliveryId,
            // Тестовый режим - см. Config::API_FAKE_MODE (портировано из МойСклад,
            // AppConfig->appFake): API сам подменяет ответ, не обращаясь к реальной ТК.
            'fake' => Config::API_FAKE_MODE,
            'order' => array(
                'id' => $data['order_id'], //Идентификатор заказа на сайте.
                'comment' => $data['comment'] ?? '',
            ),
            'receiver' => array( //Данные получателя
                'name' => $data['receiver-name'] ?? '',
                'phone' => $data['receiver-phone'],
                'email' => $data['receiver-email'] ?? '',
            ),
            'sender' => array( //Данные отправителя
                'name' => $data['sender-name'] ?? '',
                'phone' => $data['sender-phone'] ?? '',
                'email' => $data['sender-email'] ?? '',
            ),
            'delivery' => array(
                'type' => $data['delivery_type'],
                'location_from' => array( //Адрес отправителя (при заборе груза от отправителя)
                    'pick_up' => $data['pick_up'] == '1', //Забор груза от отправителя
                ),
                'payment' => $data['payment_type'],
                'vat_rate' => $vatRate, //Значение ставки НДС на доставку
                'cost' => $cost, //Стоимость доставки, рубли.
                'location_to' => array(),
            ),
        );

        if ($data['pick_up'] == '1') {
            $defaultFields['delivery']['location_from']['address'] = array( //Адрес забора груза Обязательно, если delivery.location_from.pick_up === true
                'region' => $data['sender-region'], //Регион. Например: Московская область
                'city' => $data['sender-city'],
                'street' => $data['sender-street'],
                'house' => $data['sender-house'],
                'room' => $data['sender-room'],
            );
        }
        if ($data['pick_up'] == '0') {
            $defaultFields['delivery']['location_from']['terminal'] = $data['sender-terminal'];//Идентификатор пункта приёма груза Обязательно, если delivery.location_from.pick_up === false

        }
        if ($deliveryId === 'fivepost') {
            $defaultFields['delivery']['location_from']['terminal'] = (string)($data['platform_id'] ?? Option::get(Config::MODULE_ID, 'platform_id-fivepost'));
            unset($data['platform_id']);
        }

        $defaultFields['delivery']['location_to'] = array(
            'address' => array(
                'region' => $data['receiver-region'],
                'city' => $data['receiver-city'],
                'street' => $data['receiver-street'],
                'house' => $data['receiver-house'],
                'room' => $data['receiver-room'],
            ),
        );

        if (!empty($data['receiver-district'])) {
            $defaultFields['delivery']['location_to']['address']['district'] = $data['receiver-district'];
        }
        if (!empty($data['delivery-location_to-city_fias'])) {
            $defaultFields['delivery']['location_to']['address']['city_fias'] = $data['delivery-location_to-city_fias'];
        }

        if ($data['delivery_type'] === 'terminal') {
            $defaultFields['delivery']['location_to']['terminal'] = $data['terminal-code'];
        }

        if (isset($data['products'])) {
            // Если в настройках ТК включена «нулевая объявленная стоимость по умолчанию»,
            // передаём declared_price = 0 по каждому месту (иначе объявленная стоимость ТК
            // берёт из price места, что не всегда нужно для деклараций малой ценности).
            // Яндекс.Доставка не допускает нулевую объявленную стоимость (WP 3.2.15) - даже
            // если настройка сохранена раньше.
            $priceNull = $deliveryId !== 'yandex'
                && Config::isCarrierFeatureEnabled('type_price_null', $deliveryId)
                && Option::get(Config::MODULE_ID, 'type-price-null-' . $deliveryId) == 'Y';
            // Ставка НДС по месту по умолчанию - та же настройка ТК, что и для delivery.vat_rate.
            $defaultPlaceVatRate = Option::get(Config::MODULE_ID, 'cost-custom-delivery-' . $deliveryId, -1);

            foreach ($data['products'] as $item) {
                if (!is_array($item))
                    continue;

                // Строка, добавленная кнопкой "Добавить место", приходит без ID товара - её
                // не пропускаем (раньше такое место молча выпадало из запроса), а подставляем
                // заглушку, как в МС/WP: пустой article роняет запрос на стороне ТК.
                $article = trim((string)($item['product_id'] ?? ''));
                if ($article === '') {
                    $article = uniqid('esl_');
                }

                $place = array(
                    'article' => $article,
                    'name' => $item['name'] ?? '',
                    'count' => $item['quantity'] ?? 1,
                    'price' => $item['price'] ?? 0, // цена за единицу товара (не итог по позиции)
                    'weight' => $item['weight'] ?? 0, //Вес, в кг.
                    'dimensions' => ($item['length'] ?? 0) . '*' . ($item['width'] ?? 0) . '*' . ($item['height'] ?? 0), //Габариты. Формат: строка вида «Д*Ш*В», в сантиметрах. Например: 15*25*10
                    'vat_rate' => $item['vat'] ?? $defaultPlaceVatRate, //Значение ставки НДС Возможные варианты:0, 10, 20, -1 (без НДС)
                );

                if ($priceNull) {
                    $place['declared_price'] = 0;
                }

                $defaultFields['places'][] = $place;
            }
        }

        if (isset($data['order']) && $data['order']) {
            foreach ($data['order'] as $key => $value){
                $defaultFields['order'][$key] = $value;
            }
        }

        $exportFields = new ExportFileds();
        $exportFields = $exportFields->sendExportFields($data['delivery_id']);
        foreach ($exportFields as $key => $value) {
            if (isset($data[$key])){
                // Глубокий merge вместо array_merge: плоский merge затирал бы вложенный массив
                // целиком (например order[combine_places]), теряя часть уже заполненных базовых полей.
                $defaultFields[$key] = self::mergeFieldsDeep($defaultFields[$key] ?? [], $data[$key]);
            }
        }

        if ($deliveryId === 'pecom') {
            $identity = $defaultFields['sender']['identity'] ?? [];
            // Older versions submitted the entity and document under org_type and type.
            if (isset($identity['org_type'])) {
                $identity['document_type'] = $identity['type'] ?? '';
                $identity['type'] = $identity['org_type'];
                unset($identity['org_type']);
            }
            $senderType = (string)($identity['type'] ?? '');
            if ($senderType === '3') {
                // Физлицо: реквизиты организации не передаём (WP 3.2.10).
                unset($defaultFields['sender']['requisites']);
                if (isset($data['sender']['name'])) {
                    // The carrier expects patronymic in last_name and surname in patronymic.
                    $identity['first_name'] = $defaultFields['sender']['name'];
                    $identity['last_name'] = $defaultFields['sender']['patronymic'] ?? '';
                    $identity['patronymic'] = $defaultFields['sender']['last_name'] ?? '';
                }
            } elseif (in_array($senderType, ['1', '2'], true)) {
                // Юрлицо/ИП: из identity остаётся только тип, документ и ФИО физлица не
                // передаются, имя отправителя - контактное лицо (WP 3.2.10).
                $identity = array_intersect_key($identity, ['type' => true]);
                $defaultFields['sender']['name'] = (string)($data['sender-name'] ?? '');
                unset($defaultFields['sender']['last_name'], $defaultFields['sender']['patronymic']);
            }
            if ($identity) {
                $defaultFields['sender']['identity'] = $identity;
            }

            // Юрлицо/ИП: наименование компании получателя передаётся в receiver.name.
            $receiverCompany = trim((string)($defaultFields['receiver']['company'] ?? ''));
            unset($defaultFields['receiver']['company'], $defaultFields['receiver']['requisites']['kpp']);
            if ((string)($defaultFields['receiver']['identity']['type'] ?? '') !== '3' && $receiverCompany !== '') {
                $defaultFields['receiver']['name'] = $receiverCompany;
            }
            $defaultFields['order']['content'] = Option::get(Config::MODULE_ID, 'order-content-pecom');
        }

        if ($deliveryId === 'delline') {
            $defaultFields = self::prepareDellineFields($defaultFields, $data);
        }

        if ($deliveryId === 'baikal') {
            $defaultFields = self::prepareBaikalFields($defaultFields, $data);
        }

        if ($deliveryId === 'integral') {
            $variant = $defaultFields['delivery']['variant'] ?? Option::get(Config::MODULE_ID, 'delivery-variant-integral');
            $defaultFields['delivery']['variant'] = isset(ExportFileds::integralVariants()[$variant]) ? $variant : 'sdek';
        }

        $combine = $data['order']['combine_places'] ?? [];
        if (Config::isCarrierFeatureEnabled('combine_places', $deliveryId) && !empty($combine['apply'])) {
            $defaultFields['order']['combine_places'] = ['apply' => true];
            foreach ($deliveryId === 'magnit' ? ['dimensions', 'weight'] : ['dimensions'] as $field) {
                if (isset($combine[$field]) && trim((string)$combine[$field]) !== '') {
                    $value = trim((string)$combine[$field]);
                    if ($field === 'dimensions') {
                        $value = self::normalizePlaceDimensions($value);
                        if ($value === null) {
                            $this->lastBuildError = Loc::getMessage('ESHOP_LOGISTIC_UNLOADING_COMBINE_DIMENSIONS_INVALID', array('#VALUE#' => $combine[$field]));
                            return false;
                        }
                    }
                    $defaultFields['order']['combine_places'][$field] = $value;
                }
            }
        } else {
            unset($defaultFields['order']['combine_places']);
        }

        if (isset($data['fulfillment']))
            $defaultFields['delivery']['variant'] = $data['delivery_id'];

        // Доп. услуги (упаковка, тепловой режим, опасный груз и т.п.) - чекбоксы/количества
        // с формы выгрузки заказа (вкладка "Дополнительные услуги"), поля complement[код].
        if (isset($data['complement']) && is_array($data['complement'])) {
            $defaultFields['complement'] = $data['complement'];
        }

        if (isset($data['sender-custom-order-id']) && $data['sender-custom-order-id'] !== '') {
            $defaultFields['order']['id'] = $data['sender-custom-order-id'];
        }

        if (isset($data['platform_id']) && $data['platform_id'] !== '') {
            $defaultFields['delivery']['location_from']['platform_id'] = $data['platform_id'];
        }

        $sellerName = Config::isCarrierFeatureEnabled('seller', $deliveryId) ? Option::get(Config::MODULE_ID, 'seller-name-' . $deliveryId, '') : '';
        $sellerPhone = Config::isCarrierFeatureEnabled('seller', $deliveryId) ? Option::get(Config::MODULE_ID, 'seller-phone-' . $deliveryId, '') : '';
        if ($sellerName !== '' || $sellerPhone !== '') {
            $defaultFields['seller'] = array(
                'name' => $sellerName,
                'phone' => $sellerPhone,
            );
        }

        // Точка доработки: обработчик события в проекте получает уже полностью собранный
        // запрос на выгрузку (places/receiver/sender/delivery и т.д.) и может поправить его
        // перед фактической отправкой ТК - например, если штатных настроек ТК не хватает.
        // См. Config::EVENT_BEFORE_EXPORT.
        $originalFields = $defaultFields;

        // 'order' - загруженный объект заказа сайта (не заказа ТК), чтобы обработчик мог
        // читать свойства/состав заказа, а не только плоские данные формы выгрузки ($data).
        $order = !empty($data['order_id']) ? Sale\Order::load($data['order_id']) : null;

        $event = new Event(Config::MODULE_ID, Config::EVENT_BEFORE_EXPORT, array(
            'order' => $order,
            'data' => $data,
            'fields' => $defaultFields,
        ));
        $event->send();
        foreach ($event->getResults() as $eventResult) {
            if ($eventResult->getType() !== EventResult::SUCCESS) continue;
            $modified = $eventResult->getParameters();
            if (isset($modified['fields'])) {
                $defaultFields = $modified['fields'];
            }
        }

        if ($defaultFields !== $originalFields) {
            // 'key' - токен доступа к API, в журнал событий не пишем
            $sanitizedBefore = $originalFields;
            $sanitizedAfter = $defaultFields;
            unset($sanitizedBefore['key'], $sanitizedAfter['key']);

            Logger::log(
                'EVENT_BEFORE_EXPORT',
                Logger::msg('ORDER_CARRIER', ['#ORDER_ID#' => $data['order_id'] ?? '', '#CARRIER#' => $data['delivery_id'] ?? '']) . '<br>'
                . Logger::msg('BEFORE') . '<br>' . Logger::pretty($sanitizedBefore) . '<br>'
                . Logger::msg('AFTER') . '<br>' . Logger::pretty($sanitizedAfter),
                \CEventLog::SEVERITY_INFO,
                $data['order_id'] ?? false
            );
        }

        return $defaultFields;
    }

    /**
     * Деловые линии (портировано из WP 3.2.08): отправитель - контрагент с контактным лицом,
     * заказчик перевозки - из настроек; получатель-физлицо передаёт документ, юрлицо/ИП - ИНН
     * (юрлицо - ещё и ОПФ в receiver.identity.type).
     * @param array $fields
     * @param array $data
     * @return array
     */
    /**
     * Деловые Линии принимают телефон контрагента только в виде +79XXXXXXXXX: приводим
     * 8XXXXXXXXXX / 7XXXXXXXXXX / 9XXXXXXXXX (с пробелами, скобками, дефисами) к +7XXXXXXXXXX.
     * Остальное (иностранные, неполные номера) передаём как есть - ошибку вернёт ТК.
     * @param string $phone
     * @return string
     */
    public static function dellinePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);
        if (strlen($digits) === 11 && ($digits[0] === '7' || $digits[0] === '8')) {
            return '+7' . substr($digits, 1);
        }
        if (strlen($digits) === 10 && $digits[0] === '9') {
            return '+7' . $digits;
        }

        return $phone;
    }

    private static function prepareDellineFields(array $fields, array $data): array
    {
        $sender = $fields['sender'] ?? [];
        unset($sender['counterparty'], $sender['requester']);
        $requester = (string)Option::get(Config::MODULE_ID, 'sender-uid-delline');
        if ($requester !== '') {
            $sender['requester'] = $requester;
        }

        $counteragentDefaults = [
            'form' => Option::get(Config::MODULE_ID, 'sender-counteragent-from-delline', ExportFileds::DELLINE_DEFAULT_SENDER_FORM),
            'name' => (string)Option::get(Config::MODULE_ID, 'sender-counteragent-name-delline'),
            'inn' => (string)Option::get(Config::MODULE_ID, 'sender-counteragent-inn-delline'),
            'contact' => (string)Option::get(Config::MODULE_ID, 'sender-name'),
            'phone' => (string)Option::get(Config::MODULE_ID, 'sender-phone'),
        ];
        $counteragent = array_replace(
            $counteragentDefaults,
            array_intersect_key((array)($sender['counteragent'] ?? []), $counteragentDefaults)
        );
        $counteragent['contact'] = (string)($data['sender-name'] ?? $counteragent['contact']);
        $counteragent['phone'] = self::dellinePhone((string)($data['sender-phone'] ?? $counteragent['phone']));
        unset($sender['counteragent']);
        if ($counteragent['name'] !== '' || $counteragent['inn'] !== '') {
            $sender['counteragent'] = $counteragent;
        }
        if (($fields['order']['payer'] ?? '') === 'third'
            && ($counteragentDefaults['name'] !== '' || $counteragentDefaults['inn'] !== '')) {
            $fields['third'] = $counteragentDefaults;
            $fields['third']['phone'] = self::dellinePhone($counteragentDefaults['phone']);
        }
        $fields['sender'] = $sender;

        $receiver = $fields['receiver'] ?? [];
        $legal = (string)($receiver['legal'] ?? '1');
        $identity = (array)($receiver['identity'] ?? []);
        $opf = (string)($identity['type'] ?? $receiver['type'] ?? '');
        unset($receiver['type']);
        $receiver['legal'] = $legal;
        if ($legal === '1') {
            unset($receiver['requisites']);
            $receiver['identity'] = ['type' => $legal] + array_intersect_key($identity, array_flip([
                'document_type', 'passport_series', 'passport_number',
            ]));
        } else {
            $receiver['identity'] = ['type' => $legal === '3' && $opf !== '' && $opf !== '0' ? $opf : $legal];
        }
        $fields['receiver'] = $receiver;

        return $fields;
    }

    /**
     * Байкал Сервис (портировано из WP 3.2.07): интервал забора фиксирован 09:00–18:00,
     * характер груза - из настроек, реквизиты получателя - только для выбранного типа.
     * @param array $fields
     * @param array $data
     * @return array
     */
    private static function prepareBaikalFields(array $fields, array $data): array
    {
        if ((string)($fields['sender']['email'] ?? '') === '') {
            $fields['sender']['email'] = (string)(Option::get(Config::MODULE_ID, 'sender-email-baikal') ?: Option::get(Config::MODULE_ID, 'sender-email'));
        }
        $senderLegal = (string)($fields['sender']['legal'] ?? '');
        if ($senderLegal === '2') {
            // Физлицо: ОПФ и реквизиты организации не передаются (как в МС).
            unset($fields['sender']['company'], $fields['sender']['identity']['type'], $fields['sender']['requisites']);
        } elseif ($senderLegal === '1') {
            // Юрлицо: документ физлица не передаётся.
            unset($fields['sender']['identity']['series'], $fields['sender']['identity']['number']);
        }
        if (isset($fields['sender']['identity']) && !$fields['sender']['identity']) {
            unset($fields['sender']['identity']);
        }

        $receiverType = (string)($fields['receiver']['identity']['type'] ?? '');
        // КПП есть только у организаций: ИП (9) его не передаёт (WP 3.2.11).
        if ($receiverType === '9') {
            unset($fields['receiver']['requisites']['kpp']);
        }
        if ($receiverType !== '1') {
            unset($fields['receiver']['identity']['passport_series'], $fields['receiver']['identity']['passport_number']);
        }
        if ($receiverType === '1' || $receiverType === '' || empty($fields['receiver']['requisites'])) {
            unset($fields['receiver']['requisites']);
        }
        if ($receiverType === '') {
            unset($fields['receiver']['identity']);
        }

        $fields['order']['content'] = (string)Option::get(Config::MODULE_ID, 'order-content-baikal');
        unset($fields['delivery']['produce_date']);

        if (($data['pick_up'] ?? '') == '1') {
            $fields['delivery']['location_from']['pick_up_data'] = [
                'date' => $data['delivery']['location_from']['pick_up_data']['date'] ?? '',
                'time_from' => '09:00',
                'time_to' => '18:00',
            ];
            $fields['delivery']['location_from']['comment'] = $data['delivery']['location_from']['comment']
                ?? (string)Option::get(Config::MODULE_ID, 'sender-pickup-comment-baikal');
        } else {
            unset($fields['delivery']['location_from']['pick_up_data'], $fields['delivery']['location_from']['comment']);
        }
        if (($data['delivery_type'] ?? '') !== 'door') {
            unset($fields['delivery']['location_to']['comment']);
        }

        return $fields;
    }

    /**
     * Рекурсивно сливает доп.поля службы доставки (ExportFileds) поверх базовых полей выгрузки.
     * @param array $base
     * @param array $overlay
     * @return array
     */
    private static function mergeFieldsDeep($base, $overlay)
    {
        foreach ($overlay as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key])) {
                $base[$key] = self::mergeFieldsDeep($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    public function infoOrder($id)
    {

        $order = Sale\Order::load($id);
        $shipmentCollection = $order->getShipmentCollection()->getNotSystemItems();
        $propertyCollection = $order->getPropertyCollection();
        $orderData = CSaleOrder::GetByID($id);

        foreach ($shipmentCollection as $shipment) {
            $orderShipping = array(
                'id' => $shipment->getField('DELIVERY_ID'),
                'name' => $orderData['DELIVERY_ID'],
                'title' => $shipment->getField('DELIVERY_NAME'),
                'total' => $shipment->getField('BASE_PRICE_DELIVERY'),
                'tax' => $shipment->getField('DISCOUNT_PRICE'),
            );
        }

        $shippingHelper = new ShippingHelper();
        $typeMethodTitle = $shippingHelper->getTypeMethod($orderShipping['name']);
        $nameCurrectDelivery = $shippingHelper->getSlugMethod($orderShipping['name']);

        foreach ($propertyCollection as $propertyItem) {
            $propertyCode = $propertyItem->getField("CODE");
            if ($propertyCode == 'ESHOPLOGISTIC_SHIPPING_METHODS') {
                $shippingMethods = $propertyItem->getValue();
                if ($shippingMethods) {
                    $shippingMethods = json_decode($shippingMethods, true);
                    if (isset($shippingMethods['answer']['order']['id']))
                        $id = $shippingMethods['answer']['order']['id'];
                }
            }
            $propertyCodeValue[$propertyCode] = $propertyItem->getValue();
        }

        $data = array(
            'action' => 'get',
            'order_id' => $id,
            'service' => $nameCurrectDelivery,
            'fake' => Config::API_FAKE_MODE,
        );
        $export = new Export();
        $result = $export->sendExport($data);

        return $result;
    }


    public function updateStatusById($id, $order_id)
    {
        if (!isset($id['state']['number']) && !isset($id['state']['status']['code']))
            return false;

        $settingsStatus = json_decode(Option::get(Config::MODULE_ID, 'status-form'), true);

        $order = Sale\Order::load($order_id);
        $orderData = CSaleOrder::GetByID($order_id);

        $resultNameStatus = '';

        if (isset($settingsStatus[$id['state']['status']['code']])) {
            $resultNameStatus = $settingsStatus[$id['state']['status']['code']][0]['name'];
        }

        if ($resultNameStatus) {
            if ($orderData['STATUS_ID'] == $resultNameStatus)
                return ['type' => 'info', 'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_STATUS_NOCHANGE")];

            $order->setField('STATUS_ID', $resultNameStatus);
            $saveResult = $order->save();

            if (!$saveResult->isSuccess()) {
                return [
                    'type' => 'error',
                    'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_STATUS_ERR") . ': ' . implode('; ', $saveResult->getErrorMessages())
                ];
            }

            return ['type' => 'success', 'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_STATUS_OK")];
        }

        $apiStatusCode = $id['state']['status']['code'] ?? '';
        $apiStatusDescription = $id['state']['status']['description'] ?? '';

        $message = Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_STATUS_ERR");
        if ($apiStatusCode) {
            $message .= ': ' . Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_STATUS_ERR_NO_MAPPING", [
                '#CODE#' => $apiStatusCode,
                '#DESCRIPTION#' => $apiStatusDescription ?: $apiStatusCode,
            ]);
        }

        return ['type' => 'error', 'message' => $message];
    }

    /** Сбрасывает результат выгрузки заказа: очищает свойство ESHOPLOGISTIC_SHIPPING_METHODS
     * (order_id/трек/номер/pending_confirmation у ТК), чтобы заказ можно было выгрузить заново.
     * Статус заказа в Bitrix и позиции корзины не трогаются - модуль их не создаёт.
     * @param int $orderId
     * @return array{type:string,message:string}
     */
    public function clearUnloading($orderId)
    {
        $order = Sale\Order::load($orderId);
        if (!$order) {
            return ['type' => 'error', 'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_CLEAR_NOTFOUND")];
        }

        $propertyCollection = $order->getPropertyCollection();
        $cleared = false;
        foreach ($propertyCollection as $propertyItem) {
            if ($propertyItem->getField("CODE") == 'ESHOPLOGISTIC_SHIPPING_METHODS') {
                // Сбрасываем только результат выгрузки (как МС clearUnloading и WP
                // clearShippingAnswer): расчёт доставки (тариф, регион, ФИАС отправителя и
                // т.п.) в этом же свойстве нужен для повторной выгрузки и остаётся.
                $value = (string)$propertyItem->getValue();
                $shippingMethods = $value !== '' ? json_decode($value, true) : array();
                if (is_array($shippingMethods)) {
                    $clearedTrackNumber = (string)($shippingMethods['answer']['state']['number'] ?? '');
                    unset($shippingMethods['answer'], $shippingMethods['tracking'], $shippingMethods['pending_confirmation']);
                    $propertyItem->setValue($shippingMethods ? json_encode($shippingMethods, JSON_UNESCAPED_UNICODE) : '');
                } else {
                    $propertyItem->setValue('');
                }
                $cleared = true;
            }
        }

        if (!$cleared) {
            return ['type' => 'error', 'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_CLEAR_NOTFOUND")];
        }

        $order->save();

        // Трек выгрузки, записанный модулем в отгрузку, больше не действителен; номер,
        // который менеджер вписал вручную (отличается от сохранённого), не трогаем.
        if (!empty($clearedTrackNumber)) {
            self::syncShipmentTracking($orderId, '', $clearedTrackNumber);
        }

        return ['type' => 'success', 'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_CLEAR_OK")];
    }

    /** Поддерживает ли служба доставки этого заказа удаление заказа через API у ТК -
     * портировано из МойСклад (MainMenu.php: clientState->services[code]->order->delete,
     * получено из того же client/state, что и Site::getAuthStatus()). Не все ТК это умеют
     * (например kit, halva, pochtalion на момент проверки - delete: false).
     * @param int $orderId
     * @return bool
     */
    public function isDeleteSupportedAtCarrier($orderId)
    {
        return $this->carrierOrderCapability($orderId, 'delete');
    }

    /** Поддерживает ли служба доставки этого заказа получение печатных форм через API -
     * портировано из МойСклад (MainMenu.php: clientState->services[code]->order->print).
     * @param int $orderId
     * @return bool
     */
    public function isPrintSupportedAtCarrier($orderId)
    {
        return $this->carrierOrderCapability($orderId, 'print');
    }

    /** Отдаёт ли служба доставки этого заказа статус через API (action=get)
     * @param int $orderId
     * @return bool
     */
    public function isGetSupportedAtCarrier($orderId)
    {
        return $this->carrierOrderCapability($orderId, 'get');
    }

    /** @param int $orderId
     * @param string $capability 'delete'|'print'|'get'|'create'|'track' (см. client/state)
     * @return bool
     */
    private function carrierOrderCapability($orderId, $capability)
    {
        $deliveryId = $this->resolveDeliveryId($orderId);
        if (!$deliveryId) {
            return false;
        }

        $site = new Site();
        $authStatus = $site->getAuthStatus();

        return (bool)($authStatus['settings'][$deliveryId]['order'][$capability] ?? false);
    }

    /** Удаляет заказ на стороне ТК через API (action=delete, портировано из МойСклад:
     * UnloadingOrder::infoOrder('delete') + Ajax::eslUnloadingStatusesInfo), и только при
     * успехе сбрасывает локальные данные выгрузки (см. clearUnloading). Раньше "удаление"
     * в этом модуле было только локальной очисткой полей - заказ у ТК оставался активным,
     * и его приходилось отменять там вручную.
     * @param int $orderId
     * @return array{type:string,message:string}
     */
    public function deleteUnloadingAtCarrier($orderId)
    {
        $order = Sale\Order::load($orderId);
        if (!$order) {
            return ['type' => 'error', 'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_CLEAR_NOTFOUND")];
        }

        $deliveryId = $this->resolveDeliveryId($orderId);
        $answer = self::loadShippingMethodsAnswer($orderId);
        $carrierOrderId = $answer['order']['id'] ?? null;

        if (!$deliveryId || !$carrierOrderId) {
            return ['type' => 'error', 'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_DELETE_NOT_UNLOADED")];
        }

        if (!$this->isDeleteSupportedAtCarrier($orderId)) {
            return ['type' => 'error', 'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_DELETE_UNSUPPORTED")];
        }

        $apiKey = Option::get(Config::MODULE_ID, 'api_key');
        $export = new Export();
        $result = $export->sendExport([
            'key' => $apiKey,
            'action' => 'delete',
            'order_id' => $carrierOrderId,
            'service' => $deliveryId,
            'fake' => Config::API_FAKE_MODE,
        ]);

        if (empty($result)) {
            return ['type' => 'error', 'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_DELETE_ERR")];
        }

        // Та же нормализация формы ошибки, что и в params_delivery_init(): API отдаёт часть
        // ошибок как 'errors' в корне ответа, часть - вложенными в 'data.errors'.
        if (!empty($result['data']['errors']) && !isset($result['errors'])) {
            $result['errors'] = $result['data']['errors'];
        }

        if (isset($result['errors'])) {
            $errorText = self::flattenErrors($result['errors']);
            $message = Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_DELETE_ERR");
            if ($errorText !== '') {
                $message .= ': ' . $errorText;
            }

            return ['type' => 'error', 'message' => $message];
        }

        $clearResult = $this->clearUnloading($orderId);
        if ($clearResult['type'] === 'success') {
            $clearResult['message'] = Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_DELETE_OK");
        }

        return $clearResult;
    }

    /** Получает у ТК ссылку на печатную форму (action=print, портировано из МойСклад:
     * UnloadingPrint::initType()). Набор доступных $mode/$type - Config::PRINT_FORM_BUTTONS.
     * @param int $orderId
     * @param string $mode код формы (barcodes/order/label/act и т.п. - зависит от ТК)
     * @param string $paper формат бумаги (см. Config::PRINT_FORM_PAPER_TYPES), необязательно
     * @param string $type подвид формы (напр. у Яндекса 'one'/'many' - этикеток на страницу)
     * @return array{type:string,message?:string,url?:string}
     */
    public function getPrintForm($orderId, $mode, $paper = '', $type = '')
    {
        $deliveryId = $this->resolveDeliveryId($orderId);
        $answer = self::loadShippingMethodsAnswer($orderId);
        $carrierOrderId = $answer['order']['id'] ?? null;

        if (!$deliveryId || !$carrierOrderId) {
            return ['type' => 'error', 'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_PRINT_NOT_UNLOADED")];
        }

        // В API уходят только те mode/type/формат бумаги, что предлагает сама форма для этой ТК
        // (Config::PRINT_FORM_BUTTONS / PRINT_FORM_PAPER_TYPES), а не произвольные значения из POST.
        if (!self::isAllowedPrintForm($deliveryId, $mode, $paper, $type)) {
            return ['type' => 'error', 'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_PRINT_BAD_FORM")];
        }

        $data = [
            'key' => Option::get(Config::MODULE_ID, 'api_key'),
            'action' => 'print',
            'order_id' => $carrierOrderId,
            'service' => $deliveryId,
            'mode' => $mode,
            'fake' => Config::API_FAKE_MODE,
        ];

        if ($paper !== '') {
            $data['format'] = $paper;
        }
        if ($type !== '') {
            $data['type'] = $type;
        }

        $export = new Export();
        $result = $export->sendExport($data);

        if (empty($result)) {
            return ['type' => 'error', 'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_PRINT_ERR")];
        }

        if (!empty($result['data']['errors']) && !isset($result['errors'])) {
            $result['errors'] = $result['data']['errors'];
        }

        if (isset($result['errors'])) {
            $errorText = self::flattenErrors($result['errors']);
            $message = Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_PRINT_ERR");
            if ($errorText !== '') {
                $message .= ': ' . $errorText;
            }

            return ['type' => 'error', 'message' => $message];
        }

        $url = $result['data']['url'] ?? '';
        if (!$url) {
            return ['type' => 'error', 'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_PRINT_EMPTY")];
        }

        // Ссылка уходит в href админки - пропускаем только абсолютный http(s)-URL, чтобы
        // javascript:/data:/vbscript: или //host из ответа API не исполнился по клику.
        if (!self::isSafePrintUrl($url)) {
            Logger::log(
                'UNLOADING_PRINT_BAD_URL',
                Logger::msg('ORDER', ['#ORDER_ID#' => $orderId]) . ': ' . htmlspecialcharsbx(mb_substr((string)$url, 0, 200)),
                \CEventLog::SEVERITY_SECURITY,
                $orderId
            );
            return ['type' => 'error', 'message' => Loc::GetMessage("ESHOP_LOGISTIC_UNLOADING_PRINT_BAD_URL")];
        }

        return ['type' => 'success', 'url' => $url];
    }

    /** mode/type - пара из набора кнопок ТК, формат бумаги - из списка форматов ТК (или пустой)
     * @param string $deliveryId
     * @param string $mode
     * @param string $paper
     * @param string $type
     * @return bool
     */
    private static function isAllowedPrintForm($deliveryId, $mode, $paper, $type)
    {
        if ($paper !== '' && !in_array($paper, Config::PRINT_FORM_PAPER_TYPES[$deliveryId] ?? [], true)) {
            return false;
        }

        foreach (Config::getPrintFormButtons($deliveryId) as $button) {
            if ($button['mode'] === $mode && (string)($button['type'] ?? '') === $type) {
                return true;
            }
        }

        return false;
    }

    /** Абсолютный http/https URL с хостом
     * @param mixed $url
     * @return bool
     */
    private static function isSafePrintUrl($url)
    {
        if (!is_string($url) || preg_match('/[\x00-\x20]/', $url)) {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return false;
        }

        return in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true);
    }

    /** Публичная обёртка над resolveDeliveryId() - нужна view-слою (print.php), чтобы
     * заранее подобрать набор кнопок печатных форм для службы доставки этого заказа.
     * @param int $orderId
     * @return string|null
     */
    public function getDeliveryId($orderId)
    {
        return $this->resolveDeliveryId($orderId);
    }

    /** @param int $orderId
     * @return string|null код службы доставки (см. ShippingHelper::getSlugMethod), либо null
     */
    private function resolveDeliveryId($orderId)
    {
        $orderData = CSaleOrder::GetByID($orderId);
        if (!$orderData) {
            return null;
        }

        $shippingHelper = new ShippingHelper();

        return $shippingHelper->getSlugMethod($orderData['DELIVERY_ID']);
    }

    /** Читает сохранённый ответ ТК (см. saveShippingMethodsAnswer) - order_id/трек-код/статус
     * у ТК из свойства заказа ESHOPLOGISTIC_SHIPPING_METHODS.
     * @param int $orderId
     * @return array|null
     */
    public static function loadShippingMethodsAnswer($orderId)
    {
        $order = Sale\Order::load($orderId);
        if (!$order) {
            return null;
        }

        foreach ($order->getPropertyCollection() as $propertyItem) {
            if ($propertyItem->getField("CODE") == 'ESHOPLOGISTIC_SHIPPING_METHODS') {
                $value = $propertyItem->getValue();
                if ($value) {
                    $decoded = json_decode($value, true);

                    return $decoded['answer'] ?? null;
                }
            }
        }

        return null;
    }

    /** Разворачивает произвольно вложенный массив ошибок API в одну читаемую строку.
     * @param mixed $errors
     * @return string
     */
    private static function flattenErrors($errors)
    {
        if (!is_array($errors)) {
            return (string)$errors;
        }

        $flat = [];
        array_walk_recursive($errors, function ($value) use (&$flat) {
            $flat[] = $value;
        });

        return implode('; ', $flat);
    }

}
