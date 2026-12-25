<?php
namespace Eshoplogistic\Delivery\Controller;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Engine\ActionFilter\Authentication;
use Bitrix\Main\Engine\ActionFilter\Csrf;
use Bitrix\Main\Engine\ActionFilter\HttpMethod;
use Bitrix\Main\Engine\Controller;
use Bitrix\Main\Engine\Response\Json as JsonResponse;
use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Web\Json;
use Bitrix\Sale;
use Bitrix\Sale\Delivery\Services\Table as DeliveryTable;
use Eshoplogistic\Delivery\Api\Search;
use Eshoplogistic\Delivery\Config;
use Eshoplogistic\Delivery\Event\ComponentOrder;
use Eshoplogistic\Delivery\Helpers\OrderHandler;
use Eshoplogistic\Delivery\Helpers\SenderCities;
use Eshoplogistic\Delivery\Logger\Logger;

Loader::includeModule('sale');

Loc::loadMessages(__FILE__);

/** Перерасчёт доставки уже оформленного заказа менеджером в админке (портировано из WP,
 * Modules/AdminDelivery.php). Окно на странице заказа (install/js/admin-delivery.js) открывает
 * тот же виджет корзины api.esplc.ru, что и чекаут, но расчёт идёт по сохранённым товарам
 * заказа, а не по корзине/сессии покупателя:
 * - begin: проверяет заказ и выдаёт токен расчёта; контекст (товары, оплата, отпечаток заказа)
 *   хранится в сессии менеджера;
 * - proxy: data-controller виджета; товары и оплату подставляет сервер из контекста, а
 *   успешные расчёты запоминает, чтобы save сверил с ними выбранный тариф и цену;
 * - save: меняет профиль доставки отгрузки, фиксирует цену и переписывает свойства заказа
 *   (ПВЗ, адрес, город, местоположение, данные для формы выгрузки).
 */
class AdminDelivery extends Controller
{
    private const SESSION_KEY = 'esl_admin_delivery';
    private const CACHE_DIR = Config::CACHE_DIR . '/admin_delivery';
    private const TTL = 3600;
    private const MAX_CONTEXTS = 5;

    /** Те же методы, что пропускает анонимный прокси чекаута (AjaxHandler::WIDGET_ALLOWED_METHODS) */
    private const ALLOWED_METHODS = [
        'widget/client',
        'widget/calculation',
        'widget/search',
        'widget/geo',
        'widget/terminals',
        'widget/distance',
    ];

    public function configureActions()
    {
        $filters = [
            'prefilters' => [
                new Authentication(),
                new Csrf(),
                new HttpMethod([HttpMethod::METHOD_POST]),
            ],
        ];

        return [
            'begin' => $filters,
            'searchCity' => $filters,
            'proxy' => $filters,
            'save' => $filters,
        ];
    }

    private static function msg(string $code, array $replace = []): string
    {
        return (string)Loc::getMessage('ESHOP_LOGISTIC_ADMIN_DELIVERY_' . $code, $replace);
    }

    /** Показывать ли на странице заказа кнопку перерасчёта: в заказе есть отгрузка со службой
     * модуля и он ещё не выгружен в ТК. Остальные условия (одна отгрузка, ключ виджета и т.д.)
     * проверяет begin и показывает менеджеру причину отказа.
     * @param Sale\Order $order
     * @return bool
     */
    public static function canShowButton(Sale\Order $order): bool
    {
        if (self::isUnloaded($order)) {
            return false;
        }
        foreach ($order->getShipmentCollection() as $shipment) {
            if (!$shipment->isSystem() && self::isEslProfile($shipment->getDeliveryId())) {
                return true;
            }
        }

        return false;
    }

    /* ----------------------------- actions ----------------------------- */

