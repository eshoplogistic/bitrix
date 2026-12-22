<?php
namespace Eshoplogistic\Delivery;

use \Bitrix\Main\Localization\Loc,
	\Bitrix\Main\Config\Option;

Loc::loadMessages(__FILE__);

/** Class for setup config options
 * Class Config
 * @package Eshoplogistic\Delivery
 * @author negen
 */
class Config
{
	const MODULE_ID = 'eshoplogistic.delivery';
	const PATH_MODULE = '//bitrix/modules/eshoplogistic.delivery';
	const DELIVERY_CODE = 'eslogistic';
	const CACHE_TIME = 3600;
	const CACHE_DIR = 'eshoplogistic';
	// Остаток дней работы аккаунта (бесплатные + оплаченные), при котором статус на
	// странице настроек становится жёлтым с просьбой пополнить баланс.
	const AUTH_EXPIRING_DAYS = 3;
	// Адрес API eShopLogistic для всех серверных запросов (Helpers\Client и прокси виджета
	// корзины AjaxHandler::widgetDataAction). Боевое значение не менять: QA-скилл на время
	// теста подставляет адрес локального мок-сервера и возвращает это значение (git diff).
	const API_UNLOADIG = 'https://api.esplc.ru/';
	const PARTNER_KEY = '264a7a5d5882787.70413622';
	// Тестовый режим выгрузки заказов (портировано из МойСклад, AppConfig->appFake) —
	// API eShopLogistic подменяет ответ вместо реального обращения к ТК. Меняется вручную
	// в коде (не в админке — только для разработчика), не забыть вернуть 0 после теста.
	// Значения проверены вживую (одинаковы для action=create и action=get):
	// 0 - выключено (реальная отправка);
	// 1 - фейковый успешный ответ (200, данные созданного заказа: order/state);
	// 2 - фейковый ответ 200, но с данными трекинга (status/track) вместо заказа —
	//     НЕ ошибка валидации, вопреки комментарию в МойСклад для этого же параметра;
	// 3 - фейковая ошибка выгрузки (422, errors внутри data)
	const API_FAKE_MODE = 0;
	// События модуля для доработчиков проекта: позволяют скорректировать массив данных
	// прямо перед отправкой запроса во внешний API (расчёт стоимости / выгрузка заказа ТК),
	// когда штатных настроек модуля не хватает. Подписка — обычным
	// EventManager::addEventHandler(Config::MODULE_ID, Config::EVENT_BEFORE_CALCULATE, ...)
	// в init.php проекта, обработчик возвращает EventResult::SUCCESS с массивом полей для замены.
	const EVENT_BEFORE_CALCULATE = 'onBeforeCalculate';
	const EVENT_BEFORE_EXPORT = 'onBeforeExport';
	public $pvzBalloonLang;
	public $priceError;
	public $locationError;
	public $stockError;
	public $dataError;


