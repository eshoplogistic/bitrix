<?php
namespace Eshoplogistic\Delivery\Helpers;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Localization\Loc;
use DateTime;
use Eshoplogistic\Delivery\Api\Tariffs;
use Eshoplogistic\Delivery\Config;

class ExportFileds {

    /** ОПФ контрагента-отправителя Деловых линий по умолчанию (ООО). */
    const DELLINE_DEFAULT_SENDER_FORM = '0x92ee03691f25a9fe4be9910cd87ca9ca';

    /** Настройка "Передача груза в ТК через N рабочих дней" (вкладка "Выгрузка") */
    const OPTION_SHIPMENT_DAYS = 'shipment-days';
    /** Настройка "Нерабочие дни" для расчёта даты передачи: номера дней недели ISO-8601
     * (1 - понедельник ... 7 - воскресенье) через запятую. Пусто - все дни рабочие. */
    const OPTION_SHIPMENT_WEEKENDS = 'shipment-weekends';
    const SHIPMENT_WEEKENDS_DEFAULT = '6,7';

    /** Нерабочие дни недели из настройки (или переданной строки)
     * @param string|null $value
     * @return int[]
     */
    public static function shipmentWeekends($value = null)
    {
        if ($value === null) {
            $value = (string)Option::get(Config::MODULE_ID, self::OPTION_SHIPMENT_WEEKENDS, self::SHIPMENT_WEEKENDS_DEFAULT);
        }
        $days = array();
        foreach (explode(',', (string)$value) as $day) {
            $day = (int)trim($day);
            if ($day >= 1 && $day <= 7) {
                $days[$day] = $day;
            }
        }
        // Все семь дней нерабочие - рабочего дня не найти: считаем, что выходных нет
        if (count($days) === 7) {
            return array();
        }
        sort($days);

        return $days;
    }

    /** Дата передачи/забора груза по умолчанию (Деловые Линии, КИТ, ПЭК, DPD, Байкал) - через
     * N рабочих дней от сегодня; нерабочие дни недели - из настройки (по умолчанию суббота и
     * воскресенье), праздники не учитываются.
     * Без даты ПЭК отклоняет заказ ("Не указана дата передачи груза"), а автовыгрузке её
     * некому ввести.
     * @param int|null $workingDays null - из настройки (по умолчанию 1)
     * @param \DateTimeInterface|null $today
     * @param int[]|null $weekends null - из настройки (shipmentWeekends())
     * @return string ГГГГ-ММ-ДД
     */
    public static function shipmentDate($workingDays = null, $today = null, $weekends = null)
    {
        if ($workingDays === null) {
            $workingDays = (int)Option::get(Config::MODULE_ID, self::OPTION_SHIPMENT_DAYS, '1');
        }
        if ($weekends === null) {
            $weekends = self::shipmentWeekends();
        }
        $isWeekend = function (\DateTime $date) use ($weekends) {
            return in_array((int)$date->format('N'), $weekends, true);
        };
        $workingDays = max(0, min(30, (int)$workingDays));
        $date = $today ? \DateTime::createFromFormat('Y-m-d', $today->format('Y-m-d')) : new \DateTime();
        // 0 дней - сегодня, но если сегодня нерабочий день, то ближайший рабочий
        while ($isWeekend($date)) {
            $date->modify('+1 day');
        }
        for ($i = 0; $i < $workingDays; $i++) {
            do {
                $date->modify('+1 day');
            } while ($isWeekend($date));
        }

        return $date->format('Y-m-d');
    }

    /** Форма выгрузки рендерит <select> без атрибута selected - браузер сам выбирает первый
     * пункт. Чтобы значение из настроек ТК по умолчанию реально было выбрано в форме,
     * переносим его на первое место в списке значений.
     * @param array $values
     * @param string|int|null $default
     * @return array
     */
    private static function moveToFront($values, $default)
    {
        if ($default === null || $default === '' || !isset($values[$default])) {
            return $values;
        }

        return [$default => $values[$default]] + $values;
    }

    /** @param string $optionKey
     * @return bool
     */
    private static function isChecked($optionKey)
    {
        return Option::get(Config::MODULE_ID, $optionKey) == 'Y';
    }