    public function beginAction($orderId = 0)
    {
        return $this->handle(function () use ($orderId) {
            $order = self::loadOrder($orderId);
            if ($order->getCurrency() !== 'RUB') {
                throw new \RuntimeException(self::msg('ERROR_CURRENCY'));
            }

            $shipment = self::shipment($order);
            $methods = self::shippingMethods($order);
            $offers = self::offers($order);
            $payment = self::paymentType($order);

            // Город отправки, от которого посчитана текущая доставка: выбранный в окне виджета
            // при оформлении (sender_fias, пусто - город из ЛК), иначе параметр профиля.
            if (array_key_exists('sender_fias', $methods)) {
                $from = (string)$methods['sender_fias'];
            } else {
                $profileCity = SenderCities::getByDeliveryId($shipment->getDeliveryId());
                $from = $profileCity ? $profileCity['fias'] : '';
            }
            $senders = ComponentOrder::getWidgetSenderCityOptions();
            if ($senders && !SenderCities::getByFias($from)) {
                // Первый вариант списка - город из ЛК eShopLogistic
                $from = $senders[0]['fias'];
            }

            $token = bin2hex(random_bytes(16));
            self::storeContext($token, [
                'created' => time(),
                'user' => self::userId(),
                'order' => (int)$order->getId(),
                'fingerprint' => self::fingerprint($order),
                'offers' => $offers,
                'payment' => $payment,
            ]);

            return [
                'token' => $token,
                'key' => self::widgetKey($order),
                'offers' => $offers,
                'payment' => $payment,
                'city' => self::currentCity($order),
                'address' => self::currentAddress($order, $shipment),
                'senders' => $senders,
                'from' => $from,
            ];
        });
    }

    public function searchCityAction($orderId = 0, $target = '')
    {
        return $this->handle(function () use ($orderId, $target) {
            self::loadOrder($orderId);
            $target = trim((string)$target);
            if (mb_strlen($target) < 2 || mb_strlen($target) > 100) {
                return [];
            }

            $response = Search::getCity($target);
            $cities = [];
            foreach (($response['data'] ?? []) as $city) {
                if (!is_array($city) || empty($city['fias']) || empty($city['name'])) {
                    continue;
                }
                $cities[] = [
                    'fias' => (string)$city['fias'],
                    'name' => (string)$city['name'],
                    'type' => (string)($city['type'] ?? ''),
                    'region' => (string)($city['region'] ?? ''),
                    'sub_region' => (string)($city['sub_region'] ?? ''),
                    'postal_code' => (string)($city['postal_code'] ?? ''),
                    'services' => is_array($city['services'] ?? null) ? array_values($city['services']) : [],
                ];
            }

            return $cities;
        });
    }

    /** data-controller виджета: отвечает сырым ответом API, как AjaxHandler::widgetDataAction -
     * обёртка Bitrix {status, data} виджету не нужна. orderId/token/sessid приходят в URL
     * (его задаёт admin-delivery.js), тело POST формирует сам виджет.
     */
    public function proxyAction()
    {
        $request = $this->getRequest();
        try {
            $order = self::loadOrder($request->getQuery('orderId'));
            [$token, $context] = self::context($order, $request->getQuery('token'));

            $method = trim((string)$request->getPost('method'));
            if (!in_array($method, self::ALLOWED_METHODS, true)) {
                throw new \RuntimeException(self::msg('ERROR_METHOD'));
            }

            $params = $request->getPostList()->toArray();
            unset($params['method'], $params['sessid']);

            // Виджет шлёт ключ как "<key>:<суффикс>" - суффикс сохраняем, чужой ключ не пропускаем.
            $widgetKey = self::widgetKey($order);
            $requestKey = is_string($params['key'] ?? null) ? $params['key'] : '';
            $params['key'] = explode(':', $requestKey)[0] === $widgetKey ? $requestKey : $widgetKey;

            if (isset($params['from']) && !self::isAllowedSender($params['from'])) {
                throw new \RuntimeException(self::msg('ERROR_SENDER'));
            }

            if ($method === 'widget/calculation') {
                // ApiQuery делает stripslashes() над offers - экранируем, как POST витрины.
                $params['offers'] = addslashes(Json::encode($context['offers']));
                $params['payment'] = $context['payment'];
            }

            $result = AjaxHandler::ApiQuery($method, $params);

            if ($method === 'widget/calculation' && is_array($result) && (int)($result['http_status'] ?? 0) === 200) {
                self::cacheSet(
                    self::calculationKey($token, $params['service'] ?? '', $params['to'] ?? '', $params['from'] ?? ''),
                    ['result' => $result, 'to' => (string)($params['to'] ?? ''), 'from' => (string)($params['from'] ?? '')]
                );
            }

            return new JsonResponse($result ?: []);
        } catch (\Exception $e) {
            $response = new JsonResponse(['success' => false, 'data' => $e->getMessage()]);
            $response->setStatus('400 Bad Request');

            return $response;
        }
    }