	public function __construct()
	{
        $this->profileClasses = array(
			'baikal_door'   =>  'Eshoplogistic\Delivery\Profile\BaikalDoor',
			'baikal_term'   =>  'Eshoplogistic\Delivery\Profile\BaikalTerminal',
			'boxberry_door' =>  'Eshoplogistic\Delivery\Profile\BoxberryDoor',
			'boxberry_term' =>  'Eshoplogistic\Delivery\Profile\BoxberryTerminal',
			'custom_door'   =>  'Eshoplogistic\Delivery\Profile\CustomDoor',
			'custom_term'   =>  'Eshoplogistic\Delivery\Profile\CustomTerminal',
			'delline_door'  =>  'Eshoplogistic\Delivery\Profile\DellineDoor',
			'delline_term'  =>  'Eshoplogistic\Delivery\Profile\DellineTerminal',
			'dpd_door'      =>  'Eshoplogistic\Delivery\Profile\DpdDoor',
			'dpd_term'      =>  'Eshoplogistic\Delivery\Profile\DpdTerminal',
			'integral_door' => 'Eshoplogistic\Delivery\Profile\IntegralDoor',
			'integral_term' => 'Eshoplogistic\Delivery\Profile\IntegralTerminal',
			'iml_door'      =>  'Eshoplogistic\Delivery\Profile\ImlDoor',
			'iml_term'      =>  'Eshoplogistic\Delivery\Profile\ImlTerminal',
			'pecom_door'    =>  'Eshoplogistic\Delivery\Profile\PecomDoor',
			'pecom_term'    =>  'Eshoplogistic\Delivery\Profile\PecomTerminal',
			'postrf_term'   =>  'Eshoplogistic\Delivery\Profile\PostrfTerminal',
			'postrf_door'   =>  'Eshoplogistic\Delivery\Profile\PostrfDoor',
			'sdek_door'     =>  'Eshoplogistic\Delivery\Profile\SdekDoor',
			'sdek_term'     =>  'Eshoplogistic\Delivery\Profile\SdekTerminal',
			'ozon_door'     =>  'Eshoplogistic\Delivery\Profile\OzonDoor',
			'ozon_term'     =>  'Eshoplogistic\Delivery\Profile\OzonTerminal',
			'zde_door'      =>  'Eshoplogistic\Delivery\Profile\ZdeDoor',
			'zde_term'      =>  'Eshoplogistic\Delivery\Profile\ZdeTerminal',
			'picpoint_term' =>  'Eshoplogistic\Delivery\Profile\PicpointTerminal',
			'energija_door' =>  'Eshoplogistic\Delivery\Profile\EnergijaDoor',
			'energija_term' =>  'Eshoplogistic\Delivery\Profile\EnergijaTerminal',
			'vozovoz_door'  =>  'Eshoplogistic\Delivery\Profile\VozovozDoor',
			'vozovoz_term'  =>  'Eshoplogistic\Delivery\Profile\VozovozTerminal',
			'grastin_door'  =>  'Eshoplogistic\Delivery\Profile\GrastinDoor',
			'grastin_term'  =>  'Eshoplogistic\Delivery\Profile\GrastinTerminal',
			'fivepost_term' =>  'Eshoplogistic\Delivery\Profile\FivepostTerminal',
			'sberlogistics_door'  =>  'Eshoplogistic\Delivery\Profile\SberlogisticsDoor',
			'sberlogistics_term'  =>  'Eshoplogistic\Delivery\Profile\SberlogisticsTerminal',
			'yandex_door'  =>  'Eshoplogistic\Delivery\Profile\YandexDoor',
			'yandex_term'  =>  'Eshoplogistic\Delivery\Profile\YandexTerminal',
            'dostavista_door'  =>  'Eshoplogistic\Delivery\Profile\DostavistaDoor',
            'kit_door'  =>  'Eshoplogistic\Delivery\Profile\KitDoor',
            'kit_term'  =>  'Eshoplogistic\Delivery\Profile\KitTerminal',
            'halva_door'  =>  'Eshoplogistic\Delivery\Profile\HalvaDoor',
            'halva_term'  =>  'Eshoplogistic\Delivery\Profile\HalvaTerminal',
            'logsis_door'  =>  'Eshoplogistic\Delivery\Profile\LogsisDoor',
            'magnit_term'  =>  'Eshoplogistic\Delivery\Profile\MagnitTerminal',
        );

		$this->profileList = array(
			'baikal_door'   => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_BAIKAL_DOOR"),
			'baikal_term'   => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_BAIKAL_TERMINAL"),
			'custom_door'   => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_CUSTOM_DOOR"),
			'custom_term'   => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_CUSTOM_TERMINAL"),
			'delline_door'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_DELLINE_DOOR"),
			'delline_term'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_DELLINE_TERMINAL"),
			'dpd_door'      => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_DPD_DOOR"),
			'dpd_term'      => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_DPD_TERMINAL"),
			'integral_door' => Loc::getMessage('ESHOP_LOGISTIC_PROFILELIST_INTEGRAL_DOOR'),
			'integral_term' => Loc::getMessage('ESHOP_LOGISTIC_PROFILELIST_INTEGRAL_TERMINAL'),
			'pecom_door'    => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_PECOM_DOOR"),
			'pecom_term'    => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_PECOM_TERMINAL"),
			'postrf_term'   => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_POSTRF_TERMINAL"),
			'postrf_door'   => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_POSTRF_DOOR"),
			'sdek_door'     => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_SDEK_DOOR"),
			'sdek_term'     => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_SDEK_TERMINAL"),
			'zde_door'      => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_ZDE_DOOR"),
			'zde_term'      => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_ZDE_TERMINAL"),
			'energija_door' => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_ENERGIJA_DOOR"),
			'energija_term' => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_ENERGIJA_TERMINAL"),
			'vozovoz_door'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_VOZOVOZ_DOOR"),
			'vozovoz_term'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_VOZOVOZ_TERMINAL"),
			'grastin_door'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_GRASTIN_DOOR"),
			'grastin_term'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_GRASTIN_TERMINAL"),
			'fivepost_term' => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_FIVEPOST_TERMINAL"),
			'yandex_door'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_YANDEX_DOOR"),
			'yandex_term'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_YANDEX_TERMINAL"),
            'dostavista_door'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_DOSTAVISTA_DOOR"),
            'kit_door'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_KIT_DOOR"),
            'kit_term'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_KIT_TERMINAL"),
            'halva_door'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_HALVA_DOOR"),
            'halva_term'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_HALVA_TERMINAL"),
            'logsis_door'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_LOGSIS_DOOR"),
            'magnit_term'  => Loc::GetMessage("ESHOP_LOGISTIC_PROFILELIST_MAGNIT_TERMINAL"),
        );

		$this->priceError = Loc::getMessage("ESHOP_LOGISTIC_DELIVERY_PRICE_ERROR");
		$this->locationError = Loc::getMessage("ESHOP_LOGISTIC_DELIVERY_LOCATION_ERROR");
		$this->stockError = Loc::getMessage("ESHOP_LOGISTIC_DELIVERY_STOCK_ERROR");
		$this->dataError = Loc::getMessage("ESHOP_LOGISTIC_DELIVERY_DATA_ERROR");
	}