    /**
     * Организационно-правовые формы контрагента Деловых линий (uid => подпись).
     * Общий список для options.php и формы выгрузки; подписи в lang-файле, а не
     * литералами - пакет модуля в cp1251, и вне lang/ Маркетплейс его не перекодирует.
     * @return array
     */
    public static function dellineCounteragentForms()
    {
        $codes = [
            '0x92ee03691f25a9fe4be9910cd87ca9ca' => 'OOO',
            '0xaa9042fea4fa169d4d021c6941f2090f' => 'IP',
            '0x8390b2048d37e0154b845fb22793e865' => 'OAO',
            '0xae7b742e5861514f4f5729fa97b77a42' => 'ZAO',
            '0x81318eb6f150096b494a15ff66c37823' => 'MU',
            '0x80958580c73df96f4c677eefef87422c' => 'GK',
            '0x81ab99926ac959594af2f6f0a77b7353' => 'OF',
            '0x83180c1320f58a344588220de53696e7' => 'TOO',
            '0xaba390e912918cea417d5be67b8d492a' => 'AO',
        ];
        $values = [];
        foreach ($codes as $uid => $code) {
            $values[$uid] = Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_DELLINE_FORM_" . $code);
        }

        return $values;
    }

    /** @param bool $withThird
     * @return array
     */
    private static function payerValues($withThird = false)
    {
        $values = [
            'sender' => Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_PAYER_SENDER"),
            'receiver' => Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_PAYER_RECEIVER"),
        ];

        if ($withThird) {
            $values['third'] = Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_PAYER_THIRD");
        }

        return $values;
    }

    public static function pecomSenderDocuments(bool $includeSavedCode = false): array
    {
        $choices = Loc::getMessage('ESHOP_LOGISTIC_HELPERS_PECOM_SENDER_DOCUMENTS');
        $saved = $includeSavedCode ? Option::get(Config::MODULE_ID, 'sender-identity-type-pecom') : self::pecomSenderDocument();
        $legacy = Loc::getMessage('ESHOP_LOGISTIC_HELPERS_EXPORT_PECOM_1');
        if (isset($legacy[$saved])) {
            $choices[$saved] = $legacy[$saved];
        }
        return $choices;
    }

    private static function pecomSenderDocument(): string
    {
        $saved = Option::get(Config::MODULE_ID, 'sender-identity-type-pecom', 'passport');
        $documentTypes = ['10' => 'passport', '3' => 'driving_licence', '5' => 'foreign_passport'];
        return $documentTypes[$saved] ?? $saved;
    }

    public static function integralVariants(): array
    {
        $variants = [];
        foreach (['sdek', 'fivepost', 'yandex', 'postrf'] as $carrier) {
            $variants[$carrier] = Loc::getMessage('ESHOP_LOGISTIC_HELPERS_INTEGRAL_' . strtoupper($carrier));
        }
        return $variants;
    }

    public static function dellineReceiverForms(): array
    {
        return [0 => Loc::getMessage('ESHOP_LOGISTIC_HELPERS_SELECT_NONE')] + self::receiverOpfForms('delline');
    }

    /** ОПФ получателя Байкал Сервиса - из справочника API (services.baikal - код ОПФ у ТК),
     * как в WP 3.2.15 и МС; при сбое API - статичный список из lang-файла.
     * @return array
     */
    public static function baikalReceiverForms(): array
    {
        $forms = self::receiverOpfForms('baikal');
        if (!$forms) {
            $forms = (array)Loc::getMessage('ESHOP_LOGISTIC_HELPERS_TYPE_BAIKAL_1');
        }
        return array('' => Loc::getMessage('ESHOP_LOGISTIC_HELPERS_SELECT_NONE')) + $forms;
    }

    /** Справочник ОПФ (service/opf), отфильтрованный по службе доставки. Ключ - для
     * Деловых линий ID записи справочника, для остальных - код ОПФ у ТК (services.{service}).
     * @param string $service
     * @return array
     */
    private static function receiverOpfForms(string $service): array
    {
        $cache = Cache::createInstance();
        if ($cache->initCache(3600, 'receiver-opf-' . $service, '/eshoplogistic')) {
            return (array)$cache->getVars();
        }
        if (!$cache->startDataCache()) {
            return [];
        }
        $response = (new Client('service/opf'))->request('POST', []);
        $catalog = $response['data'] ?? null;
        if (!is_array($catalog)) {
            $cache->abortDataCache();
            return [];
        }
        $supported = [];
        foreach ($catalog as $id => $entry) {
            if (empty($entry['services'][$service]) || !isset($entry['name'])) {
                continue;
            }
            if ($service === 'delline') {
                if (ctype_digit((string)$id)) {
                    $supported[$id] = $entry['name'];
                }
            } else {
                $supported[(string)$entry['services'][$service]] = $entry['name'];
            }
        }
        $cache->endDataCache($supported);
        return $supported;
    }