    public function saveAction($orderId = 0, $token = '', $selection = '')
    {
        return $this->handle(function () use ($orderId, $token, $selection) {
            $order = self::loadOrder($orderId);
            [$token, $context] = self::context($order, $token);

            $selection = self::parseSelection($selection);
            $service = $selection['service'];
            $mode = $selection['mode'];
            $from = $selection['from'];

            $calculation = self::cacheGet(self::calculationKey($token, $service, $selection['fias'], $from));
            if (!is_array($calculation) || !in_array($mode, ['door', 'terminal'], true)
                || $calculation['to'] !== $selection['fias'] || $calculation['from'] !== $from) {
                throw new \RuntimeException(self::msg('ERROR_REPEAT'));
            }

            $result = $calculation['result'];
            $chosen = self::chooseTariff($result, $selection);
            if (!$chosen) {
                throw new \RuntimeException(self::msg('ERROR_TARIFF'));
            }

            $terminal = $selection['terminal'];
            if ($mode === 'terminal' && ($terminal['code'] === '' || $terminal['address'] === '')) {
                throw new \RuntimeException(self::msg('ERROR_TERMINAL'));
            }
            $address = $selection['address'];
            if ($mode === 'door' && $address === '') {
                throw new \RuntimeException(self::msg('ERROR_ADDRESS'));
            }

            $profile = self::findProfile($service, $mode, $from);
            if (!$profile) {
                throw new \RuntimeException(self::msg('ERROR_PROFILE', [
                    '#SERVICE#' => $selection['name'] !== '' ? $selection['name'] : $service,
                ]));
            }

            $warnings = [];
            $cost = roundEx((float)$chosen['price']['value'], SALE_VALUE_PRECISION);
            $shipment = self::shipment($order);
            $oldTitle = (string)$shipment->getField('DELIVERY_NAME');
            $oldPrice = (float)$shipment->getPrice();

            $props = $order->getPropertyCollection();

            // Местоположение - до смены службы и цены: от него зависят налоги и связанные свойства.
            $location = $props->getDeliveryLocation();
            if ($location) {
                $locationCode = self::findLocationCode($selection['city'], $selection['region']);
                if ($locationCode !== null) {
                    $location->setValue($locationCode);
                } elseif ((string)$location->getValue() !== '') {
                    $warnings[] = self::msg('WARNING_LOCATION', ['#CITY#' => $selection['city']]);
                }
            }
            if ($selection['postcode'] !== '' && ($zip = $props->getDeliveryLocationZip())) {
                $zip->setValue($selection['postcode']);
            }
            self::setProperty($props, 'CITY', $selection['city']);

            if ($mode === 'terminal') {
                if (!self::setProperty($props, 'ESHOPLOGISTIC_PVZ', $terminal['code'] . ', ' . $terminal['address'])) {
                    throw new \RuntimeException(self::msg('ERROR_PVZ_PROPERTY'));
                }
                self::setProperty($props, 'ESHOPLOGISTIC_FULL_ADDRESS', '');
            } else {
                self::setProperty($props, 'ESHOPLOGISTIC_PVZ', '');
                // Dostavista считает и выгружает по своему полю полного адреса; у остальных служб
                // оно должно быть пустым - иначе форма выгрузки возьмёт его вместо "Адреса".
                $isAddressSet = self::setProperty($props, 'ADDRESS', $address);
                if (!$isAddressSet && ($addressProp = $props->getAddress())) {
                    $addressProp->setValue($address);
                    $isAddressSet = true;
                }
                $fullAddress = ($service === 'dostavista' || !$isAddressSet) ? $address : '';
                self::setProperty($props, 'ESHOPLOGISTIC_FULL_ADDRESS', $fullAddress);
            }
            self::setProperty($props, 'ESHOPLOGISTIC_CHOSE_FRAME', '');

            $methods = self::shippingMethods($order);
            $route = $result['data']['debug']['shipping_route'] ?? ($result['debug']['shipping_route'] ?? []);
            $tariffCode = isset($chosen['tariff']['code']) && is_scalar($chosen['tariff']['code']) ? (string)$chosen['tariff']['code'] : '';
            $methods = array_merge($methods, [
                'settlement_to' => self::cut($route['to']['settlement'] ?? $selection['city']),
                'region_to' => self::cut($route['to']['region'] ?? $selection['region']),
                // Перезаписывается всегда: ФИАС прежнего города не должен остаться при смене города
                'city_fias_to' => self::fiasOrEmpty($route['to']['fias'] ?? $selection['fias']),
                'settlement_from' => self::cut($route['from']['settlement'] ?? ''),
                'region_from' => self::cut($route['from']['region'] ?? ''),
                'terminal_tarrif' => $tariffCode !== ''
                    ? ['code' => self::cut($tariffCode), 'name' => self::cut($chosen['tariff']['name'] ?? '')]
                    : '',
                'sender_fias' => SenderCities::getByFias($from) ? $from : '',
            ]);
            self::setProperty($props, 'ESHOPLOGISTIC_SHIPPING_METHODS', json_encode($methods, JSON_UNESCAPED_UNICODE));

            $shipment->setField('CUSTOM_PRICE_DELIVERY', 'Y');
            $r = $shipment->setField('DELIVERY_ID', (int)$profile['ID']);
            if (!$r->isSuccess()) {
                throw new \RuntimeException(implode('; ', $r->getErrorMessages()));
            }
            // Название - как при оформлении (sale.order.ajax): у профиля вместе с родительской службой
            $deliveryService = Sale\Delivery\Services\Manager::getObjectById((int)$profile['ID']);
            if ($deliveryService) {
                $shipment->setField('DELIVERY_NAME', $deliveryService->isProfile() ? $deliveryService->getNameWithParent() : $deliveryService->getName());
            }
            // Фиксированная цена (как "Изменить стоимость" в карточке отгрузки): Bitrix не будет
            // пересчитывать доставку по профилю при следующих правках заказа.
            $r = $shipment->setBasePriceDelivery($cost, true);
            if ($r->isSuccess()) {
                $r = $shipment->setField('PRICE_DELIVERY', $cost);
            }
            if (!$r->isSuccess()) {
                throw new \RuntimeException(implode('; ', $r->getErrorMessages()));
            }

            $r = $order->save();
            if (!$r->isSuccess()) {
                throw new \RuntimeException(implode('; ', $r->getErrorMessages()));
            }

            $time = trim(($chosen['time']['value'] ?? '') . ' ' . ($chosen['time']['unit'] ?? ''));
            Logger::log('ADMIN_DELIVERY_CHANGED', self::msg('LOG_CHANGED', [
                '#ORDER_ID#' => $order->getId(),
                '#OLD#' => $oldTitle . ': ' . $oldPrice,
                '#NEW#' => (string)$shipment->getField('DELIVERY_NAME') . ': ' . $cost,
                '#DETAILS#' => ($mode === 'terminal' ? $terminal['code'] . ', ' . $terminal['address'] : $address)
                    . ($time !== '' ? '; ' . $time : ''),
            ]), \CEventLog::SEVERITY_INFO, $order->getId());

            self::forgetContext($token);

            return ['warnings' => $warnings];
        });
    }