	/** Get delivery list for module event
	 * @return array
	 */
	public function getEventDeliveryList()
	{
		//$path = '/'.dirname(substr(__DIR__, strlen($_SERVER['DOCUMENT_ROOT'])));
		$path = self::PATH_MODULE;

		$eventDeliveryList = array(

			'\Eshoplogistic\Delivery\Engine\InitDeliveryService' => $path.'/lib/engine/initdeliveryservice.php',
			'\Eshoplogistic\Delivery\Profile\BaikalDoor' => $path.'/lib/profile/baikaldoor.php',
			'\Eshoplogistic\Delivery\Profile\BaikalTerminal' => $path.'/lib/profile/baikalterminal.php',
			'\Eshoplogistic\Delivery\Profile\BoxberryDoor' => $path.'/lib/profile/boxberrydoor.php',
			'\Eshoplogistic\Delivery\Profile\BoxberryTerminal' => $path.'/lib/profile/boxberryterminal.php',
			'\Eshoplogistic\Delivery\Profile\CustomDoor' => $path.'/lib/profile/customdoor.php',
			'\Eshoplogistic\Delivery\Profile\CustomTerminal' => $path.'/lib/profile/customterminal.php',
			'\Eshoplogistic\Delivery\Profile\DellineDoor' => $path.'/lib/profile/dellinedoor.php',
			'\Eshoplogistic\Delivery\Profile\DellineTerminal' => $path.'/lib/profile/dellineterminal.php',
			'\Eshoplogistic\Delivery\Profile\DpdDoor' => $path.'/lib/profile/dpddoor.php',
			'\Eshoplogistic\Delivery\Profile\DpdTerminal' => $path.'/lib/profile/dpdterminal.php',
			'\Eshoplogistic\Delivery\Profile\IntegralDoor' => $path.'/lib/profile/integraldoor.php',
			'\Eshoplogistic\Delivery\Profile\IntegralTerminal' => $path.'/lib/profile/integralterminal.php',
			'\Eshoplogistic\Delivery\Profile\ImlDoor' => $path.'/lib/profile/imldoor.php',
			'\Eshoplogistic\Delivery\Profile\ImlTerminal' => $path.'/lib/profile/imlterminal.php',
			'\Eshoplogistic\Delivery\Profile\PecomDoor' => $path.'/lib/profile/pecomdoor.php',
			'\Eshoplogistic\Delivery\Profile\PecomTerminal' => $path.'/lib/profile/pecomterminal.php',
			'\Eshoplogistic\Delivery\Profile\PostrfTerminal' => $path.'/lib/profile/postrfterminal.php',
			'\Eshoplogistic\Delivery\Profile\PostrfDoor' => $path.'/lib/profile/postrfdoor.php',
			'\Eshoplogistic\Delivery\Profile\SdekDoor' => $path.'/lib/profile/sdekdoor.php',
			'\Eshoplogistic\Delivery\Profile\SdekTerminal' => $path.'/lib/profile/sdekterminal.php',
			'\Eshoplogistic\Delivery\Profile\OzonDoor' => $path.'/lib/profile/ozondoor.php',
			'\Eshoplogistic\Delivery\Profile\OzonTerminal' => $path.'/lib/profile/ozonterminal.php',
			'\Eshoplogistic\Delivery\Profile\ZdeDoor' => $path.'/lib/profile/zdedoor.php',
			'\Eshoplogistic\Delivery\Profile\ZdeTerminal' => $path.'/lib/profile/zdeterminal.php',
			'\Eshoplogistic\Delivery\Profile\PicpointTerminal' => $path.'/lib/profile/picpointterminal.php',
			'\Eshoplogistic\Delivery\Profile\EnergijaDoor' => $path.'/lib/profile/energijadoor.php',
			'\Eshoplogistic\Delivery\Profile\EnergijaTerminal' => $path.'/lib/profile/energijaterminal.php',
			'\Eshoplogistic\Delivery\Profile\VozovozDoor' => $path.'/lib/profile/vozovozdoor.php',
			'\Eshoplogistic\Delivery\Profile\VozovozTerminal' => $path.'/lib/profile/vozovozterminal.php',
			'\Eshoplogistic\Delivery\Profile\GrastinDoor' => $path.'/lib/profile/grastindoor.php',
			'\Eshoplogistic\Delivery\Profile\GrastinTerminal' => $path.'/lib/profile/grastinterminal.php',
			'\Eshoplogistic\Delivery\Profile\FivepostTerminal' => $path.'/lib/profile/fivepostterminal.php',
			'\Eshoplogistic\Delivery\Profile\SberlogisticsDoor' => $path.'/lib/profile/sberlogisticsdoor.php',
			'\Eshoplogistic\Delivery\Profile\SberlogisticsTerminal' => $path.'/lib/profile/sberlogisticsterminal.php',
			'\Eshoplogistic\Delivery\Profile\YandexDoor' => $path.'/lib/profile/yandexdoor.php',
			'\Eshoplogistic\Delivery\Profile\YandexTerminal' => $path.'/lib/profile/yandexterminal.php',
            '\Eshoplogistic\Delivery\Profile\DostavistaDoor' => $path.'/lib/profile/dostavistadoor.php',
            '\Eshoplogistic\Delivery\Profile\KitDoor' => $path.'/lib/profile/kitdoor.php',
            '\Eshoplogistic\Delivery\Profile\KitTerminal' => $path.'/lib/profile/kitterminal.php',
            '\Eshoplogistic\Delivery\Profile\HalvaDoor' => $path.'/lib/profile/halvadoor.php',
            '\Eshoplogistic\Delivery\Profile\HalvaTerminal' => $path.'/lib/profile/halvaterminal.php',
            '\Eshoplogistic\Delivery\Profile\LogsisDoor' => $path.'/lib/profile/logsisdoor.php',
            '\Eshoplogistic\Delivery\Profile\MagnitTerminal' => $path.'/lib/profile/magnitterminal.php',
        );

		return $eventDeliveryList;
	}

