<?

namespace Eshoplogistic\Delivery\Helpers;

use Bitrix\Bizproc\Workflow\Template\Packer\Result\Pack;
use \Bitrix\Sale,
    \Bitrix\Main\Error,
    \Bitrix\Main\Localization\Loc,
    \Bitrix\Main\EventManager,
    \Bitrix\Main\Event,
    \Bitrix\Main\EventResult,
    \Bitrix\Main\Config\Option,
    \Eshoplogistic\Delivery\Api,
    \Eshoplogistic\Delivery\Helpers,
    \Bitrix\Main\Application,
    \Eshoplogistic\Delivery\Config;

use Eshoplogistic\Delivery\Logger\Logger;

//EventManager::getInstance()->addEventHandler('sale', 'onSaleDeliveryServiceCalculate', 'getDefaultCalculateDelivery');
/** Class for calculate deliveries
 * Class LocationHandler
 * @package Eshoplogistic\Delivery\Helpers
 * @author negen
 */
class CalculateHandler
{
    /** Счётчик вложенных вызовов withRealCalculation(): пока > 0, skipRealCalculation()
     * всегда возвращает false. Выставляется только серверным кодом перед сохранением заказа.
     * @var int
     */
    private static $forceRealCalculation = 0;

    /** Ошибки расчёта служб модуля, случившиеся внутри последнего withRealCalculation()
     * @var \Bitrix\Main\Error[]
     */
    private static $realCalculationErrors = [];

    /** Куда посчитал API в реальном расчёте внутри последнего withRealCalculation(): ID службы
     * доставки => settlement_to/region_to/city_fias_to из debug.shipping_route.to ответа.
     * Город API определяет по тем полям заказа, которые выбраны в настройках модуля, - поэтому
     * это город, по которому посчитана цена, независимо от шаблона и набора свойств магазина.
     * @var array
     */
    private static $realCalculationRoutes = [];

    /** Выполняет $callback с гарантированно реальным расчётом доставки (без нулевой заглушки
     * режима виджета). Используется на всех точках сохранения заказа - признак "это финальное
     * сохранение" определяется сервером, а не клиентским параметром запроса.
     * @param callable $callback
     * @return mixed результат $callback
     */
    public static function withRealCalculation(callable $callback)
    {
        if (self::$forceRealCalculation === 0) {
            self::$realCalculationErrors = [];
            self::$realCalculationRoutes = [];
        }
        self::$forceRealCalculation++;
        try {
            return $callback();
        } finally {
            self::$forceRealCalculation--;
        }
    }

    /** Calculating deliveries
     * @param Sale\Shipment $shipmentx
     * @param string $service
     * @param string $type
     * @return Sale\Delivery\CalculationResult $result
     */
    /** Ошибки расчёта служб доставки модуля за последний withRealCalculation(). Нужны, чтобы
     * отличить отказ НАШЕГО расчёта от ошибок служб доставки других модулей в общем
     * результате ShipmentCollection::calculateDelivery().
     * @return \Bitrix\Main\Error[]
     */
    public static function getRealCalculationErrors()
    {
        return self::$realCalculationErrors;
    }

    /** Город получателя из реального расчёта службы за последний withRealCalculation()
     * @param int $deliveryId ID службы доставки (профиля) отгрузки
     * @return array settlement_to/region_to/city_fias_to (только непустые) или []
     */
    public static function getRealCalculationRoute($deliveryId)
    {
        return self::$realCalculationRoutes[(int)$deliveryId] ?? [];
    }