    /* ------------------------------ helpers ----------------------------- */

    /** Выполняет действие, превращая отказ (RuntimeException) в ошибку ответа Bitrix */
    private function handle(callable $callback)
    {
        try {
            return $callback();
        } catch (\Exception $e) {
            $this->addError(new Error($e->getMessage()));

            return null;
        }
    }

    private static function userId(): int
    {
        global $USER;

        return is_object($USER) ? (int)$USER->GetID() : 0;
    }

    /** Заказ с проверкой прав менеджера и условий перерасчёта
     * @param mixed $orderId
     * @return Sale\Order
     */
    private static function loadOrder($orderId): Sale\Order
    {
        global $APPLICATION, $USER;

        $orderId = (int)$orderId;
        $order = $orderId > 0 ? Sale\Order::load($orderId) : null;
        $right = $APPLICATION->GetGroupRight('sale');
        if (!$order || $right < 'U') {
            throw new \RuntimeException(self::msg('ERROR_ACCESS'));
        }
        if ($right < 'W' && !Sale\OrderStatus::canGroupDoOperations($USER->GetUserGroupArray(), $order->getField('STATUS_ID'), ['update'])) {
            throw new \RuntimeException(self::msg('ERROR_ACCESS'));
        }

        if (self::isUnloaded($order)) {
            throw new \RuntimeException(self::msg('ERROR_UNLOADED'));
        }
        self::shipment($order);
        if (self::widgetKey($order) === '') {
            throw new \RuntimeException(self::msg('ERROR_KEY'));
        }

        return $order;
    }