	/** Get option types of payments
	 * @return mixed
	 */
	public function getPaymentTypes()
	{
		$card     = Option::get(self::MODULE_ID, 'api_payment_card');
		$cache    = Option::get(self::MODULE_ID, 'api_payment_cache');
		$cashless = Option::get(self::MODULE_ID, 'api_payment_cashless');
		$prepay   = Option::get(self::MODULE_ID, 'api_payment_prepay');
		$receipt  = Option::get(self::MODULE_ID, 'api_payment_upon_receipt');

		$paymentTypes['card']     = explode(',', $card);
		$paymentTypes['cache']    = explode(',', $cache);
		$paymentTypes['cashless'] = explode(',', $cashless);
		$paymentTypes['prepay']   = explode(',', $prepay);
		$paymentTypes['payment_upon_receipt'] = explode(',', $receipt);

		return $paymentTypes;
	}

	// Сверка с эталонным МойСклад (Iframe.php, по каждой службе): часть общих настроек
	// доставки там показывается не всем ТК, а только тем, где они осмысленны. Список
	// служб по каждой фиче держится здесь, единой копией — используется и в options.php
	// (что показывать в настройках), и в form.php/unloading.php (что реально применять),
	// чтобы старое сохранённое значение настройки не продолжало тихо действовать для
	// службы, для которой поле убрали из интерфейса. СберЛогистику и Почталион МойСклад
	// вообще не поддерживает — сравнивать не с чем, для них поведение не меняем.
	const CARRIER_FEATURE_SCOPE = array(
		'pickup_terminal'  => array('sdek', 'boxberry', 'yandex', 'delline', 'kit', 'pecom', 'baikal', 'magnit', 'dpd', 'integral', 'sberlogistics', 'pochtalion'),
		'type_price_null'  => array('sdek', 'boxberry', 'yandex', 'fivepost', 'delline', 'kit', 'postrf', 'pecom', 'dpd', 'sberlogistics', 'pochtalion'),
		'take_payment'     => array('sdek', 'yandex', 'fivepost', 'postrf', 'dpd', 'sberlogistics', 'pochtalion'),
		'combine_places'   => array('sdek', 'yandex', 'fivepost', 'postrf', 'delline', 'baikal', 'kit', 'magnit', 'dpd', 'integral', 'sberlogistics', 'pochtalion'),
		'sender_company'   => array('delline', 'kit', 'halva', 'magnit', 'integral'),
		'seller'           => array('sdek', 'sberlogistics', 'pochtalion'),
		// Отдельный список — источник другой (unloading.html.php, сама форма выгрузки
		// заказа у МойСклад, а не Iframe.php с настройками): там блок "Способ отгрузки
		// в ТК" / "Код терминала" скрыт целиком только у 5Post и Почты России — у Magnit
		// он показывается, хотя дефолта в настройках для него нет (см. 'pickup_terminal').
		'pickup_select'    => array('sdek', 'boxberry', 'yandex', 'delline', 'kit', 'pecom', 'halva', 'baikal', 'magnit', 'dpd', 'integral', 'sberlogistics', 'pochtalion'),
	);