    private static function tariffFields(string $carrier, array $shippingMethods, string $deliveryType): array
    {
        $tariff = $shippingMethods['terminal_tarrif'] ?? [];
        // Old orders store the chosen tariff under terminal_tarrif for both delivery types.
        if (empty($tariff['code'])) {
            $tariff = $shippingMethods[$deliveryType]['tariff'] ?? [];
        }
        $code = $tariff['code'] ?? '';
        if ($code !== '') {
            $label = $tariff['name'] ?? $code;
            if ($carrier === 'dpd') {
                // У DPD в заказе может быть сохранено служебное название тарифа - показываем
                // название из справочника тарифов, если код в нём есть (WP 3.2.12).
                $response = Tariffs::sendExport($carrier);
                $label = (string)($response['data'][$code] ?? $label);
            }
            return [
                'tariffView||readonly||' . Loc::getMessage('ESHOP_LOGISTIC_HELPERS_TARIFF') => $label,
                'tariff||hidden' => $code,
            ];
        }

        $response = Tariffs::sendExport($carrier);
        return ['tariff||select' => (array)($response['data'] ?? [])];
    }

    private static function takePaymentFields(string $carrier): array
    {
        return [
            'take_payment||checkbox' => self::isChecked('take-payment-default-' . $carrier) ? 'checked' : '',
            'delivery-custom-cost||text' => '',
        ];
    }