    private static function isUnloaded(Sale\Order $order): bool
    {
        $methods = self::shippingMethods($order);

        return !empty($methods['answer']['order']['id']) || !empty($methods['pending_confirmation']);
    }

    /** Единственная (не системная) отгрузка заказа со службой модуля
     * @param Sale\Order $order
     * @return Sale\Shipment
     */
    private static function shipment(Sale\Order $order): Sale\Shipment
    {
        $shipments = [];
        foreach ($order->getShipmentCollection() as $shipment) {
            if (!$shipment->isSystem()) {
                $shipments[] = $shipment;
            }
        }
        if (count($shipments) !== 1) {
            throw new \RuntimeException(self::msg('ERROR_ONE_SHIPMENT'));
        }
        $shipment = $shipments[0];
        if (!self::isEslProfile($shipment->getDeliveryId())) {
            throw new \RuntimeException(self::msg('ERROR_NOT_ESL'));
        }
        if ($shipment->isShipped()) {
            throw new \RuntimeException(self::msg('ERROR_SHIPPED'));
        }

        return $shipment;
    }

    private static function isEslProfile($deliveryId): bool
    {
        if ((int)$deliveryId <= 0) {
            return false;
        }
        $row = DeliveryTable::getList([
            'filter' => ['=ID' => (int)$deliveryId],
            'select' => ['CODE'],
        ])->fetch();

        return $row && strpos((string)$row['CODE'], Config::DELIVERY_CODE . ':') === 0;
    }

    private static function widgetKey(Sale\Order $order): string
    {
        return trim((string)Option::get(Config::MODULE_ID, 'widget_key', '', $order->getSiteId()));
    }

    private static function shippingMethods(Sale\Order $order): array
    {
        foreach ($order->getPropertyCollection() as $property) {
            if ($property->getField('CODE') === 'ESHOPLOGISTIC_SHIPPING_METHODS') {
                $decoded = json_decode((string)$property->getValue(), true);

                return is_array($decoded) ? $decoded : [];
            }
        }

        return [];
    }

    /** Товары заказа в формате offers виджета - тем же кодом, что и расчёт профилей доставки */
    private static function offers(Sale\Order $order): array
    {
        $offers = Json::decode(OrderHandler::getCurrentBasketItems($order->getBasket()));
        if (!$offers) {
            throw new \RuntimeException(self::msg('ERROR_NO_ITEMS'));
        }

        return $offers;
    }

    /** Тип оплаты для API по платёжной системе заказа (настройки "Типы оплаты" модуля) */
    private static function paymentType(Sale\Order $order): string
    {
        $types = (new Config())->getPaymentTypes();
        $map = [
            'card' => 'card',
            'cache' => 'cash',
            'cashless' => 'cashless',
            'prepay' => 'prepay',
            'payment_upon_receipt' => 'payment_upon_receipt',
        ];
        foreach ($order->getPaymentCollection() as $payment) {
            $paySystemId = (string)$payment->getPaymentSystemId();
            foreach ($map as $option => $type) {
                if (in_array($paySystemId, $types[$option] ?? [], true)) {
                    return $type;
                }
            }
        }

        return 'card';
    }

