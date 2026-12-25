<?php

namespace Eshoplogistic\Delivery\Helpers;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Sale;
use Eshoplogistic\Delivery\Api\Additional;
use Eshoplogistic\Delivery\Api\Site;
use Eshoplogistic\Delivery\Config;

/** Данные выгрузки заказа в ТК по умолчанию - из заказа и настроек модуля.
 *
 * Один источник значений для двух сценариев:
 * - форма выгрузки (lib/view/unloading/form.php) берёт отсюда значения полей;
 * - автовыгрузка берёт toRequest() - тот же массив, что форма отправляет POST-ом
 *   (Unloading::params_delivery_init), если менеджер ничего в ней не поменял.
 *
 * toFormFields() повторяет поля формы в порядке разметки (вкладки "Данные получателя" ->
 * "Данные отправителя" -> "Дополнительные услуги" -> "Грузовые места" -> скрытые поля):
 * при одинаковых именах PHP берёт последнее значение, как и из POST. Меняете поля формы -
 * поменяйте и toFormFields(), иначе ручная выгрузка и автовыгрузка разойдутся.
 */
class ExportDataBuilder
{
    /** Настройки "откуда брать данные получателя" (блок "Автоматические действия"): ID свойств
     * заказа через запятую, берётся первое заполненное в заказе. Не выбрано или все пустые -
     * как раньше: по кодам свойств (name/FIO, phone/PHONE, email/EMAIL, COMPANY), ИНН не
     * подставляется. RECEIVER_INN - не код свойства, а ИНН получателя для формы. */
    const RECEIVER_PROPERTY_OPTIONS = array(
        'FIO' => 'receiver-name-props',
        'PHONE' => 'receiver-phone-props',
        'EMAIL' => 'receiver-email-props',
        'COMPANY' => 'receiver-company-props',
        'RECEIVER_INN' => 'receiver-inn-props',
    );

    /** Правила видимости формы - копия ESL_UNLOADING_VISIBILITY_RULES из install/js/admin.js,
     * правьте оба места: [контроллер, значения, при которых поля видны, поля, ТК или null - все,
     * disable - скрытое поле ещё и не отправляется].
     */
    private const VISIBILITY_RULES = array(
        array('delivery_type', array('terminal'), array('terminal-code', 'terminal-address'), null, false),
        array('delivery_type', array('door'), array('receiver-street', 'receiver-house', 'receiver-room', 'delivery[location_to][comment]', 'receiver-district'), null, false),
        array('order[combine_places][apply]', array('1'), array('order[combine_places][dimensions]', 'order[combine_places][weight]'), null, false),
        array('pick_up', array('0'), array('sender-terminal'), null, false),
        array('pick_up', array('1'), array('sender-region', 'sender-city', 'sender-street', 'sender-house', 'sender-room'), null, false),
        array('sender[identity][type]', array('3'), array('sender[identity][document_type]', 'sender[identity][series]', 'sender[identity][number]', 'sender[identity][date]', 'sender[name]', 'sender[last_name]', 'sender[patronymic]'), 'pecom', true),
        array('sender[identity][type]', array('1', '2'), array('sender[requisites][name]', 'sender[requisites][inn]'), 'pecom', true),
        array('receiver[identity][type]', array('3'), array('receiver[last_name]', 'delivery[simplified_issuance]'), 'pecom', true),
        array('receiver[identity][type]', array('1', '2'), array('receiver[company]', 'receiver[requisites][inn]'), 'pecom', true),
        array('sender[legal]', array('1'), array('sender[company]', 'sender[identity][type]', 'sender[requisites][inn]', 'sender[requisites][kpp]'), 'baikal', true),
        array('sender[legal]', array('2'), array('sender[identity][series]', 'sender[identity][number]'), 'baikal', true),
        array('receiver[legal]', array('1'), array('receiver[identity][document_type]', 'receiver[identity][passport_series]', 'receiver[identity][passport_number]'), 'delline', true),
        array('receiver[legal]', array('2', '3'), array('receiver[requisites][inn]'), 'delline', true),
        array('receiver[legal]', array('3'), array('receiver[identity][type]'), 'delline', true),
        array('payment_type', array('already_paid'), array('delivery[take_payment]'), null, false),
    );

    /** @var Sale\Order */
    private $order;
    /** @var array ключи RECEIVER_PROPERTY_OPTIONS, взятые из выбранных в настройках свойств */
    private $mappedProperties = array();
    /** @var array CSaleOrder::GetByID() */
    private $orderData;
    private $orderItems = array();
    private $orderShipping = array();
    /** @var array значения свойств заказа по коду (+ FIO/PHONE/EMAIL с учётом name/phone/email) */
    private $properties = array();
    private $shippingMethods = array();
    /** @var array ['name' => код ТК, 'type' => door|terminal] */
    private $typeMethod;
    private $regionTo = '';
    /** @var string город получателя: settlement_to из расчёта при оформлении, иначе свойство CITY */
    private $cityTo = '';
    /** @var string ФИАС города получателя из расчёта при оформлении (city_fias_to) или '' */
    private $cityFiasTo = '';
    private $parsedAddress = array('street' => '', 'building' => '', 'room' => '');
    private $addressShipping = array();
    private $paymentTypeDefault;
    private $pickupDefault;
    private $senderDefaults;
    private $profileSenderCity;
    private $fieldDelivery;
    private $additionalFields;
    private $fulfillment;

    private function __construct()
    {
    }

    /** null - заказа нет или его доставка не от eShopLogistic
     * @param int $orderId
     * @return self|null
     */
    public static function create($orderId)
    {
        $orderId = (int)$orderId;
        if ($orderId <= 0 || !Loader::includeModule('sale')) {
            return null;
        }
        $order = Sale\Order::load($orderId);
        if (!$order) {
            return null;
        }
        $orderData = \CSaleOrder::GetByID($orderId);
        if (!$orderData || stripos((string)$orderData['DELIVERY_ID'], Config::DELIVERY_CODE) === false) {
            return null;
        }

        $builder = new self();
        $builder->order = $order;
        $builder->orderData = $orderData;
        $builder->init();

        return $builder;
    }