    public function sendExportFields($name){
        $result = array();
        if ( $name === 'boxberry' ) {
            $result = array(
                'order' => array(
                    'barcode' => '',
                    'type' => '',
                    'packing_type' => '',
                    'issue'        => '',
                )
            );
        }
        if ( $name === 'sdek' ) {
            $result = array(
                'receiver' => array('identity' => array('type' => '')),
                'order'    => array(
                    'type' => '',
                    'combine_places' => array(
                        'apply' => '',
                        'dimensions' => '',
                        'weight' => ''
                    )
                ),
                'delivery' => array(
                    'tariff' => '',
                    'take_payment' => '',
                    'delivery-custom-cost' => '',
                )
            );
        }
        if ( $name === 'delline' ) {
            $result = array(
                'receiver' => array(
                    'legal' => '',
                    'identity' => array(
                        'type' => '',
                        'document_type' => '',
                        'passport_series' => '',
                        'passport_number' => '',
                    ),
                    'requisites' => array('inn' => ''),
                ),
                'sender'   => array(
                    'counteragent' => array(
                        'form' => '',
                        'name' => '',
                        'inn' => '',
                        'contact' => '',
                        'phone' => '',
                    ),
                ),
                'order'    => array(
                    'accept' => '',
                    'freight_type' => '',
                ),
                'delivery' => array(
                    'mode' => '',
                    'produce_date' => '',
                    'location_from' => array(
                        'pick_up_data' => array(
                            'time_from' => '',
                            'time_to' => '',
                        )
                    )
                )
            );
        }

        if ( $name === 'kit' ) {
            $result = array(
                'sender'   => array(
                    'requester' => '',
                ),
                'receiver' => array(
                    'legal' => '',
                    'company' => '',
                    'requisites' => array(
                        'inn' => '',
                        'kpp' => '',
                        'unp' => '',
                        'bin' => '',
                    ),
                ),
                'delivery' => array(
                    'variant' => '',
                    'location_from' => array(
                        'pick_up_data' => array(
                            'date' => '',
                            'time_from' => '',
                            'time_to' => '',
                            'comment' => '',
                        )
                    )
                ),
            );
        }

        if( $name === 'postrf'){
            $result = array(
                'delivery' => array(
                    'tariff' => '',
                    'take_payment' => '',
                    'delivery-custom-cost' => '',
                    'location_to' => array(
                        'address' => array(
                            'index' => ''
                        )
                    )
                ),
            );
        }

        if( $name === 'pecom'){
            $result = array(
                'sender' => array(
                    'name' => '',
                    'last_name' => '',
                    'patronymic' => '',
                    'identity' => array(
                        'type' => '',
                        'document_type' => '',
                        'series' => '',
                        'number' => '',
                        'date' => '',
                        'first_name' => '',
                        'last_name' => '',
                        'patronymic' => '',
                    ),
                    'requisites' => array(
                        'name' => '',
                        'inn' => '',
                    ),
                ),
                'receiver' => array(
                    'last_name' => '',
                    'identity' => array(
                        'type' => '',
                        'document_type' => '',
                        'passport_series' => '',
                        'passport_number' => '',
                        'passport_date_of_issue' => '',
                        'passport_date_of_birth' => '',
                        'passport_organization' => '',
                    ),
                    'requisites' => array(
                        'inn' => '',
                    ),
                ),
                'order' => array(
                    'content' => '',
                    'payer' => '',
                ),
                'delivery'   => array(
                    'produce_date' => '',
                    'simplified_issuance' => '',
                ),
            );
        }

        if( $name === 'halva'){
            $result = array(
                'order' => array(
                    'packing' => ''
                )
            );
        }

        if ( $name === 'baikal' ) {
            $result = array(
                'sender'   => array(
                    'legal' => '',
                    'identity' => array(
                        'type' => '',
                        'series' => '',
                        'number' => '',
                    ),
                    'requisites' => array(
                        'inn' => '',
                        'kpp' => '',
                    ),
                ),
                'receiver' => array(
                    'identity' => array(
                        'type' => '',
                        'passport_series' => '',
                        'passport_number' => '',
                    ),
                    'requisites' => array(
                        'inn' => '',
                        'kpp' => '',
                    ),
                ),
                'order' => array(
                    'content' => '',
                    'payer' => '',
                ),
                'delivery' => array(
                    'location_from' => array(
                        'pick_up_data' => array(
                            'date' => '',
                        ),
                        'comment' => '',
                    ),
                    'location_to' => array(
                        'comment' => '',
                    ),
                ),
            );
        }

        if ( $name === 'magnit' ) {
            $result = array(
                'receiver' => array(
                    'last_name' => ''
                ),
            );
        }

        if ( $name === 'dpd' ) {
            $result = array(
                'receiver' => array(
                    'email' => ''
                ),
                'sender' => array(
                    'email' => '',
                    'company' => '',
                ),
                'order' => array(
                    'content' => '',
                    'costly' => '',
                ),
                'delivery' => array(
                    'produce_date' => '',
                    'produce_time' => '',
                    'tariff' => '',
                ),
            );
        }

        if ( $name === 'fivepost' ) {
            $result = array(
                'delivery' => array(
                    'take_payment' => '',
                    'delivery-custom-cost' => '',
                ),
            );
        }

        if ( $name === 'yandex' ) {
            $result = array(
                'delivery' => array(
                    'take_payment' => '',
                    'delivery-custom-cost' => '',
                ),
            );
        }

        if ($name === 'integral') {
            $result['delivery'] = ['variant' => ''];
        }
        if (Config::isCarrierFeatureEnabled('sender_company', $name)) {
            $result['sender']['company'] = '';
        }
        if (Config::isCarrierFeatureEnabled('take_payment', $name)) {
            $result['delivery']['take_payment'] = '';
        }

        return $result;
    }