    /** Отпечаток данных заказа, от которых зависит расчёт: если менеджер или покупатель изменил
     * заказ после начала расчёта, выбранная в окне доставка уже не соответствует заказу.
     */
    private static function fingerprint(Sale\Order $order): string
    {
        $props = [];
        foreach ($order->getPropertyCollection() as $property) {
            $props[$property->getPropertyId()] = $property->getValue();
        }
        $payments = [];
        foreach ($order->getPaymentCollection() as $payment) {
            $payments[] = [$payment->getPaymentSystemId(), $payment->isPaid()];
        }
        $shipment = self::shipment($order);

        return md5(serialize([
            self::offers($order),
            $props,
            $payments,
            $order->getCurrency(),
            $order->getPersonTypeId(),
            $shipment->getDeliveryId(),
            (float)$shipment->getField('BASE_PRICE_DELIVERY'),
        ]));
    }

    private static function currentCity(Sale\Order $order): string
    {
        $props = $order->getPropertyCollection();
        foreach ($props as $property) {
            if ($property->getField('CODE') === 'CITY' && trim((string)$property->getValue()) !== '') {
                return trim((string)$property->getValue());
            }
        }

        $location = $props->getDeliveryLocation();
        $code = $location ? (string)$location->getValue() : '';
        if ($code !== '') {
            $row = Sale\Location\LocationTable::getList([
                'filter' => ['=CODE' => $code, '=NAME.LANGUAGE_ID' => 'ru'],
                'select' => ['LOCATION_NAME' => 'NAME.NAME'],
            ])->fetch();
            if ($row) {
                return (string)$row['LOCATION_NAME'];
            }
        }

        return '';
    }

    /** Адрес для курьера, с которого начинается окно: для ПВЗ поле "Адрес" обычно содержит адрес
     * пункта выдачи (на чекауте его подставляет ComponentOrder::saleOrderPropertyPvzFill), курьеру он не подходит.
     */
    private static function currentAddress(Sale\Order $order, Sale\Shipment $shipment): string
    {
        $values = [];
        foreach ($order->getPropertyCollection() as $property) {
            $values[(string)$property->getField('CODE')] = trim((string)$property->getValue());
        }
        $row = DeliveryTable::getList([
            'filter' => ['=ID' => $shipment->getDeliveryId()],
            'select' => ['CODE'],
        ])->fetch();
        $isTerminal = $row && substr((string)$row['CODE'], -5) === '_term';

        if (!$isTerminal && ($values['ESHOPLOGISTIC_FULL_ADDRESS'] ?? '') !== '') {
            return $values['ESHOPLOGISTIC_FULL_ADDRESS'];
        }
        $address = $values['ADDRESS'] ?? '';
        if ($address === '' && ($addressProp = $order->getPropertyCollection()->getAddress())) {
            $address = trim((string)$addressProp->getValue());
        }
        if ($isTerminal && $address !== '') {
            $pvz = $values['ESHOPLOGISTIC_PVZ'] ?? '';
            $pvzAddress = trim((string)(explode(',', $pvz, 2)[1] ?? ''));
            if ($pvzAddress !== '' && ($address === $pvzAddress || $address === $pvz)) {
                return '';
            }
        }

        return $address;
    }

    /** Город отправки из окна: город из ЛК eShopLogistic или из списка "Города отправки" */
    private static function isAllowedSender($from): bool
    {
        if (!is_string($from)) {
            return false;
        }
        if ($from === '' || SenderCities::getByFias($from)) {
            return true;
        }
        foreach (ComponentOrder::getWidgetSenderCityOptions() as $option) {
            if ($option['fias'] === $from) {
                return true;
            }
        }

        return false;
    }

    /* --- контекст расчёта (сессия менеджера) и результаты расчётов (кэш) --- */

    private static function storeContext(string $token, array $context): void
    {
        $session = Application::getInstance()->getSession();
        $all = $session->get(self::SESSION_KEY);
        $all = is_array($all) ? $all : [];
        foreach ($all as $key => $item) {
            if (!is_array($item) || time() - (int)($item['created'] ?? 0) > self::TTL) {
                unset($all[$key]);
            }
        }
        $all[$token] = $context;
        $session->set(self::SESSION_KEY, array_slice($all, -self::MAX_CONTEXTS, null, true));
    }