    private function init()
    {
        $order = $this->order;
        $orderData = $this->orderData;
        // Каталог нужен только чтобы дочитать вес/габариты с карточки товара
        $hasCatalog = Loader::includeModule('catalog');

        foreach ($order->getBasket() as $item) {
            // getWeight()/DIMENSIONS могут вернуть числовую строку вида "0.00" - она не empty(),
            // поэтому сравниваем как числа, а не через empty()/приведение к bool.
            $weight = (float)$item->getWeight();
            $dimensionsField = $item->getField('DIMENSIONS');
            $dimensions = $dimensionsField ? unserialize($dimensionsField, ['allowed_classes' => false]) : [];
            $width = (float)($dimensions['WIDTH'] ?? 0);
            $length = (float)($dimensions['LENGTH'] ?? 0);
            $height = (float)($dimensions['HEIGHT'] ?? 0);

            // Вес/габариты в корзине заказа - это снимок на момент добавления товара в
            // корзину. Если на карточке товара их выставили/изменили позже, в уже
            // оформленном заказе они остаются пустыми - подтягиваем актуальные значения
            // с карточки товара.
            if ($hasCatalog && ($weight <= 0 || $width <= 0 || $length <= 0 || $height <= 0)) {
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

            $this->orderItems[] = [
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

        foreach ($order->getShipmentCollection()->getNotSystemItems() as $shipment) {
            $this->orderShipping = [
                'id' => $shipment->getField('DELIVERY_ID'),
                'name' => $orderData['DELIVERY_ID'],
                'title' => $shipment->getField('DELIVERY_NAME'),
                'total' => $shipment->getField('BASE_PRICE_DELIVERY'),
                'tax' => $shipment->getField('DISCOUNT_PRICE'),
            ];
        }

        $propertyAddress = '';
        $propertyAddressPVZ = '';
        $shippingMethods = null;
        $propertyCodeValue = [];
        $propertyIdValue = [];
        foreach ($order->getPropertyCollection() as $propertyItem) {
            $propertyCode = $propertyItem->getField("CODE");
            $propertyIdValue[(string)$propertyItem->getField('ORDER_PROPS_ID')] = $propertyItem->getValue();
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

        $propertyCodeValue['FIO'] = $propertyCodeValue['name'] ?? $propertyCodeValue['FIO'] ?? null;
        $propertyCodeValue['PHONE'] = $propertyCodeValue['phone'] ?? $propertyCodeValue['PHONE'] ?? null;
        $propertyCodeValue['EMAIL'] = $propertyCodeValue['email'] ?? $propertyCodeValue['EMAIL'] ?? null;
        $propertyCodeValue['RECEIVER_INN'] = '';
        $this->mappedProperties = array();
        foreach (self::RECEIVER_PROPERTY_OPTIONS as $key => $optionName) {
            $value = self::firstFilledProperty($propertyIdValue, (string)Option::get(Config::MODULE_ID, $optionName));
            if ($value !== null) {
                $propertyCodeValue[$key] = $value;
                $this->mappedProperties[$key] = true;
            }
        }
        // ИНН вводят с пробелами - ТК и проверка формы ждут только цифры
        if (preg_match('/^[\d\s]+$/u', $propertyCodeValue['RECEIVER_INN'])) {
            $propertyCodeValue['RECEIVER_INN'] = preg_replace('/\s+/u', '', $propertyCodeValue['RECEIVER_INN']);
        }
        $this->properties = $propertyCodeValue;
        // Свойство может хранить null/строку не-JSON - для остального кода это "нет данных"
        $this->shippingMethods = is_array($shippingMethods) ? $shippingMethods : array();

        $shippingHelper = new ShippingHelper();
        $deliveryCode = $this->orderShipping['name'] ?? '';
        $this->typeMethod = [
            'name' => $shippingHelper->getSlugMethod($deliveryCode),
            'type' => $shippingHelper->getTypeMethod($deliveryCode),
        ];
        $carrier = (string)$this->typeMethod['name'];
        $type = $this->typeMethod['type'];

        // region_to сохраняется в ESHOPLOGISTIC_SHIPPING_METHODS только если заказ прошёл расчёт
        // доставки на чекауте (calculatehandler.php). Для заказов без такого расчёта (например,
        // оформленных вручную в админке) региона там нет - резолвим его по городу заказа через тот
        // же API (locality/search), что и при расчёте.
        // Город получателя - тот, по которому API посчитал доставку при оформлении (settlement_to,
        // ComponentOrder::saveRealCalculationRoute): его API определил по полям адреса из настроек
        // модуля, а свойство "Город" магазин может не использовать (там остаётся значение по
        // умолчанию). Нет расчёта (заказ из админки, заказ до 4.1.41) - свойство CITY, как раньше.
        $settlementTo = trim((string)($this->shippingMethods['settlement_to'] ?? ''));
        $this->cityTo = $settlementTo !== '' ? $settlementTo : (string)($propertyCodeValue['CITY'] ?? '');
        $cityFiasTo = trim((string)($this->shippingMethods['city_fias_to'] ?? ''));
        $this->cityFiasTo = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $cityFiasTo) ? $cityFiasTo : '';

        $this->regionTo = (string)($this->shippingMethods['region_to'] ?? '');
        if ($this->regionTo === '' && $this->cityTo !== '') {
            $resolvedCity = LocationHandler::resolveCityFromText($this->cityTo);
            $this->regionTo = (string)($resolvedCity['parsedCity']['region'] ?? '');
        }

        // В заказе адрес хранится одной строкой (покупатель пишет улицу/дом/квартиру как придётся
        // на чекауте) - для ПВЗ дом/квартира не нужны, поэтому разбираем строку только для доставки
        // курьером. Полю "Улица" в форме оставляем разобранную улицу, а не всю строку целиком.
        if ($type === 'door' && $propertyAddress !== '') {
            $this->parsedAddress = AddressParser::parse(
                (string)$propertyAddress,
                '',
                $this->cityTo,
                $this->regionTo
            );
        }

        // Значения по умолчанию из настроек ТК (options.php, раздел "Настройки транспортных компаний").
        $this->paymentTypeDefault = Option::get(Config::MODULE_ID, 'payment_type-' . $carrier);
        $this->pickupDefault = Config::isCarrierFeatureEnabled('pickup_terminal', $carrier)
            ? Option::get(Config::MODULE_ID, 'type_delivery_from_tk-' . $carrier)
            : null;

        $this->initSenderDefaults();

        if ($type === 'door') {
            $this->addressShipping['terminal_address'] = $propertyAddress;
            $this->addressShipping['terminal_code'] = explode(',', (string)$propertyAddressPVZ)[0];
        }
        if ($type === 'terminal') {
            // ESHOPLOGISTIC_PVZ хранится как "код, адрес" (см. script.js: e.dataset.code+', '+pvzTitle) -
            // код нужен отдельно для terminal_code, в адрес его дублировать не нужно.
            $pvzParts = explode(',', (string)$propertyAddressPVZ, 2);
            $this->addressShipping['terminal_code'] = trim($pvzParts[0] ?? '');
            $this->addressShipping['terminal_address'] = trim($pvzParts[1] ?? '');
        }

        $this->initFieldDelivery();
    }

    /** Данные отправителя по умолчанию - из настроек модуля. Если у заказа свой
     * город-отправитель (Helpers\SenderCities) и он не совпадает с городом из настроек, адрес
     * и терминал отправки из настроек относятся к другому складу: подставляем город и регион
     * профиля, а улицу/дом/офис и терминал оставляем пустыми - их заполняет менеджер.
     */
    private function initSenderDefaults()
    {
        $carrier = (string)$this->typeMethod['name'];
        $this->senderDefaults = [
            'region' => (string)Option::get(Config::MODULE_ID, 'sender-region'),
            'city' => (string)Option::get(Config::MODULE_ID, 'sender-city'),
            'street' => (string)Option::get(Config::MODULE_ID, 'sender-street'),
            'house' => (string)Option::get(Config::MODULE_ID, 'sender-house'),
            'room' => (string)Option::get(Config::MODULE_ID, 'sender-room'),
            'terminal' => Config::isCarrierFeatureEnabled('pickup_terminal', $carrier)
                ? (string)Option::get(Config::MODULE_ID, 'sender-terminal-' . $carrier)
                : '',
        ];
        // В режиме виджета город отправки выбирает покупатель - он сохранён в
        // ESHOPLOGISTIC_SHIPPING_METHODS.sender_fias (пусто - город из ЛК) и главнее параметра профиля.
        $profileSenderCity = array_key_exists('sender_fias', $this->shippingMethods)
            ? SenderCities::getByFias((string)$this->shippingMethods['sender_fias'])
            : SenderCities::getByDeliveryId($this->orderShipping['id'] ?? 0);
        if ($profileSenderCity && mb_strtolower(trim($this->senderDefaults['city'])) !== mb_strtolower($profileSenderCity['name'])) {
            $this->senderDefaults = [
                'region' => $profileSenderCity['region'],
                'city' => $profileSenderCity['name'],
                'street' => '',
                'house' => '',
                'room' => '',
                'terminal' => '',
            ];
            $this->profileSenderCity = $profileSenderCity;
        }
    }

    /** Поля выгрузки текущей ТК (ExportFileds::exportFields) с подстановкой данных заказа */
    private function initFieldDelivery()
    {
        $carrier = (string)$this->typeMethod['name'];
        $exportFields = new ExportFileds();
        $fieldDelivery = $exportFields->exportFields(mb_strtolower($carrier), $this->shippingMethods, (string)$this->typeMethod['type']);

        if ($carrier === 'dpd') {
            $fieldDelivery['receiver']['email||text||' . Loc::getMessage('ADDFIELDS_EMAIL_RECEIVER')] = $this->properties['EMAIL'] ?? '';
        }

        // ПЭК: наименование компании получателя - из свойства заказа; есть компания - по умолчанию
        // получатель юрлицо, иначе физлицо (как в WP 3.2.06).
        // Компания и ИНН получателя (настройки "из свойств заказа"). Тип получателя - по ИНН:
        // 10 цифр - юрлицо, 12 - ИП; иначе поле ИНН на форме скрыто и не уйдёт в ТК.
        $receiverInn = (string)($this->properties['RECEIVER_INN'] ?? '');
        $innType = strlen($receiverInn) === 10 && ctype_digit($receiverInn) ? 'legal'
            : (strlen($receiverInn) === 12 && ctype_digit($receiverInn) ? 'ip' : null);
        if ($receiverInn !== '') {
            $requisites = in_array($carrier, array('pecom', 'delline', 'baikal'), true)
                || ($carrier === 'kit' && !empty($this->mappedProperties['RECEIVER_INN']));
            if ($requisites) {
                // У КИТ в поле уже ИНН из настроек КИТ - выбранное свойство заказа важнее
                self::setFieldDefault($fieldDelivery, 'receiver[requisites]', 'inn', $receiverInn, $carrier === 'kit');
            }
        }
        if ($carrier === 'delline' && $innType !== null) {
            self::selectFieldDefault($fieldDelivery, 'receiver', 'legal', $innType === 'legal' ? '3' : '2');
        }
        if ($carrier === 'kit') {
            $mappedCompany = !empty($this->mappedProperties['COMPANY']) ? trim((string)$this->properties['COMPANY']) : '';
            if ($mappedCompany !== '') {
                self::setFieldDefault($fieldDelivery, 'receiver', 'company', $mappedCompany, true);
            }
            if ($innType !== null && !empty($this->mappedProperties['RECEIVER_INN'])) {
                self::selectFieldDefault($fieldDelivery, 'receiver', 'legal', $innType === 'legal' ? '3' : '2');
            }
        }
        // Байкал: ОПФ из справочника ТК - однозначно только ИП; ООО/АО менеджер выбирает сам
        if ($carrier === 'baikal' && $innType === 'ip') {
            self::selectFieldDefault($fieldDelivery, 'receiver[identity]', 'type', '9');
        }

        if ($carrier === 'pecom') {
            $receiverCompany = trim((string)($this->properties['COMPANY'] ?? ''));
            // Фамилия физлица-получателя обязательна для ПЭК ("Не указано имя или фамилия
            // получателя"), а в заказе Битрикса Ф.И.О. - одно поле: берём первое слово,
            // если слов хотя бы два (полное Ф.И.О. уходит в receiver-name, как в WP).
            $fioWords = preg_split('/\s+/u', trim((string)($this->properties['FIO'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
            $receiverLastName = count($fioWords) >= 2 ? $fioWords[0] : '';
            foreach ($fieldDelivery['receiver'] ?? [] as $key => $value) {
                if (strpos($key, 'company||') === 0) {
                    $fieldDelivery['receiver'][$key] = $receiverCompany;
                }
                if (strpos($key, 'last_name||') === 0 && $value === '') {
                    $fieldDelivery['receiver'][$key] = $receiverLastName;
                }
            }
            foreach ($fieldDelivery['receiver[identity]'] ?? [] as $key => $value) {
                if (strpos($key, 'type||') === 0 && is_array($value)) {
                    $default = $innType === 'ip' ? '2' : ($innType === 'legal' || $receiverCompany !== '' ? '1' : '3');
                    $fieldDelivery['receiver[identity]'][$key] = isset($value[$default]) ? [$default => $value[$default]] + $value : $value;
                }
            }
        }

        // Почта России: индекс адреса доставки по умолчанию - из индекса заказа (как в WP 3.2.15).
        if ($carrier === 'postrf' && isset($fieldDelivery['delivery[location_to][address]'])) {
            $zipProperty = $this->order->getPropertyCollection()->getDeliveryLocationZip();
            $zip = $zipProperty ? trim((string)$zipProperty->getValue()) : '';
            foreach ($fieldDelivery['delivery[location_to][address]'] as $key => $value) {
                if (strpos($key, 'index||') === 0 && $value === '') {
                    $fieldDelivery['delivery[location_to][address]'][$key] = $zip;
                }
            }
        }

        $this->fieldDelivery = $fieldDelivery;
    }

    public function getOrder()
    {
        return $this->order;
    }

    public function getOrderData()
    {
        return $this->orderData;
    }

    /** Грузовые места: товары корзины, вес в кг, габариты в см */
    public function getOrderItems()
    {
        return $this->orderItems;
    }

    public function getOrderShipping()
    {
        return $this->orderShipping;
    }

    public function getProperties()
    {
        return $this->properties;
    }

    public function getShippingMethods()
    {
        return $this->shippingMethods;
    }

    /** @return array ['name' => код ТК, 'type' => door|terminal] */
    public function getTypeMethod()
    {
        return $this->typeMethod;
    }

    /** Значение по умолчанию текстового поля ExportFileds::exportFields() ("name||type||Подпись")
     * @param array $fieldDelivery
     * @param string $group
     * @param string $name
     * @param string $value
     * @param bool $override заменить и непустое (значение из настроек ТК)
     */
    private static function setFieldDefault(array &$fieldDelivery, $group, $name, $value, $override = false)
    {
        foreach ($fieldDelivery[$group] ?? array() as $key => $current) {
            if (strpos($key, $name . '||') === 0 && !is_array($current) && ($override || (string)$current === '')) {
                $fieldDelivery[$group][$key] = $value;
            }
        }
    }

    /** Выбор по умолчанию в списке ExportFileds::exportFields(): форма выбирает первый пункт
     * @param array $fieldDelivery
     * @param string $group
     * @param string $name
     * @param string $value ключ пункта; нет такого пункта - список не меняется
     */
    private static function selectFieldDefault(array &$fieldDelivery, $group, $name, $value)
    {
        foreach ($fieldDelivery[$group] ?? array() as $key => $options) {
            if (strpos($key, $name . '||') === 0 && is_array($options) && isset($options[$value])) {
                $fieldDelivery[$group][$key] = array($value => $options[$value]) + $options;
            }
        }
    }

    /** Первое заполненное значение из свойств заказа, выбранных в настройке
     * @param array $propertyIdValue ID свойства => значение
     * @param string $selectedIds ID через запятую
     * @return string|null null - ничего не выбрано или всё пусто
     */
    private static function firstFilledProperty(array $propertyIdValue, $selectedIds)
    {
        foreach (explode(',', $selectedIds) as $id) {
            $id = trim($id);
            $value = $id !== '' && isset($propertyIdValue[$id]) && is_scalar($propertyIdValue[$id])
                ? trim((string)$propertyIdValue[$id]) : '';
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    public function getCarrier()
    {
        return (string)$this->typeMethod['name'];
    }

    public function getRegionTo()
    {
        return $this->regionTo;
    }

    /** @return string город получателя (см. $cityTo) */
    public function getCityTo()
    {
        return $this->cityTo;
    }

    /** @return string ФИАС города получателя из расчёта при оформлении или '' */
    public function getCityFiasTo()
    {
        return $this->cityFiasTo;
    }

    /** @return array ['street', 'building', 'room'] - пусто, кроме доставки курьером */
    public function getParsedAddress()
    {
        return $this->parsedAddress;
    }

    /** @return array ['terminal_code', 'terminal_address'] */
    public function getAddressShipping()
    {
        return $this->addressShipping;
    }

    public function getSenderDefaults()
    {
        return $this->senderDefaults;
    }

    /** Город-отправитель профиля, если он заменил адрес отправителя из настроек, иначе null */
    public function getProfileSenderCity()
    {
        return $this->profileSenderCity;
    }

    public function getFieldDelivery()
    {
        return $this->fieldDelivery;
    }

    /** Доп. услуги ТК (Api\Additional) - запрос к API, поэтому только по требованию */
    public function getAdditionalFields()
    {
        if ($this->additionalFields === null) {
            $additional = new Additional();
            $this->additionalFields = $additional->sendExport(array(
                'service' => mb_strtolower($this->getCarrier()),
                'detail' => true,
            )) ?? array();
        }

        return $this->additionalFields;
    }

    /** Доступен ли фулфилмент (Почтальон) для ТК заказа - запрос к API, только по требованию */
    public function getFulfillment()
    {
        if ($this->fulfillment === null) {
            $this->fulfillment = false;
            $authStatus = (new Site())->getAuthStatus();
            if (isset($authStatus['settings']['pochtalion']) && in_array($this->getCarrier(), array('sdek', 'boxberry', 'postrf'), true)) {
                $this->fulfillment = $authStatus['settings']['pochtalion'];
            }
        }

        return $this->fulfillment;
    }

    /** Тип оплаты: из настроек ТК, без настройки - по факту оплаты заказа */
    public function getDefaultPaymentType()
    {
        $default = $this->paymentTypeDefault;
        if ($default === 'cash_on_receipt' || (in_array($default, ['', 'not_selected'], true) && !$this->order->isPaid())) {
            return 'cash_on_receipt';
        }

        return 'already_paid';
    }

    /** Выбор "Способ отгрузки в ТК" есть на форме. 5POST и Почта России - блок в МС скрыт
     * целиком (unloading.html.php), груз передаётся иначе (постамат/отделение), способ отгрузки
     * в ТК/код терминала отгрузки для них не запрашиваются.
     */
    public function showPickupSelect()
    {
        return Config::isCarrierFeatureEnabled('pickup_select', $this->getCarrier());
    }

    /** Варианты способа отгрузки: 0 - сами привезём на терминал, 1 - заберёт ТК (у Халвы только 1) */
    public function getPickUpOptions()
    {
        return $this->getCarrier() === 'halva' ? array('1') : array('0', '1');
    }

    public function getDefaultPickUp()
    {
        $options = $this->getPickUpOptions();
        return in_array((string)$this->pickupDefault, $options, true) ? (string)$this->pickupDefault : $options[0];
    }

    /** В МС комментарий заказа скрыт для dpd/5POST/ПЭК (там его некуда девать в API
     * этих служб) и для Яндекс.Доставки - кроме случая доставки курьером (door).
     */
    public function showOrderComment()
    {
        $carrier = $this->getCarrier();
        return !in_array($carrier, ['dpd', 'fivepost', 'pecom'], true)
            && ($carrier !== 'yandex' || $this->typeMethod['type'] === 'door');
    }

    public function getDefaultComment()
    {
        return $this->getCarrier() === 'delline' ? (string)Option::get(Config::MODULE_ID, 'order-comment-delline') : '';
    }

    /** DPD - e-mail в своих полях ТК; Почта России - без e-mail получателя (как в МойСклад) */
    public function showReceiverEmail()
    {
        return !in_array($this->getCarrier(), array('dpd', 'postrf'), true);
    }

    public function getPlatformId()
    {
        return (string)Option::get(Config::MODULE_ID, 'platform_id-' . $this->getCarrier());
    }

    /** Значение доп. услуги по умолчанию из настроек ТК ("Настройка дополнительных услуг") */
    public function getAdditionalServiceDefault($code)
    {
        return Option::get(Config::MODULE_ID, 'addfield-' . $this->getCarrier() . '-' . $code);
    }

    /** Раздел формы, в котором выводится группа динамических полей ТК:
     * location_to - адрес получателя, receiver - получатель, location_from - отгрузка,
     * sender - отправитель, combine - объединение мест (под таблицей мест), params - остальное.
     * @param string $group
     * @return string
     */
    public static function groupSection($group)
    {
        $group = (string)$group;
        if (strpos($group, 'delivery[location_to') === 0) {
            return 'location_to';
        }
        if ($group === 'receiver' || strpos($group, 'receiver[') === 0) {
            return 'receiver';
        }
        if (strpos($group, 'delivery[location_from') === 0) {
            return 'location_from';
        }
        if ($group === 'sender' || strpos($group, 'sender[') === 0) {
            return 'sender';
        }
        if ($group === 'order[combine_places]') {
            return 'combine';
        }

        return 'params';
    }

    /** Поля формы с значениями по умолчанию в порядке разметки - как их видит браузер до
     * правил видимости. Элемент:
     * - name, type (text|email|hidden|textarea|checkbox|select|date|time|number);
     * - value - string, null у select без вариантов; checked - для чекбокса;
     * - card - карточка формы, label - подпись поля (для сообщений об ошибках);
     * - readonly, hidden (строка скрыта разметкой), max (у числовых доп. услуг).
     * @return array
     */
    public function toFormFields()
    {
        $msg = static function ($code) {
            return self::formMessage($code);
        };
        $fields = array();
        $card = '';
        $add = static function ($name, $value, $type = 'text', $label = '', array $extra = array()) use (&$fields, &$card) {
            $fields[] = $extra + array(
                'name' => (string)$name,
                'type' => $type,
                'value' => $value,
                'checked' => false,
                'card' => $card,
                'label' => (string)$label,
            );
        };
        $addDynamic = function ($section) use (&$fields, &$card) {
            foreach ($this->fieldDelivery as $group => $groupFields) {
                $group = (string)$group;
                if (in_array($group, ['hr', 'hr2', 'hr3'], true) || !is_array($groupFields) || self::groupSection($group) !== $section) {
                    continue;
                }
                foreach ($groupFields as $key => $value) {
                    $field = self::dynamicField($group, (string)$key, $value);
                    if ($field) {
                        $field['card'] = $card;
                        $fields[] = $field;
                    }
                }
            }
        };

        $carrier = $this->getCarrier();
        $type = $this->typeMethod['type'];
        $properties = $this->properties;

        // Вкладка "Данные получателя"
        $card = $msg('CARD_DELIVERY');
        if ($this->getFulfillment()) {
            $add('fulfillment', '', 'checkbox', $msg('FULFILLMENT'));
        }
        $add('delivery_type', in_array($type, array('door', 'terminal'), true) ? $type : 'door', 'select', $msg('TYPE_DELIVERY'));
        $add('terminal-code', (string)($this->addressShipping['terminal_code'] ?? ''), 'text', $msg('TERMINAL_CODE'));
        $add('terminal-address', (string)($this->addressShipping['terminal_address'] ?? ''), 'text', $msg('TERMINAL_ADDRESS'));
        $card = $msg('CARD_RECEIVER_ADDRESS');
        $add('receiver-region', $this->regionTo, 'text', $msg('RECEIVER_REGION'));
        $add('receiver-city', $this->cityTo, 'text', $msg('RECEIVER_CITY'));
        $add('receiver-street', (string)($this->parsedAddress['street'] !== '' ? $this->parsedAddress['street'] : ($properties['ADDRESS'] ?? '')), 'text', $msg('RECEIVER_STREET'));
        $add('receiver-house', (string)$this->parsedAddress['building'], 'text', $msg('RECEIVER_HOUSE'));
        $add('receiver-room', (string)$this->parsedAddress['room'], 'text', $msg('RECEIVER_ROOM'));
        $add('receiver-district', '', 'text', $msg('RECEIVER_DISTRICT'));
        $add('delivery-location_to-city_fias', $this->cityFiasTo, 'text', $msg('RECEIVER_CITY_FIAS'));
        $addDynamic('location_to');
        $card = $msg('CARD_RECEIVER');
        $add('receiver-name', (string)($properties['FIO'] ?? ''), 'text', $msg('RECEIVER_NAME'));
        $add('receiver-phone', (string)($properties['PHONE'] ?? ''), 'text', $msg('RECEIVER_PHONE'));
        if ($this->showReceiverEmail()) {
            $add('receiver-email', (string)($properties['EMAIL'] ?? ''), 'email', $msg('RECEIVER_EMAIL'));
        }
        $addDynamic('receiver');
        $card = $msg('CARD_ORDER');
        $add('payment_type', $this->getDefaultPaymentType(), 'select', $msg('PAYMENT_TYPE'));
        $add('sender-custom-order-id', (string)$this->order->getField('ACCOUNT_NUMBER'), 'text', $msg('CARRIER_ORDER_ID'));
        $add('esl-unload-price', (string)$this->orderData['PRICE_DELIVERY'], 'text', $msg('UNLOAD_PRICE'), array('readonly' => true));
        if ($this->showOrderComment()) {
            $add('comment', $this->getDefaultComment(), 'textarea', $msg('COMMENT'));
        }
        $card = $msg('CARD_DELIVERY_PARAMS');
        $addDynamic('params');

        // Вкладка "Данные отправителя"
        $card = $msg('CARD_SHIPMENT');
        if ($this->showPickupSelect()) {
            $add('pick_up', $this->getDefaultPickUp(), 'select', $msg('DELIVERY_METHOD_TERMINAL'));
            $add('sender-terminal', $this->senderDefaults['terminal'], 'text', $msg('SENDER_TERMINAL'));
        }
        if ($carrier === 'yandex' || $carrier === 'fivepost') {
            $add('platform_id', $this->getPlatformId(), 'text', $msg($carrier === 'fivepost' ? 'FIVEPOST_WAREHOUSE' : 'PLATFORM_ID'));
        }
        $addDynamic('location_from');
        $card = $msg('CARD_SENDER_CONTACTS');
        if ($carrier !== 'delline') {
            // Яндекс: имя и телефон отправителя скрыты, но отправляются из настроек
            $contactRow = array('hidden' => $carrier === 'yandex');
            $add('sender-name', (string)Option::get(Config::MODULE_ID, 'sender-name'), 'text', $msg('SENDER_NAME'), $contactRow);
            $add('sender-phone', (string)Option::get(Config::MODULE_ID, 'sender-phone'), 'text', $msg('SENDER_PHONE'), $contactRow);
        }
        $add('sender-email', (string)Option::get(Config::MODULE_ID, 'sender-email'), 'text', $msg('SENDER_EMAIL'));
        $card = $msg('CARD_SENDER_ADDRESS');
        foreach (array('region', 'city', 'street', 'house', 'room') as $part) {
            $add('sender-' . $part, $this->senderDefaults[$part], 'text', $msg('SENDER_' . strtoupper($part)));
        }
        $card = $msg('CARD_SENDER_PARAMS');
        $addDynamic('sender');

        // Вкладка "Дополнительные услуги"
        $additionalFields = $this->getAdditionalFields();
        if (!empty($additionalFields['data']) && is_array($additionalFields['data'])) {
            $groupTitles = (array)self::formMessage('ADDITIONAL_FIELDS');
            foreach ($additionalFields['data'] as $groupCode => $services) {
                $card = (string)($groupTitles[$groupCode] ?? $groupCode);
                foreach ((array)$services as $code => $service) {
                    if (!isset($service['name'])) {
                        continue;
                    }
                    $default = $this->getAdditionalServiceDefault($code);
                    if (($service['type'] ?? '') === 'integer') {
                        $add('complement[' . $code . ']', (string)($default !== '' ? $default : 0), 'number', (string)$service['name'], array('max' => (string)($service['max_value'] ?? '')));
                    } else {
                        $add('complement[' . $code . ']', 'on', 'checkbox', (string)$service['name'], array('checked' => $default === 'Y'));
                    }
                }
            }
        }

        // Вкладка "Грузовые места" (Helpers\Table) и объединение мест под ней
        $card = $msg('FORM_SECTION_3');
        $columns = (new Table())->get_columns();
        $rowIndex = 0;
        foreach ($this->orderItems as $item) {
            if (!$item) {
                continue;
            }
            foreach (array('product_id', 'name', 'quantity', 'price', 'weight', 'width', 'length', 'height') as $column) {
                $label = str_replace('#N#', $rowIndex + 1, self::formMessage('ESHOP_LOGISTIC_UNLOADING_VALIDATE_PLACE'))
                    . ': ' . mb_strtolower((string)$columns[$column]);
                $add('products[' . $rowIndex . '][' . $column . ']', stripslashes((string)($item[$column] ?? '')), 'text', $label);
            }
            $rowIndex++;
        }
        $card = $msg('COMBINE_PLACES_TITLE');
        foreach ($this->fieldDelivery['order[combine_places]'] ?? array() as $key => $value) {
            $explodeKey = explode('||', (string)$key);
            $name = 'order[combine_places][' . $explodeKey[0] . ']';
            $label = self::dynamicLabel($explodeKey);
            if (($explodeKey[1] ?? '') === 'checkbox') {
                $add($name, 'on', 'checkbox', $label, array('checked' => $value === 'checked'));
            } else {
                $add($name, is_array($value) ? '' : (string)$value, 'text', $label);
            }
        }

        // Скрытые поля в конце формы
        $card = '';
        if (defined('LANG')) {
            $add('lang', LANG, 'hidden');
        }
        $add('delivery_id', $carrier, 'hidden');
        $add('order_id', (string)$this->orderData['ID'], 'hidden');
        $add('order_status', (string)$this->orderData['STATUS_ID'], 'hidden');
        $add('order_shipping_id', (string)$this->orderData['DELIVERY_ID'], 'hidden');
        if ($carrier !== 'yandex' && $carrier !== 'fivepost') {
            $add('platform_id', $this->getPlatformId(), 'hidden');
        }
        $add('ID', (string)$this->orderData['ID'], 'hidden');

        return $fields;
    }

    /** Поля формы после правил видимости при открытии - то, что видит и проверяет менеджер */
    public function getFormFields()
    {
        return self::applyVisibility($this->toFormFields(), $this->getCarrier());
    }

    /** Данные выгрузки по умолчанию в виде запроса формы: то, что получил бы
     * Unloading::params_delivery_init() от формы, отправленной без правок (после правил
     * видимости и AjaxHandler::normalizeCheckboxValues - отмеченный чекбокс даёт '1').
     * @return array
     */
    public function toRequest()
    {
        return self::fieldsToRequest($this->getFormFields());
    }

    /** Запрос формы из её полей (после applyVisibility): выключенные поля, неотмеченные
     * чекбоксы и select без вариантов не отправляются, как в браузере
     * @param array $fields
     * @return array
     */
    public static function fieldsToRequest(array $fields)
    {
        $request = array();
        foreach ($fields as $field) {
            if (!empty($field['disabled'])) {
                continue;
            }
            $value = self::submittedValue($field);
            if ($value === null) {
                continue;
            }
            self::setByName($request, $field['name'], $value === 'on' ? '1' : $value);
        }
        $request['order_id'] = (int)($request['order_id'] ?? 0);

        return $request;
    }

    /** Ошибки полей, как их показала бы форма при нажатии "Выгрузить в ТК"
     * @return array см. ExportValidator::validate()
     */
    public function validate()
    {
        return ExportValidator::validate($this->getFormFields());
    }

    /** Проверка для автовыгрузки: проверки формы + ExportValidator::validateAuto()
     * @return array
     */
    public function validateForAuto()
    {
        $fields = $this->getFormFields();

        return array_merge(ExportValidator::validate($fields), ExportValidator::validateAuto($fields, $this->getCarrier()));
    }

    /** Поле формы для элемента ExportFileds::exportFields() - как его выводит
     * eslRenderDynamicField() в form.php. null - поле без ввода (readonly) или неизвестный тип.
     * @param string $group
     * @param string $key "name||type" или "name||type||Подпись"
     * @param mixed $value
     * @return array|null
     */
    private static function dynamicField($group, $key, $value)
    {
        $explodeKey = explode('||', $key);
        $field = array(
            'name' => $group . '[' . $explodeKey[0] . ']',
            'type' => $explodeKey[1] ?? '',
            'value' => is_array($value) ? '' : (string)$value,
            'checked' => false,
            'label' => self::dynamicLabel($explodeKey),
        );

        switch ($field['type']) {
            case 'hidden':
                $field['hidden'] = true; // <tr hidden>
                return $field;
            case 'text':
            case 'date':
            case 'time':
            case 'textarea':
                return $field;
            case 'checkbox':
                $field['value'] = 'on';
                $field['checked'] = $value === 'checked';
                return $field;
            case 'select':
                // Без selected браузер выбирает первый вариант; без вариантов поле не отправляется
                $options = array_keys((array)$value);
                $field['value'] = $options ? (string)$options[0] : null;
                return $field;
        }

        return null;
    }

    /** Подпись динамического поля - как eslFieldLabel() в form.php */
    private static function dynamicLabel(array $explodeKey)
    {
        return (string)($explodeKey[2] ?? self::formMessage('ADDFIELDS_' . $explodeKey[0]));
    }

    /** Тексты формы выгрузки и её скрипта (lang/ru/lib/view/unloading/form.php,
     * lang/ru/js/admin.js.php) - читаются своим массивом: ключи вроде COMMENT или
     * TYPE_DELIVERY слишком общие, чтобы искать их среди всех загруженных сообщений.
     * @param string $code
     * @return string|array
     */
    public static function formMessage($code)
    {
        static $messages = null;
        if ($messages === null) {
            $moduleDir = dirname(__DIR__, 2);
            $messages = Loc::loadLanguageFile($moduleDir . '/lib/view/unloading/form.php')
                + Loc::loadLanguageFile($moduleDir . '/js/admin.js.php');
        }

        return $messages[$code] ?? '';
    }

    /** Правила видимости формы при открытии - как eslUnloadingApplyVisibilityRules() в admin.js:
     * скрытое правилом поле получает hidden (не проверяется), при disable ещё и disabled (не
     * отправляется). Правила - ESL_UNLOADING_VISIBILITY_RULES, правьте оба места.
     * @param array $fields toFormFields()
     * @param string $carrier
     * @return array
     */
    public static function applyVisibility(array $fields, $carrier)
    {
        $index = array();
        foreach ($fields as $i => $field) {
            if (!isset($index[$field['name']])) {
                $index[$field['name']] = $i;
            }
        }
        // Значение контроллера - как eslUnloadingControllerValue(): чекбокс '1'/'0'
        $value = static function ($name) use (&$fields, $index) {
            if (!isset($index[$name])) {
                return null;
            }
            $field = $fields[$index[$name]];
            return $field['type'] === 'checkbox' ? ($field['checked'] ? '1' : '0') : self::fieldValue($field);
        };
        // eslUnloadingToggleField(): строка показывается/скрывается, при disable поле выключается
        $toggle = static function ($name, $visible, $disable = true) use (&$fields, $index) {
            if (!isset($index[$name])) {
                return;
            }
            $fields[$index[$name]]['hidden'] = !$visible;
            if ($disable) {
                $fields[$index[$name]]['disabled'] = !$visible;
            }
        };

        foreach (self::VISIBILITY_RULES as list($controller, $values, $targets, $ruleCarrier, $disable)) {
            if ($ruleCarrier !== null && $ruleCarrier !== $carrier) {
                continue;
            }
            $current = $value($controller);
            if ($current === null) {
                continue;
            }
            foreach ($targets as $target) {
                $toggle($target, in_array($current, $values, true), $disable);
            }
        }

        // ПЭК: документ получателя нужен только физлицу и только без выдачи по СМС
        // (eslUnloadingApplyPecomDocuments)
        if ($carrier === 'pecom') {
            $visible = $value('receiver[identity][type]') === '3' && $value('delivery[simplified_issuance]') !== '1';
            foreach (array('document_type', 'passport_series', 'passport_number', 'passport_date_of_issue', 'passport_date_of_birth', 'passport_organization') as $name) {
                $toggle('receiver[identity][' . $name . ']', $visible);
            }
        }

        // Байкал Сервис: физлицо (1) - паспорт, организация/ИП - ИНН, КПП - все, кроме ИП (9)
        // (eslUnloadingApplyBaikalReceiver)
        if ($carrier === 'baikal') {
            $type = (string)$value('receiver[identity][type]');
            $individual = $type === '1';
            $org = $type !== '' && $type !== '1';
            $toggle('receiver[identity][passport_series]', $individual);
            $toggle('receiver[identity][passport_number]', $individual);
            $toggle('receiver[requisites][inn]', $org);
            $toggle('receiver[requisites][kpp]', $org && $type !== '9');
        }

        // "Взять за доставку" - только при "уже оплачен" и включённой оплате с получателя
        $takePayment = $value('delivery[take_payment]');
        $payment = $value('payment_type');
        if ($takePayment !== null && $payment !== null && isset($index['delivery[delivery-custom-cost]'])) {
            $fields[$index['delivery[delivery-custom-cost]']]['hidden'] = !($payment === 'already_paid' && $takePayment === '1');
        }

        return $fields;
    }

    /** Значение поля, как его возвращает el.value в браузере (после санитизации HTML)
     * @param array $field
     * @return string
     */
    public static function fieldValue(array $field)
    {
        $value = (string)$field['value'];
        switch ($field['type']) {
            case 'checkbox':
            case 'select':
            case 'hidden':
                return $value;
            case 'textarea':
                // Парсер HTML отбрасывает первый перевод строки содержимого
                return preg_replace('/^\r?\n/', '', $value);
            case 'email':
                return trim(str_replace(array("\r", "\n"), '', $value), " \t\f");
            case 'date':
                return preg_match('/^\d{4,}-\d{2}-\d{2}$/', $value) ? $value : '';
            case 'time':
                return preg_match('/^\d{2}:\d{2}(:\d{2}(\.\d{1,3})?)?$/', $value) ? $value : '';
            case 'number':
                return preg_match('/^-?(\d+(\.\d+)?|\.\d+)([eE][+-]?\d+)?$/', $value) ? $value : '';
        }

        // text: переводы строк из значения браузер удаляет
        return str_replace(array("\r", "\n"), '', $value);
    }

    /** Значение, которое браузер отправит для поля, null - не отправит
     * @param array $field
     * @return string|null
     */
    private static function submittedValue(array $field)
    {
        if ($field['type'] === 'checkbox' && empty($field['checked'])) {
            return null;
        }
        if ($field['type'] === 'select' && $field['value'] === null) {
            return null;
        }
        $value = self::fieldValue($field);
        // При отправке переводы строк textarea - CRLF
        return $field['type'] === 'textarea' ? preg_replace('/\r\n|\r|\n/', "\r\n", $value) : $value;
    }

    /** Кладёт значение по имени поля формы ("a[b][c]", "a[]") - как PHP разбирает POST
     * @param array $target
     * @param string $name
     * @param string $value
     */
    private static function setByName(array &$target, $name, $value)
    {
        if (!preg_match('/^([^\[]+)((?:\[[^\]]*\])*)$/', $name, $m)) {
            $target[$name] = $value;
            return;
        }
        $keys = array(strtr($m[1], ' .', '__'));
        if ($m[2] !== '') {
            preg_match_all('/\[([^\]]*)\]/', $m[2], $parts);
            $keys = array_merge($keys, $parts[1]);
        }

        $node = &$target;
        $last = count($keys) - 1;
        foreach ($keys as $i => $key) {
            if ($i === $last) {
                if ($key === '') {
                    $node[] = $value;
                } else {
                    $node[$key] = $value;
                }
                break;
            }
            if ($key === '') {
                $node[] = array();
                end($node);
                $key = key($node);
            } elseif (!isset($node[$key]) || !is_array($node[$key])) {
                $node[$key] = array();
            }
            $node = &$node[$key];
        }
        unset($node);
    }
}