    public function exportFields($name , $shippingMethods = array(), $deliveryType = ''){
        $result = array();
        if($name === 'boxberry'){
            $result = array(
                'order' => array(
                    'barcode||text' => '',
                    'type||select||' . Loc::GetMessage("ADDFIELDS_TYPE_BOXBERRY") => self::moveToFront(Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_BOXBERRY_1"), Option::get(Config::MODULE_ID, 'type_order-boxberry')),
                    'packing_type||select' => self::moveToFront(Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_BOXBERRY_2"), Option::get(Config::MODULE_ID, 'packing_type-boxberry')),
                    'issue||select' => self::moveToFront(Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_BOXBERRY_3"), Option::get(Config::MODULE_ID, 'order_issue-boxberry')),
                ),
            );
        }
        if($name === 'sdek') {
            $result = array(
                'order' => array(
                    'type||select||' . Loc::GetMessage("ADDFIELDS_TYPE_SDEK") => self::moveToFront(Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_SDEK_1"), Option::get(Config::MODULE_ID, 'type-order-sdek')),
                ),
                'receiver[identity]' => array(
                    'type||select||' . Loc::getMessage('ADDFIELDS_RECEIVER_TYPE') => self::moveToFront(
                        Loc::getMessage('ESHOP_LOGISTIC_HELPERS_RECEIVER_TYPES'), Option::get(Config::MODULE_ID, 'receiver-type-sdek')
                    ),
                ),
                'delivery' => self::tariffFields($name, (array)$shippingMethods, $deliveryType)
            );
        }
        if ( $name === 'delline' ) {
            $produce_date = self::shipmentDate();

            // Как в WP 3.2.08: отправитель передаётся контрагентом (ОПФ/наименование/ИНН
            // + контактное лицо), заказчик перевозки (requester) - только из настроек
            // (см. Unloading::defaultFieldApiCreate). Тип получателя и его документы/ИНН
            // заполняются по заказу, а не из настроек ТК.
            $result = array(
                'sender[counteragent]' => array(
                    'form||select||' . Loc::GetMessage("ADDFIELDS_FORM_DELLINE") => self::moveToFront(self::dellineCounteragentForms(), Option::get(Config::MODULE_ID, 'sender-counteragent-from-delline', self::DELLINE_DEFAULT_SENDER_FORM)),
                    'name||text||' . Loc::GetMessage("ADDFIELDS_NAME_DELLINE") => Option::get(Config::MODULE_ID, 'sender-counteragent-name-delline') ?? '',
                    'inn||text||' . Loc::GetMessage("ADDFIELDS_INN_DELLINE") => Option::get(Config::MODULE_ID, 'sender-counteragent-inn-delline') ?? '',
                    'contact||text||' . Loc::GetMessage("ADDFIELDS_CONTACT_DELLINE") => Option::get(Config::MODULE_ID, 'sender-name'),
                    'phone||text||' . Loc::GetMessage("ADDFIELDS_PHONE_DELLINE") => Option::get(Config::MODULE_ID, 'sender-phone'),
                ),
                'receiver' => array(
                    'legal||select||' . Loc::getMessage('ADDFIELDS_RECEIVER_TYPE') => Loc::getMessage('ESHOP_LOGISTIC_HELPERS_RECEIVER_TYPES'),
                ),
                'receiver[identity]' => array(
                    'type||select||' . Loc::getMessage('ADDFIELDS_RECEIVER_OPF_DELLINE') => self::dellineReceiverForms(),
                    'document_type||select||' . Loc::getMessage('ADDFIELDS_DOCUMENT_TYPE_DELLINE') => Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_DOCUMENT_TYPE_PECOM"),
                    'passport_series||text||' . Loc::getMessage('ADDFIELDS_PASSPORT_SERIES_PECOM') => '',
                    'passport_number||text||' . Loc::getMessage('ADDFIELDS_PASSPORT_NUMBER_PECOM') => '',
                ),
                'receiver[requisites]' => array(
                    'inn||text||' . Loc::GetMessage("ADDFIELDS_INN_PECOM_RECEIVER") => '',
                ),
                'order'    => array(
                    'accept||select' => self::moveToFront(Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_DELLINE_1"), Option::get(Config::MODULE_ID, 'order-accept-delline')),
                    'payer||select||' . Loc::GetMessage("ADDFIELDS_PAYER_BAIKAL") => self::moveToFront(self::payerValues(true), Option::get(Config::MODULE_ID, 'sender-payer-delline')),
                    'freight_type||text' => Option::get(Config::MODULE_ID, 'order-freight-type-delline') ?? '',
                ),
                'delivery' => array(
                    'mode||select' => self::moveToFront(Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_DELLINE_2"), Option::get(Config::MODULE_ID, 'mode-delline')),
                    'produce_date||date' => $produce_date,
                ),
                'delivery[location_from][pick_up_data]' => array(
                    'time_from||time||' . Loc::GetMessage("ADDFIELDS_TIME_FROM_DELLINE") => Option::get(Config::MODULE_ID, 'sender-time-from-delline') ?? '',
                    'time_to||time||' . Loc::GetMessage("ADDFIELDS_TIME_TO_DELLINE") => Option::get(Config::MODULE_ID, 'sender-time-to-delline') ?? '',
                ),
            );
        }

        if ( $name === 'kit' ) {
            $produce_date = self::shipmentDate();

            $result = array(
                'sender'   => array(
                    'requester||text||' . Loc::GetMessage("ADDFIELDS_REQUESTER_KIT")    => (Option::get(Config::MODULE_ID, 'sender-uid-kit'))??'',
                ),
                'receiver' => array(
                    'legal||select' => self::moveToFront(Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_KIT_1"), Option::get(Config::MODULE_ID, 'receiver-legal-kit')),
                    'company||text' => Option::get(Config::MODULE_ID, 'receiver-company-kit'),
                ),
                'receiver[requisites]' => array(
                    'inn||text||' . Loc::GetMessage("ADDFIELDS_INN_KIT") => Option::get(Config::MODULE_ID, 'receiver-inn-kit'),
                    'kpp||text||' . Loc::GetMessage("ADDFIELDS_KPP_KIT") => Option::get(Config::MODULE_ID, 'receiver-kpp-kit'),
                    'unp||text' => Option::get(Config::MODULE_ID, 'receiver-unp-kit'),
                    'bin||text' => Option::get(Config::MODULE_ID, 'receiver-bin-kit'),
                ),
                'delivery' => array(
                    'variant||select' => self::moveToFront(Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_KIT_2"), Option::get(Config::MODULE_ID, 'delivery-variant-kit')),
                ),
                'delivery[location_from][pick_up_data]' => array(
                    'date||date' => $produce_date,
                    'time_from||time' => '',
                    'time_to||time' => '',
                    'comment||text' => Option::get(Config::MODULE_ID, 'pickup-comment-kit'),

                )
            );
        }

        if ( $name === 'postrf'){
            $result = array(
                'delivery' => self::tariffFields($name, (array)$shippingMethods, $deliveryType),
                'delivery[location_to][address]' => array(
                    'index||text' => ''
                )
            );
        }

        if ( $name === 'pecom' ) {
            // Характер груза берётся из настроек ТК на сервере (Unloading::defaultFieldApiCreate),
            // дата передачи груза по умолчанию не подставляется - как в WP 3.2.06.
            $result = array(
                'sender[identity]' => array(
                    'type||select||' . Loc::getMessage('ADDFIELDS_PECOM_SENDER_ENTITY') => self::moveToFront(
                        Loc::getMessage('ESHOP_LOGISTIC_HELPERS_ORG_TYPE_PECOM'), Option::get(Config::MODULE_ID, 'sender-org-type-pecom', '3')
                    ),
                    'document_type||select||' . Loc::getMessage('ADDFIELDS_TYPE_PECOM_SENDER') => self::moveToFront(
                        self::pecomSenderDocuments(), self::pecomSenderDocument()
                    ),
                    'series||text' => Option::get(Config::MODULE_ID, 'sender-identity-series-pecom'),
                    'number||text' => Option::get(Config::MODULE_ID, 'sender-identity-number-pecom'),
                    'date||date||' . Loc::getMessage('ADDFIELDS_DATE_PECOM') => Option::get(Config::MODULE_ID, 'sender-identity-date-pecom'),
                ),
                'sender' => array(
                    'name||text||' . Loc::getMessage('ADDFIELDS_PECOM_SENDER_FIRST_NAME') => Option::get(Config::MODULE_ID, 'sender-identity-first-name-pecom') ?: Option::get(Config::MODULE_ID, 'sender-name'),
                    'last_name||text||' . Loc::getMessage('ADDFIELDS_LAST_NAME_PECOM_SENDER') => Option::get(Config::MODULE_ID, 'sender-identity-last-name-pecom'),
                    'patronymic||text' => Option::get(Config::MODULE_ID, 'sender-identity-patronymic-pecom'),
                ),
                'sender[requisites]' => array(
                    'name||text' => Option::get(Config::MODULE_ID, 'sender-requisites-name-pecom') ?? '',
                    'inn||text' => Option::get(Config::MODULE_ID, 'sender-requisites-inn-pecom') ?? '',
                ),
                'receiver' => array(
                    'last_name||text' => '',
                    // Для юрлица/ИП наименование уходит в receiver.name (см. unloading.php);
                    // значение по умолчанию подставляет форма выгрузки из свойства заказа.
                    'company||text||' . Loc::GetMessage("ADDFIELDS_COMPANY_PECOM_RECEIVER") => '',
                ),
                'receiver[identity]' => array(
                    // Тип получателя (1 - юрлицо, 2 - ИП, 3 - физлицо): физлицу нужен
                    // документ (если не выбрана выдача по СМС), юрлицу/ИП - наименование и ИНН.
                    'type||select||' . Loc::GetMessage("ADDFIELDS_TYPE_PECOM_RECEIVER") => self::moveToFront(Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_ORG_TYPE_PECOM") ?? [], '3'),
                    'document_type||select' => Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_DOCUMENT_TYPE_PECOM") ?? [],
                    'passport_series||text||' . Loc::GetMessage("ADDFIELDS_PASSPORT_SERIES_PECOM") => '',
                    'passport_number||text||' . Loc::GetMessage("ADDFIELDS_PASSPORT_NUMBER_PECOM") => '',
                    'passport_date_of_issue||date' => '',
                    'passport_date_of_birth||date||' . Loc::getMessage('ADDFIELDS_PECOM_BIRTH_DATE') => '',
                    'passport_organization||text||' . Loc::getMessage('ADDFIELDS_PECOM_ISSUER') => '',
                ),
                'receiver[requisites]' => array(
                    'inn||text||' . Loc::GetMessage("ADDFIELDS_INN_PECOM_RECEIVER") => '',
                ),
                'order' => array(
                    'payer||select' => self::moveToFront(self::payerValues(), Option::get(Config::MODULE_ID, 'sender-payer-pecom')),
                ),
                'delivery' => array(
                    'simplified_issuance||checkbox' => 'checked',
                    'produce_date||date' => self::shipmentDate(),
                )
            );
        }

        if ( $name === 'halva' ) {
            $result = array(
                'order' => array(
                    'packing||checkbox' => self::isChecked('order-packing-halva') ? 'checked' : '',
                )
            );
        }

        if ( $name === 'baikal' ) {
            // Как в WP 3.2.07: интервал забора фиксирован (09:00–18:00, см. unloading.php),
            // характер груза берётся из настроек, реквизиты получателя заполняются по заказу.
            $result = array(
                'hr' => array(
                    'sender||hr' => ''
                ),
                'sender'   => array(
                    // У МС это select (юрлицо/физлицо), а не текстовое поле - иначе на форме
                    // выгрузки виден сырой код настройки ("1"/"2") вместо выпадающего списка.
                    'legal||select||' . Loc::GetMessage("ADDFIELDS_LEGAL_BAIKAL")    => self::moveToFront(Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_LEGAL_TYPE_BAIKAL"), Option::get(Config::MODULE_ID, 'sender-type-baikal')),
                    'email||text'    => Option::get(Config::MODULE_ID, 'sender-email-baikal'),
                    'company||text||' . Loc::GetMessage("ADDFIELDS_COMPANY_BAIKAL")  => Option::get(Config::MODULE_ID, 'sender-company-baikal'),
                ),
                'sender[identity]' => array(
                    // Полный список ОПФ отправителя, как в МС/WP (с ОАО, ЗАО, ПАО) -
                    // select, а не text, по той же причине.
                    'type||select||' . Loc::GetMessage("ADDFIELDS_TYPE_BAIKAL_SENDER") => self::moveToFront(Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_SENDER_TYPE_BAIKAL"), Option::get(Config::MODULE_ID, 'sender-org-form-baikal')),
                    'series||text' => Option::get(Config::MODULE_ID, 'sender-identity-series-baikal'),
                    'number||text' => Option::get(Config::MODULE_ID, 'sender-identity-number-baikal'),
                ),
                'sender[requisites]' => array(
                    'inn||text' => Option::get(Config::MODULE_ID, 'sender-inn-baikal'),
                    'kpp||text' => Option::get(Config::MODULE_ID, 'sender-kpp-baikal'),
                ),
                'hr2' => array(
                    'receiver||hr' => ''
                ),
                'receiver[identity]' => array(
                    'type||select||' . Loc::GetMessage("ADDFIELDS_TYPE_BAIKAL") => self::baikalReceiverForms(),
                    'passport_series||text||' . Loc::GetMessage("ADDFIELDS_PASSPORT_SERIES_BAIKAL") => '',
                    'passport_number||text||' . Loc::GetMessage("ADDFIELDS_PASSPORT_NUMBER_BAIKAL") => '',
                ),
                'receiver[requisites]' => array(
                    'inn||text' => '',
                    'kpp||text' => '',
                ),
                'hr3' => array(
                    'empty||hr' => ''
                ),
                'order' => array(
                    'payer||select||' . Loc::GetMessage("ADDFIELDS_PAYER_BAIKAL") => self::moveToFront(self::payerValues(), Option::get(Config::MODULE_ID, 'sender-payer-baikal')),
                ),
                'delivery[location_from][pick_up_data]' => array(
                    'date||date||' . Loc::GetMessage("ADDFIELDS_PICKUP_DATE_BAIKAL") => self::shipmentDate(),
                ),
                'delivery[location_from]' => array(
                    'comment||textarea||' . Loc::GetMessage("ADDFIELDS_PICKUP_COMMENT_BAIKAL") => Option::get(Config::MODULE_ID, 'sender-pickup-comment-baikal'),
                ),
                'delivery[location_to]' => array(
                    'comment||textarea||' . Loc::GetMessage("ADDFIELDS_ADDRESS_COMMENT_BAIKAL") => '',
                ),
            );
        }

        if ( $name === 'magnit' ) {
            $result = array(
                'receiver' => array(
                    'last_name||text' => Option::get(Config::MODULE_ID, 'receiver-last-name-magnit'),
                ),
            );
        }

        if ( $name === 'dpd' ) {
            $result = array(
                'receiver' => array(
                    'email||text||' . Loc::GetMessage("ADDFIELDS_EMAIL_RECEIVER") => ''
                ),
                'sender' => array(
                    'email||text' => Option::get(Config::MODULE_ID, 'sender-email-dpd') ?? '',
                    'company||text||' . Loc::GetMessage("ADDFIELDS_COMPANY_DPD") => Option::get(Config::MODULE_ID, 'sender-company-dpd') ?? '',
                ),
                'order' => array(
                    'content||text' => Option::get(Config::MODULE_ID, 'order-content-dpd') ?? '',
                    'costly||checkbox' => self::isChecked('order-costly-dpd') ? 'checked' : '',
                ),
                'delivery' => array(
                    // Дату приёма груза не подставляем - менеджер выбирает её сам (WP 3.2.15).
                    'produce_date||date' => self::shipmentDate(),
                    // У МС это select с фиксированными интервалами, а не свободный текст -
                    // иначе на форме выгрузки можно ввести значение, которое отклонит API.
                    'produce_time||select' => self::moveToFront(Loc::GetMessage("ESHOP_LOGISTIC_HELPERS_PRODUCE_TIME_DPD"), Option::get(Config::MODULE_ID, 'produce-time-interval-dpd')),
                ) + self::tariffFields($name, (array)$shippingMethods, $deliveryType),
            );
        }

        if ($name === 'integral') {
            $result = [
                'order' => ['content||text' => Option::get(Config::MODULE_ID, 'order-content-integral')],
                'delivery' => ['variant||select' => self::moveToFront(
                    self::integralVariants(), Option::get(Config::MODULE_ID, 'delivery-variant-integral')
                )],
            ];
        }
        if (Config::isCarrierFeatureEnabled('sender_company', $name)) {
            $result['sender']['company||text'] = Option::get(Config::MODULE_ID, 'sender-company-' . $name);
        }
        if (Config::isCarrierFeatureEnabled('combine_places', $name)) {
            $result['order[combine_places]'] = [
                'apply||checkbox' => self::isChecked('combine-places-apply-' . $name) ? 'checked' : '',
                'dimensions||text' => Option::get(Config::MODULE_ID, 'combine-places-dimensions-' . $name),
            ];
            // Вес итогового места API принимает только у Магнита (WP 3.2.09/3.2.15).
            if ($name === 'magnit') {
                $result['order[combine_places]']['weight||text'] = Option::get(Config::MODULE_ID, 'combine-places-weight-magnit');
            }
        }
        if (Config::isCarrierFeatureEnabled('take_payment', $name)) {
            $result['delivery'] = ($result['delivery'] ?? []) + self::takePaymentFields($name);
        }

        return $result;
    }

}