    private static function forgetContext(string $token): void
    {
        $session = Application::getInstance()->getSession();
        $all = $session->get(self::SESSION_KEY);
        if (is_array($all)) {
            unset($all[$token]);
            $session->set(self::SESSION_KEY, $all);
        }
    }

    /** @return array [token, context] */
    private static function context(Sale\Order $order, $token): array
    {
        $token = is_string($token) ? $token : '';
        $all = preg_match('/^[a-f0-9]{32}$/', $token) ? Application::getInstance()->getSession()->get(self::SESSION_KEY) : null;
        $context = is_array($all) ? ($all[$token] ?? null) : null;
        if (!is_array($context) || time() - (int)$context['created'] > self::TTL) {
            throw new \RuntimeException(self::msg('ERROR_EXPIRED'));
        }
        if ($context['user'] !== self::userId() || $context['order'] !== (int)$order->getId()
            || $context['fingerprint'] !== self::fingerprint($order)) {
            throw new \RuntimeException(self::msg('ERROR_CHANGED'));
        }

        return [$token, $context];
    }

    private static function calculationKey(string $token, $service, $to, $from): string
    {
        return 'calc_' . md5(serialize([$token, (string)$service, (string)$to, (string)$from]));
    }

    private static function cacheGet(string $key)
    {
        $cache = Cache::createInstance();

        return $cache->initCache(self::TTL, $key, self::CACHE_DIR) ? $cache->getVars() : null;
    }

    private static function cacheSet(string $key, $value): void
    {
        $cache = Cache::createInstance();
        $cache->clean($key, self::CACHE_DIR);
        if ($cache->startDataCache(self::TTL, $key, self::CACHE_DIR)) {
            $cache->endDataCache($value);
        }
    }

    /* ------------------------------- save ------------------------------- */

    private static function parseSelection($raw): array
    {
        $selection = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($selection)) {
            throw new \RuntimeException(self::msg('ERROR_NO_SELECTION'));
        }

        $result = [];
        foreach (['service', 'name', 'mode', 'price', 'tariff', 'fias', 'city', 'region', 'postcode', 'from', 'address'] as $field) {
            $value = $selection[$field] ?? '';
            if (!is_scalar($value)) {
                throw new \RuntimeException(self::msg('ERROR_BAD_DATA'));
            }
            $result[$field] = trim((string)$value);
        }

        $terminal = $selection['terminal'] ?? [];
        if (!is_array($terminal)) {
            throw new \RuntimeException(self::msg('ERROR_BAD_DATA'));
        }
        $result['terminal'] = [
            'code' => is_scalar($terminal['code'] ?? null) ? trim((string)$terminal['code']) : '',
            'address' => is_scalar($terminal['address'] ?? null) ? trim((string)$terminal['address']) : '',
        ];