	/** Доступна ли фича (см. CARRIER_FEATURE_SCOPE) для данной службы доставки
	 * @param string $feature
	 * @param string $carrierCode
	 * @return bool
	 */
	public static function isCarrierFeatureEnabled($feature, $carrierCode)
	{
		return in_array($carrierCode, self::CARRIER_FEATURE_SCOPE[$feature] ?? array(), true);
	}

	// Набор печатных форм по каждой ТК — портировано из МойСклад (views/widgets/unloadingprint.html.php).
	// 'mode'/'type' — значения, передаваемые в API (action=print); 'danger' — форма, которую
	// МС визуально выделяет как отдельную от "обычных" (Акт приёма-передачи), у нас — тем же
	// принципом, что и опасное действие "Удалить у ТК" в clearstatus.php.
	// 'label' — суффикс языковой фразы ESHOP_LOGISTIC_UNLOADING_PRINT_FORM_* (lang-файл
	// print.php), а не сам текст: вне lang/ Маркетплейс кириллицу не перекодирует.
	const PRINT_FORM_BUTTONS = array(
		'delline' => array(
			array('mode' => 'bill', 'label' => 'BILL'),
			array('mode' => 'order', 'label' => 'TTN'),
			array('mode' => 'invoice', 'label' => 'INVOICE'),
			array('mode' => 'label', 'label' => 'TAGS'),
		),
		'sdek' => array(
			array('mode' => 'barcodes', 'label' => 'BARCODES'),
			array('mode' => 'order', 'label' => 'WAYBILLS'),
		),
		'dpd' => array(
			array('mode' => 'label', 'label' => 'STICKERS'),
			array('mode' => 'order', 'label' => 'WAYBILL'),
		),
		'pecom' => array(
			array('mode' => 'label', 'label' => 'STICKERS'),
			array('mode' => 'order', 'label' => 'WAYBILL'),
		),
		'integral' => array(
			array('mode' => 'order', 'label' => 'WAYBILL'),
			array('mode' => 'act', 'label' => 'ACT', 'danger' => true),
			array('mode' => 'label', 'label' => 'STICKERS_ZEBRA'),
			array('mode' => 'label_A4', 'label' => 'STICKERS_A4'),
		),
		'yandex' => array(
			array('mode' => 'barcodes', 'type' => 'one', 'label' => 'STICKERS_ONE'),
			array('mode' => 'barcodes', 'type' => 'many', 'label' => 'STICKERS_MANY'),
			array('mode' => 'act', 'label' => 'ACT', 'danger' => true),
		),
	);

	// Служба доставки, для которой нет отдельного набора выше, получает один универсальный
	// пункт (как у МойСклад: ветка else в unloadingprint.html.php).
	const PRINT_FORM_BUTTONS_DEFAULT = array(
		array('mode' => 'barcodes', 'label' => 'BARCODES'),
	);

	// Выбор формата бумаги — не все ТК его используют (см. typePaperPrint в UnloadingPrint.php МС).
	const PRINT_FORM_PAPER_TYPES = array(
		'sdek' => array('A4', 'A5', 'A6'),
		'dpd' => array('A5', 'A6'),
		'halva' => array('58x60', '76x51', '70x28_a4'),
	);

	/** Набор кнопок печатных форм для службы доставки (см. PRINT_FORM_BUTTONS)
	 * @param string $carrierCode
	 * @return array
	 */
	public static function getPrintFormButtons($carrierCode)
	{
		return self::PRINT_FORM_BUTTONS[$carrierCode] ?? self::PRINT_FORM_BUTTONS_DEFAULT;
	}

}