    /** Ключи маршрута для ESHOPLOGISTIC_SHIPPING_METHODS из debug.shipping_route ответа API
     * @param mixed $debugAnswer
     * @return array settlement_to/region_to/city_fias_to - только непустые строки
     */
    private static function routeToKeys($debugAnswer)
    {
        $to = is_array($debugAnswer) ? ($debugAnswer['shipping_route']['to'] ?? null) : null;
        if (!is_array($to)) {
            return [];
        }
        $route = [];
        foreach (['settlement_to' => 'settlement', 'region_to' => 'region'] as $key => $field) {
            if (isset($to[$field]) && is_scalar($to[$field]) && trim((string)$to[$field]) !== '') {
                $route[$key] = mb_substr(trim((string)$to[$field]), 0, 255);
            }
        }
        $fias = isset($to['fias']) && is_string($to['fias']) ? trim($to['fias']) : '';
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $fias)) {
            $route['city_fias_to'] = strtolower($fias);
        }

        return $route;
    }

    private const FULL_ADDRESS_SESSION = 'esl_full_address';

    /** Полный адрес для Dostavista (поле ESHOPLOGISTIC_FULL_ADDRESS).
     * При обновлении чекаута поле приходит в POST "order", а при оформлении заказа
     * (saveOrderAjax форма отправляется напрямую) - на верхнем уровне POST, да и самого поля
     * там уже нет: блок "Доставка" свёрнут и его описание не выводится. Поэтому введённый
     * адрес запоминаем в сессии и при его отсутствии в запросе берём оттуда.
     * @param bool $useSession false - только из запроса (админка: сессия там не покупателя)
     * @return string
     */
    public static function getFullAddress($useSession = true)
    {
        $request = Application::getInstance()->getContext()->getRequest();
        $requestData = $request->getPost("order");
        $value = is_array($requestData) && isset($requestData['ESHOPLOGISTIC_FULL_ADDRESS'])
            ? $requestData['ESHOPLOGISTIC_FULL_ADDRESS']
            : $request->getPost('ESHOPLOGISTIC_FULL_ADDRESS');

        $session = Application::getInstance()->getSession();
        if ($value !== null) {
            $value = trim((string)$value);
            $session->set(self::FULL_ADDRESS_SESSION, $value);
            return $value;
        }

        return $useSession ? trim((string)$session->get(self::FULL_ADDRESS_SESSION)) : '';
    }

    public static function getDefaultCalculateDelivery(Sale\Shipment $shipment, $service, $type, $profileConfig = null)
    {
        $result = self::calculateShipment($shipment, $service, $type, $profileConfig);
        if (self::$forceRealCalculation > 0 && !$result->isSuccess()) {
            foreach ($result->getErrors() as $error) {
                self::$realCalculationErrors[] = $error;
            }
        }

        return $result;
    }

    /** Местоположение доставки заказа: свойство-местоположение, поле из настройки
     * "api_address_requar" или город по IP (API).
     * @param Sale\Order $order
     * @return array [код местоположения или название города, название города из текстового поля|null]
     */
    private static function resolveLocation(Sale\Order $order)
    {
        $props = $order->getPropertyCollection();
        $deliveryLocation = $props->getDeliveryLocation();
        $deliveryLocationCode = $deliveryLocation ? $deliveryLocation->getValue() : null;

        $locationCode = null;
        $addressFieldCityName = null;
        $addressRequarOption = \Bitrix\Main\Config\Option::get(Config::MODULE_ID, 'api_address_requar');
        if ($addressRequarOption) {
            $addressRequarIds = array_filter(array_map('trim', explode(',', $addressRequarOption)));
            // Перебираем в порядке из настройки (это приоритет), а не в порядке свойств заказа:
            // первое заполненное свойство-местоположение даёт код, текстовое - название города.
            $propsById = array();
            foreach ($props as $prop) {
                if ($prop->isUtil()) continue;
                $arProp = $prop->getProperty();
                $propsById[(string)$arProp['ID']] = $prop;
            }
            foreach ($addressRequarIds as $reqId) {
                if (!isset($propsById[$reqId])) continue;
                $prop = $propsById[$reqId];
                $arProp = $prop->getProperty();
                $val = $prop->getValue();
                if ($val) {
                    if ($arProp['TYPE'] === 'LOCATION') {
                        $locationCode = $val;
                    } else {
                        $addressFieldCityName = $val;
                    }
                    break;
                }
            }
        }

        // Местоположение заказа - значение по умолчанию и запасной вариант, если текст
        // из поля адреса не распознается как город (см. resolveDestination).
        if (!$locationCode) {
            $locationCode = $deliveryLocationCode;
        }

        if (!$locationCode && $addressFieldCityName === null) {
            $locationCode = Helpers\OrderHandler::getCodeCityByApi();
        }

        if (!$locationCode && $addressFieldCityName !== null) {
            $locationCode = $addressFieldCityName;
        }

        return array($locationCode, $addressFieldCityName);
    }

    /** Город назначения в формате API (код ТК или ФИАС).
     * @return string|null
     */
    private static function resolveDestination($locationCode, $addressFieldCityName, $service)
    {
        $deliveriesListTo = [];
        if ($addressFieldCityName !== null) {
            $resolved = LocationHandler::resolveCityFromText($addressFieldCityName);
            $deliveriesListTo = $resolved['parsedCity'] ?? [];
        }
        // Текст не распознан как город - берём местоположение заказа, если оно есть
        if (empty($deliveriesListTo) && $locationCode && $locationCode !== $addressFieldCityName) {
            $deliveriesListTo = LocationHandler::getAvailableDeliveriesByLocation($locationCode);
        }
        return $deliveriesListTo['services'][$service] ?? ($deliveriesListTo['fias'] ?? null);
    }

    /** Доступна ли служба в городе доставки заказа. Нужна для служб, у которых город
     * отправления задан в ЛК eShopLogistic и в данных модуля его нет (Dostavista возит только
     * внутри своего города): пробный расчёт без адреса. Ответы API:
     * 422 - служба в этом городе не работает (скрываем);
     * 428 - служба работает, но для расчёта нужен точный адрес (показываем с полем адреса).
     * Сбой API/сети службу не скрывает: она остаётся в списке, а ошибку покажет обычный расчёт.
     * Результат кэшируется по городу на час.
     * @param Sale\Shipment $shipment
     * @param string $service
     * @param array|null $profileConfig значения конфига профиля (город-отправитель, см. SenderCities)
     * @return bool
     */
    public static function isServiceAvailableInCity(Sale\Shipment $shipment, $service, $profileConfig = null)
    {
        // Админка показывает уже оформленные заказы, режим виджета решает доступность сам.
        if ((defined('ADMIN_SECTION') && ADMIN_SECTION === true) || Option::get(Config::MODULE_ID, 'frame_lib')) {
            return true;
        }
        $collection = $shipment->getCollection();
        $order = $collection ? $collection->getOrder() : null;
        if (!$order) {
            return true;
        }

        list($locationCode, $addressFieldCityName) = self::resolveLocation($order);
        if (!$locationCode) {
            return true;
        }
        $to = self::resolveDestination($locationCode, $addressFieldCityName, $service);
        if (!$to) {
            return true;
        }

        $senderCity = SenderCities::getFromConfig($profileConfig);

        $cache = \Bitrix\Main\Data\Cache::createInstance();
        $cacheKey = 'esl-city-available-' . $service . '-' . md5(serialize($to)) . ($senderCity ? '-' . $senderCity['fias'] : '');
        if ($cache->initCache(3600, $cacheKey, Config::CACHE_DIR)) {
            return (bool)$cache->getVars()['available'];
        }

        $sendPoint = self::getSendPoint();
        $from = $sendPoint['services'][$service]['city_code'] ?? null;
        $orderData = array(
            'payment' => '',
            'offers' => OrderHandler::getCurrentBasketItems($order->getBasket()),
        );
        if ($senderCity) {
            $orderData['from'] = $senderCity['fias'];
        }
        $response = Api\Delivery::getLocationDeliveryData($service, $from, $to, $orderData);

        $status = isset($response['http_status']) ? (int)$response['http_status'] : 0;
        $isOk = !empty($response['success']) || $status === 200;
        $isUnavailable = !$isOk && $status === 422;
        $needsAddress = $status === 428;

        // Сбой API/сети не кэшируем - проверим на следующем запросе.
        if ($isOk || $isUnavailable || $needsAddress) {
            if ($cache->startDataCache()) {
                $cache->endDataCache(array('available' => !$isUnavailable));
            }
        }

        return !$isUnavailable;
    }

    /** Город отправки для расчёта: в обычном режиме - параметр "Город-отправитель"
     * профиля. В режиме виджета (frame_lib) профили одной службы склеены в один пункт, и
     * город выбирает покупатель в окне виджета: для нового заказа на витрине берём его выбор
     * (ComponentOrder::getWidgetSenderCity), для уже сохранённого - город, записанный при
     * оформлении в ESHOPLOGISTIC_SHIPPING_METHODS.sender_fias, иначе параметр профиля.
     * @return array{fias:string, name:string, region:string}|null null - город из ЛК
     */
    private static function resolveSenderCity(Sale\Order $order, $service, $type, $profileConfig)
    {
        if (!Option::get(Config::MODULE_ID, 'frame_lib')) {
            return SenderCities::getFromConfig($profileConfig);
        }

        $isAdmin = defined('ADMIN_SECTION') && ADMIN_SECTION === true;
        if ($order->isNew() && !$isAdmin) {
            $deliveryCode = 'eslogistic:' . $service . '_' . ($type === 'door' ? 'door' : 'term');
            return \Eshoplogistic\Delivery\Event\ComponentOrder::getWidgetSenderCity($deliveryCode);
        }

        foreach ($order->getPropertyCollection() as $propertyItem) {
            if ($propertyItem->getField('CODE') === 'ESHOPLOGISTIC_SHIPPING_METHODS') {
                $shippingMethods = json_decode((string)$propertyItem->getValue(), true);
                if (is_array($shippingMethods) && array_key_exists('sender_fias', $shippingMethods)) {
                    return SenderCities::getByFias((string)$shippingMethods['sender_fias']);
                }
                break;
            }
        }

        return SenderCities::getFromConfig($profileConfig);
    }

    private static function calculateShipment(Sale\Shipment $shipment, $service, $type, $profileConfig = null)
    {
        if (self::skipRealCalculation($shipment)) {
            $result = new Sale\Delivery\CalculationResult();
            $result->setDeliveryPrice(0);
            return $result;
        }

        $order = $shipment->getCollection()->getOrder();
        $basket = $order->getBasket();
        $props = $order->getPropertyCollection();
        list($locationCode, $addressFieldCityName) = self::resolveLocation($order);

        $paymentCollection = $order->getPaymentCollection();

        $configClass = new Config();
        $paymentType = '';
        $paymentTypesList = $configClass->getPaymentTypes();

        foreach ($paymentCollection as $payment) {
            $paymentId = $payment->getPaymentSystemId();
            $paymentType = self::getCurrentPaymentTypes($paymentTypesList, $paymentId);
            if ($paymentType !== '') break;
        }

        $result = new Sale\Delivery\CalculationResult();

        $sendPoint = self::getSendPoint();

        $orderData['payment'] = $paymentType;

        $orderData['offers'] = OrderHandler::getCurrentBasketItems($basket);

        // Город отправки (SenderCities) уходит в API как orderData['from'] (FIAS) - так он
        // попадает и в хэш кэша расчёта, и в EVENT_BEFORE_CALCULATE. Без него `from` в
        // запросе нет, и API считает от города, заданного на ключе в ЛК eShopLogistic.
        $senderCity = self::resolveSenderCity($order, $service, $type, $profileConfig);
        if ($senderCity) {
            $orderData['from'] = $senderCity['fias'];
        }

        // Наличие на складе, обслуживающем город покупателя (StoreStock). На чекауте такие
        // профили уже скрыты в isCompatible(), здесь - страховка для остальных путей расчёта.
        if (!StoreStock::isOrderAvailable($order)) {
            $result->addError(new \Bitrix\Main\Error($configClass->stockError));
            return $result;
        }

        $deliveriesListFrom = $sendPoint['services'];
        $from = $deliveriesListFrom[$service]['city_code'];
        $to = self::resolveDestination($locationCode, $addressFieldCityName, $service);


        if($service === 'dostavista'){
            // Порядок: поле на чекауте -> сохранённое свойство заказа (оно же единственный
            // источник при пересчёте в админке) -> сессия покупателя. "Адрес доставки" заказа
            // не используем: там может быть что угодно, а цена должна считаться по адресу,
            // который покупатель указал именно для Dostavista.
            $isAdmin = defined('ADMIN_SECTION') && ADMIN_SECTION === true;
            $fullAdressValue = self::getFullAddress(false);
            if ($fullAdressValue === '') {
                foreach ($order->getPropertyCollection() as $propertyItem) {
                    if ($propertyItem->getField('CODE') === 'ESHOPLOGISTIC_FULL_ADDRESS') {
                        $fullAdressValue = trim((string)$propertyItem->getValue());
                        break;
                    }
                }
            }
            if ($fullAdressValue === '' && !$isAdmin) {
                $fullAdressValue = self::getFullAddress();
            }
            if($fullAdressValue)
                $orderData['address'] = $fullAdressValue;
        }

        // Точка доработки: позволяет обработчику события в проекте скорректировать состав
        // заказа/адреса перед реальным запросом к API (например, поправить кол-во/вес позиций,
        // если это не покрывается настройками модуля).
        $originalTo = $to;
        $originalOrderData = $orderData;

        $event = new Event(Config::MODULE_ID, Config::EVENT_BEFORE_CALCULATE, array(
            'shipment' => $shipment,
            // 'order' и 'basket' - для обработчика: значения
            // свойства заказа (order->getPropertyCollection()) или реальных данных товара из
            // каталога (basketItem->getProductId() + CIBlockElement::GetByID/ProductTable).
            'order' => $order,
            'basket' => $basket,
            'service' => $service,
            'type' => $type,
            'from' => $from,
            'to' => $to,
            'orderData' => $orderData,
        ));
        $event->send();
        foreach ($event->getResults() as $eventResult) {
            if ($eventResult->getType() !== EventResult::SUCCESS) continue;
            $modified = $eventResult->getParameters();
            if (isset($modified['to'])) {
                $to = $modified['to'];
            }
            if (isset($modified['orderData'])) {
                $orderData = $modified['orderData'];
            }
        }

        if ($to !== $originalTo || $orderData !== $originalOrderData) {
            Logger::log(
                'EVENT_BEFORE_CALCULATE',
                Logger::msg('ORDER_SERVICE', ['#ORDER_ID#' => $order->getId(), '#SERVICE#' => $service]) . '<br>'
                . Logger::msg('BEFORE') . '<br>' . Logger::pretty(array('to' => $originalTo, 'orderData' => $originalOrderData)) . '<br>'
                . Logger::msg('AFTER') . '<br>' . Logger::pretty(array('to' => $to, 'orderData' => $orderData)),
                \CEventLog::SEVERITY_INFO,
                $order->getId() ?: false
            );
        }

        if (!$to) {
            // Запрос к API тут не уходит, поэтому без этой записи отказ в логе не виден вовсе.
            Logger::error(
                'CALC_NO_LOCATION',
                Logger::msg('NO_LOCATION', ['#SERVICE#' => $service, '#TYPE#' => $type, '#LOCATION#' => (string)$locationCode]),
                $order->getId() ?: false
            );
            $result->addError(new \Bitrix\Main\Error($configClass->locationError));
            return $result;
        }

        $deliveryProfileData = Api\Delivery::getLocationDeliveryData($service, $from, $to, $orderData);

        unset($deliveryProfileData['data']['terminals']);

        if (!empty($deliveryProfileData['success']) || (isset($deliveryProfileData['http_status']) && $deliveryProfileData['http_status'] == 200)) {
            if (empty($deliveryProfileData['data'][$type])) {
                $result->addError(new \Bitrix\Main\Error($configClass->dataError));
            }

            // Строгое "=== 0" не ловит нулевую цену, если API прислал её как float (0.0)
            // или числовую строку ("0.00") - тогда ниже сработала бы ложная priceError
            // для легитимной бесплатной доставки. Вложенную форму цены (['value' => 0, ...])
            // не трогаем - empty() на непустом массиве и так не считает её ошибкой.
            $rawPrice = $deliveryProfileData['data'][$type]['price'] ?? null;
            if (!is_array($rawPrice) && is_numeric($rawPrice) && (float)$rawPrice === 0.0) {
                $deliveryProfileData['data'][$type]['price'] = 'free';
            }

            if ($deliveryProfileData['data']['comments']) {
                $result->setDescription($deliveryProfileData['data']['comments']);
            }
            $deliveryPrice = $deliveryProfileData['data'][$type]['price']['value'] ?? $deliveryProfileData['data'][$type]['price'];

            $result->setDeliveryPrice(
                roundEx(
                    $deliveryPrice,
                    SALE_VALUE_PRECISION
                )
            );
            if (empty($deliveryProfileData['data'][$type]['price'])) {
                $result->addError(new \Bitrix\Main\Error($configClass->priceError));
            }

            $time = (isset($deliveryProfileData['data'][$type]['time']['value']))?
                $deliveryProfileData['data'][$type]['time']['value'].' '.$deliveryProfileData['data'][$type]['time']['unit']
                :$deliveryProfileData['data'][$type]['time'];
            $result->setPeriodDescription($time);

            if(isset($deliveryProfileData['data']['debug'])){
                $debugAnswer = $deliveryProfileData['data']['debug'];
                // Только для расчёта перед сохранением заказа (ComponentOrder::saleOrderBeforeSaved)
                // и только если в ответе есть блок типа доставки (цена 0 - законная бесплатная
                // доставка) - город ответа с ошибкой в заказ не пишем.
                if (self::$forceRealCalculation > 0 && !empty($deliveryProfileData['data'][$type])) {
                    $route = self::routeToKeys($debugAnswer);
                    if ($route) {
                        self::$realCalculationRoutes[(int)$shipment->getDeliveryId()] = $route;
                    }
                }
                $debugArr = array(
                    'settlement_to' => $debugAnswer['shipping_route']['to']['settlement']??'',
                    'region_to' => $debugAnswer['shipping_route']['to']['region']??'',
                    'settlement_from' => $debugAnswer['shipping_route']['from']['settlement']??'',
                    'region_from' => $debugAnswer['shipping_route']['from']['region']??'',
                    'terminal_tarrif' => $deliveryProfileData['data'][$type]['tariff']??'',
                );
                $result->setDescription('<input name="ESHOPLOGISTIC_SHIPPING_METHODS" type="hidden" value="'.htmlspecialchars(json_encode( $debugArr )).'"/>');
            }
        } else {
            $errorString = '';
            $msg = $deliveryProfileData['msg'] ?? null;
            if (is_array($msg)) {
                foreach ($msg as $err => $text) {
                    if ($text)
                        $errorString .= 'Error: ' . $err . ' ' . $text . '. ';
                }
            } elseif ($msg) {
                $errorString = 'Error: ' . $msg;
            }

            // Ответ API с ошибкой (422 и т.п.) приходит без msg: текст лежит в errors
            // ({"to": "Ошибка определения города-получателя..."}) и http_status_message -
            // иначе покупатель видел в карточке доставки пустое "Error: ".
            if (!$errorString) {
                $texts = [];
                $errors = $deliveryProfileData['errors'] ?? null;
                // API отдаёт ошибку по каждому режиму ({"terminal": "...", "door": "..."}, часто один и
                // тот же текст) - профилю нужна только ошибка своего режима, иначе покупатель видел
                // одно сообщение дважды. Нет ключа режима - все тексты, без повторов.
                if (is_array($errors) && isset($errors[$type]) && (is_scalar($errors[$type]) || is_array($errors[$type]))) {
                    $errors = $errors[$type];
                }
                if (is_array($errors)) {
                    array_walk_recursive($errors, function ($text) use (&$texts) {
                        if (is_scalar($text) && trim((string)$text) !== '') $texts[] = trim((string)$text);
                    });
                } elseif (is_scalar($errors) && trim((string)$errors) !== '') {
                    $texts[] = trim((string)$errors);
                }
                $texts = array_values(array_unique($texts));
                if (!$texts && !empty($deliveryProfileData['http_status_message'])) {
                    $texts[] = (string)$deliveryProfileData['http_status_message'];
                }
                if ($texts) {
                    // Тексты API обычно уже с точкой в конце - не ставим вторую (".." на стыке)
                    $joined = '';
                    foreach ($texts as $text) {
                        if ($joined !== '') {
                            $joined .= preg_match('/[.!?]$/u', $joined) ? ' ' : '. ';
                        }
                        $joined .= $text;
                    }
                    $errorString = 'Error: ' . $joined;
                }
            }

            if (!$errorString) $errorString = 'Unknown error';

            $result->addError(new \Bitrix\Main\Error($errorString));
        }

        return $result;
    }

    /** Bitrix Sale (sale.order.ajax) вызывает calculate() у CHECKED-профиля безусловно на
     * КАЖДОМ построении заказа - и на обычном рендере/refresh страницы оформления (там
     * Order создаётся заново и отбрасывается после вывода), и на реальном подтверждении
     * заказа (processOrderAction(): isOrderConfirmed = POST + confirmorder=Y, единственный
     * случай, когда посчитанная тут цена реально попадёт в сохранённый заказ).
     * В режиме виджета (frame_lib) чекаут показывает один смёрженный пункт "Калькулятор
     * доставки eShopLogistic" - цену/срок берёт из данных виджета или сессии (см.
     * ComponentOrder::orderDeliveryBuildListFrame), а результат ЭТОГО расчёта отбрасывает
     * целиком. Поэтому на всех НЕ-подтверждающих запросах реальный POST на api.esplc.ru тут
     * не нужен - только на реальном оформлении заказа, где считаем как обычно, и в админке
     * (ADMIN_SECTION), которая не проходит через виджет и должна видеть настоящую цену при
     * просмотре/правке заказа.
     * ВАЖНО: используемый на сайте компонент - sale.order.ajax (не старый sale.order), и его
     * фронтенд на кнопке "Оформить заказ" шлёт action=saveOrderAjax (см. bootstrap_v4/order_ajax.js,
     * OrderAjaxComponent.sendRequest) - параметра confirmorder в этом запросе нет вообще, это
     * поле от старого не-ajax компонента. Проверка по confirmorder здесь была всегда false,
     * поэтому реальный расчёт не выполнялся никогда и в заказ уходила нулевая цена - см. class.php
     * sale.order.ajax: $this->action === 'saveOrderAjax' (а не confirmorder) - тот же признак,
     * которым сам Bitrix определяет подтверждение заказа.
     * БЕЗОПАСНОСТЬ: action=saveOrderAjax - клиентский параметр, поэтому он не может быть
     * единственной защитой от сохранения заказа с нулевой ценой. Любое сохранение нового
     * заказа (sale.order.ajax, "заказ в один клик", не-AJAX submit, кастомные формы) проходит
     * через ComponentOrder::saleOrderBeforeSaved(), который пересчитывает доставку внутри
     * withRealCalculation() - там заглушка отключена. Уже сохранённые заказы заглушку не
     * получают никогда (пересчёт Bitrix при их изменении должен давать реальную цену).
     * @param Sale\Shipment $shipment
     * @return bool
     */
    private static function skipRealCalculation(Sale\Shipment $shipment)
    {
        if (!Option::get(Config::MODULE_ID, 'frame_lib')) {
            return false;
        }

        if (self::$forceRealCalculation > 0) {
            return false;
        }

        if (defined('ADMIN_SECTION') && ADMIN_SECTION === true) {
            return false;
        }

        $order = $shipment->getCollection() ? $shipment->getCollection()->getOrder() : null;
        if (!$order || !$order->isNew()) {
            return false;
        }

        $request = Application::getInstance()->getContext()->getRequest();
        if ($request->isPost() && $request->get('action') === 'saveOrderAjax') {
            return false;
        }

        return true;
    }

    /** Get paysystem type
     * @param array $paymentTypesList
     * @param integer $psID
     * @return string
     */
    private static function getCurrentPaymentTypes($paymentTypesList, $psID)
    {

        $paymentType = '';

        if (in_array($psID, $paymentTypesList['card'])) {
            $paymentType = 'card';
        } else if (in_array($psID, $paymentTypesList['cache'])) {
            $paymentType = 'cash';
        } else if (in_array($psID, $paymentTypesList['cashless'])) {
            $paymentType = 'cashless';
        } else if (in_array($psID, $paymentTypesList['prepay'])) {
            $paymentType = 'prepay';
        } else if (in_array($psID, $paymentTypesList['payment_upon_receipt'])) {
            $paymentType = 'payment_upon_receipt';
        }
        return $paymentType;
    }

    /** Get send point
     * @return string
     */
    public static function getSendPoint()
    {
        $sendPoint = Api\Site::getSendPoint();
        return $sendPoint;
    }

    /** Get current delivery PVZ list
     * @param $locationCode
     * @param $service
     * @param $paymentId
     * @return array
     */
    public static function getDefaultPvzData($locationCode, $service, $paymentId, $isAddressName = false)
    {

        $sendPoint = self::getSendPoint();

        $configClass = new Config();
        $paymentTypesList = $configClass->getPaymentTypes();
        $paymentType = self::getCurrentPaymentTypes($paymentTypesList, $paymentId);
        $basket = Sale\Basket::loadItemsForFUser(Sale\Fuser::getId(), \Bitrix\Main\Context::getCurrent()->getSite());

        $orderData['payment'] = $paymentType;

        $orderData['offers'] = Helpers\OrderHandler::getCurrentBasketItems($basket);

        $deliveriesListFrom = $sendPoint['services'];
        $from = $deliveriesListFrom[$service]['city_code'];

        if ($isAddressName) {
            $resolved = Helpers\LocationHandler::resolveCityFromText($locationCode);
            $deliveriesListTo = $resolved['parsedCity'] ?? [];
        } else {
            $deliveriesListTo = Helpers\LocationHandler::getAvailableDeliveriesByLocation($locationCode);
        }
        $to = $deliveriesListTo['fias'];

        $deliveryProfileData = Api\Delivery::getLocationDeliveryData($service, $from, $to, $orderData);

        return $deliveryProfileData;
    }
}