        return $result;
    }

    /** Тариф из сохранённого расчёта, совпадающий с выбранным в окне по коду и цене */
    private static function chooseTariff(array $result, array $selection): ?array
    {
        $mode = $selection['mode'];
        $data = $result['data'] ?? [];
        $candidates = is_array($data['tariffs'][$mode] ?? null) ? array_values($data['tariffs'][$mode]) : [];
        $candidates[] = $data[$mode] ?? [];
        if ($mode === 'terminal') {
            foreach (($data['terminals'] ?? []) as $terminal) {
                if (is_array($terminal) && (string)($terminal['code'] ?? '') === $selection['terminal']['code']) {
                    $candidates[] = array_merge(is_array($data['terminal'] ?? null) ? $data['terminal'] : [], $terminal);
                }
            }
        }

        $chosen = null;
        foreach ($candidates as $candidate) {
            if (!is_array($candidate) || !isset($candidate['price']['value']) || !is_numeric($candidate['price']['value'])) {
                continue;
            }
            if ((string)($candidate['tariff']['code'] ?? '') === $selection['tariff']
                && abs((float)$candidate['price']['value'] - (float)$selection['price']) < 0.001
                && (float)$candidate['price']['value'] >= 0) {
                $chosen = $candidate;
            }
        }

        return $chosen;
    }

    /** Активный профиль доставки модуля для службы и типа доставки. Профилей одной службы может
     * быть несколько - по одному на город отправки (см. ComponentOrder::findProfileBySenderCity).
     */
    private static function findProfile(string $service, string $mode, string $from): ?array
    {
        $code = $service;
        if (strpos($code, 'custom') !== false && count(explode('-', $code)) > 1) {
            $code = 'custom';
        }
        $code = Config::DELIVERY_CODE . ':' . $code . '_' . ($mode === 'door' ? 'door' : 'term');

        $parentIds = [];
        $rsParent = DeliveryTable::getList([
            'filter' => ['=ACTIVE' => 'Y', '=CODE' => Config::DELIVERY_CODE],
            'select' => ['ID'],
        ]);
        while ($parent = $rsParent->fetch()) {
            $parentIds[] = (int)$parent['ID'];
        }
        if (!$parentIds) {
            return null;
        }

        $sender = SenderCities::getByFias($from);
        $wanted = $sender ? $sender['fias'] : '';
        $found = null;
        $rsProfile = DeliveryTable::getList([
            'filter' => ['=ACTIVE' => 'Y', '@PARENT_ID' => $parentIds, '=CODE' => $code],
            'select' => ['ID', 'CODE', 'CONFIG'],
            'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
        ]);
        while ($profile = $rsProfile->fetch()) {
            $profileCity = SenderCities::getFromConfig($profile['CONFIG'] ?? null);
            if (($profileCity ? $profileCity['fias'] : '') === $wanted) {
                return $profile;
            }
            $found = $found ?: $profile;
        }

        return $found;
    }

    /** Код местоположения Bitrix для населённого пункта из поиска eShopLogistic: по названию,
     * при нескольких совпадениях - по региону среди родителей. null - однозначно не найдено.
     */
    private static function findLocationCode(string $city, string $region): ?string
    {
        if ($city === '') {
            return null;
        }

        $candidates = [];
        $rs = Sale\Location\LocationTable::getList([
            'filter' => [
                '=NAME.NAME_UPPER' => ToUpper($city),
                '=NAME.LANGUAGE_ID' => 'ru',
                '@TYPE.CODE' => ['CITY', 'VILLAGE'],
            ],
            'select' => ['CODE', 'LEFT_MARGIN', 'RIGHT_MARGIN'],
            'limit' => 20,
        ]);
        while ($row = $rs->fetch()) {
            $candidates[] = $row;
        }
        if (count($candidates) === 1) {
            return (string)$candidates[0]['CODE'];
        }

        $regionWord = ToLower(trim((string)strtok($region, ' ')));
        if ($regionWord === '') {
            return null;
        }
        $matched = [];
        foreach ($candidates as $candidate) {
            $rsParent = Sale\Location\LocationTable::getList([
                'filter' => [
                    '<LEFT_MARGIN' => $candidate['LEFT_MARGIN'],
                    '>RIGHT_MARGIN' => $candidate['RIGHT_MARGIN'],
                    '=NAME.LANGUAGE_ID' => 'ru',
                ],
                'select' => ['PARENT_NAME' => 'NAME.NAME'],
            ]);
            while ($parent = $rsParent->fetch()) {
                if (mb_strpos(ToLower((string)$parent['PARENT_NAME']), $regionWord) !== false) {
                    $matched[] = (string)$candidate['CODE'];
                    break;
                }
            }
        }

        return count($matched) === 1 ? $matched[0] : null;
    }

    /** @return bool есть ли у заказа свойство с таким кодом */
    private static function setProperty($props, string $code, string $value): bool
    {
        foreach ($props as $property) {
            if ($property->getField('CODE') === $code) {
                $property->setValue($value);

                return true;
            }
        }

        return false;
    }

    /** ФИАС города в нижнем регистре или '', если значение не похоже на ФИАС */
    private static function fiasOrEmpty($value)
    {
        $value = is_scalar($value) ? strtolower(trim((string)$value)) : '';
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value) ? $value : '';
    }

    private static function cut($value): string
    {
        return is_scalar($value) ? mb_substr((string)$value, 0, 255) : '';
    }
}
