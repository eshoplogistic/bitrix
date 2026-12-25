<?
use \Bitrix\Main\Localization\Loc,
	\Bitrix\Main\ModuleManager,
	\Bitrix\Main\Config\Option,
	\Bitrix\Main\EventManager,
	\Bitrix\Main\Application,
	\Bitrix\Main\Type\DateTime;


Loc::loadMessages(__FILE__);


Class eshoplogistic_delivery extends CModule
{
	var $MODULE_ID  = 'eshoplogistic.delivery';
	var $MODULE_SHORT_ID  = 'eshoplogistic';
	var $MODULE_VERSION;
	var $MODULE_VERSION_DATE;
	var $MODULE_NAME;
	var $MODULE_DESCRIPTION;
	var $MODULE_GROUP_RIGHTS = "N";


	function __construct()
	{

		$arModuleVersion = array();

		$path = str_replace("\\", "/", __FILE__);
		$path = substr($path, 0, strlen($path) - strlen("/index.php"));
		include($path."/version.php");
		
		$this->MODULE_VERSION = $arModuleVersion["VERSION"];
		$this->MODULE_VERSION_DATE = $arModuleVersion["VERSION_DATE"];

		$this->MODULE_NAME = Loc::GetMessage("ESHOP_LOGISTIC_MODULE_NAME");
		$this->MODULE_DESCRIPTION = Loc::GetMessage("ESHOP_LOGISTIC_MODULE_DESC");
		$this->PARTNER_NAME = Loc::GetMessage("ESHOP_LOGISTIC_PARTNER_NAME");
		$this->PARTNER_URI = Loc::GetMessage("ESHOP_LOGISTIC_PARTNER_URI");
	}

	function InstallDB()
	{
		self::createProptyes();
		self::autoExportTable()::createTableIfMissing();
		return true;
	}

	/** @param array $arParams savedata - "Сохранить данные" на шаге удаления: настройки модуля
	 * (в т.ч. ключ API) и очередь автовыгрузки остаются, повторная установка их подхватит.
	 */
	function UnInstallDB($arParams = array())
	{
		if (empty($arParams['savedata'])) {
			Option::delete($this->MODULE_ID);
			self::autoExportTable()::dropTableIfExists();
		}
		return true;
	}

	/** Коды свойств заказа модуля - см. createProptyes() */
	const ORDER_PROPERTY_CODES = array('ESHOPLOGISTIC_PVZ', 'ESHOPLOGISTIC_FULL_ADDRESS', 'ESHOPLOGISTIC_SHIPPING_METHODS', 'ESHOPLOGISTIC_CHOSE_FRAME');

	/** Удаление без "Сохранить данные": свойства заказа модуля для всех типов плательщика.
	 * Значения в оформленных заказах ядро не удаляет, а отвязывает (CSaleOrderProps::Delete:
	 * ORDER_PROPS_ID = NULL) - история заказа сохраняется, это поведение 1С-Битрикс.
	 */
	private static function deleteOrderProperties()
	{
		if (!CModule::IncludeModule('sale')) {
			return;
		}
		$rs = CSaleOrderProps::GetList(array(), array('CODE' => self::ORDER_PROPERTY_CODES), false, false, array('ID'));
		while ($prop = $rs->Fetch()) {
			CSaleOrderProps::Delete($prop['ID']);
		}
	}

	/** Удаление без "Сохранить данные": службы доставки модуля (обработчик и профили).
	 * Ядро не удаляет службу, по которой уже есть отгрузки в заказах, - такую отключаем:
	 * без модуля она всё равно не работает, а заказы ссылаются на неё по ID. Родительский
	 * обработчик удаляем, только если не осталось ни одного его профиля.
	 */
	private static function removeDeliveryServices()
	{
		if (!CModule::IncludeModule('sale')) {
			return;
		}
		$rows = \Bitrix\Sale\Delivery\Services\Table::getList(array(
			'filter' => array('%=CODE' => 'eslogistic%'),
			'select' => array('ID', 'PARENT_ID'),
			'order' => array('PARENT_ID' => 'DESC', 'ID' => 'ASC'),
		))->fetchAll();
		$kept = array();
		foreach ($rows as $row) {
			$id = (int)$row['ID'];
			$hasChildren = (bool)\Bitrix\Sale\Delivery\Services\Table::getList(array(
				'filter' => array('=PARENT_ID' => $id), 'select' => array('ID'), 'limit' => 1,
			))->fetch();
			$deleted = !$hasChildren && \Bitrix\Sale\Delivery\Services\Manager::delete($id)->isSuccess();
			if (!$deleted) {
				\Bitrix\Sale\Delivery\Services\Manager::update($id, array('ACTIVE' => 'N'));
				$kept[] = $id;
			}
		}
		return $kept;
	}

	/** Удаление модуля. $saveData = true - как было до 4.1.39 плюс настройки: остаются
	 * настройки, очередь автовыгрузки, свойства заказа и службы доставки.
	 * @param bool $saveData
	 */
	public function uninstallModule($saveData)
	{
		$saveData = (bool)$saveData;
		$this->UnInstallFiles();
		$this->UnInstallDB(array('savedata' => $saveData));
		$this->UnInstallEvents();
		$this->unInstallAgents();
		if (!$saveData) {
			self::deleteOrderProperties();
			self::removeDeliveryServices();
		}
		ModuleManager::unRegisterModule($this->MODULE_ID);
	}

	/** Таблица очереди автовыгрузки. Модуль при установке ещё не зарегистрирован -
	 * автозагрузчик его классы не найдёт, подключаем файл сами.
	 * @return string
	 */
	private static function autoExportTable()
	{
		require_once dirname(__DIR__) . '/lib/internals/autoexporttable.php';
		return '\\Eshoplogistic\\Delivery\\Internals\\AutoExportTable';
	}

	static function createProptyes(){
		if(!CModule::IncludeModule("sale"))
			return false;
		$arProps = array(
			array(
				'CODE'  => "ESHOPLOGISTIC_PVZ",
				'NAME'  => GetMessage('ESHOP_LOGISTIC_ORDER_PROPERTY_NAME'),
				'DESCR' => GetMessage('ESHOP_LOGISTIC_ORDER_PROPERTY_DESC')
			),
			array(
				'CODE'  => "ESHOPLOGISTIC_FULL_ADDRESS",
				'NAME'  => GetMessage('ESHOP_LOGISTIC_ADDRESS_ORDER_PROPERTY_NAME'),
				'DESCR' => GetMessage('ESHOP_LOGISTIC_ADDRESS_ORDER_PROPERTY_DESC')
			),
			array(
				'CODE'  => "ESHOPLOGISTIC_SHIPPING_METHODS",
				'NAME'  => GetMessage('ESHOP_LOGISTIC_METHODS_ORDER_PROPERTY_NAME'),
				'DESCR' => GetMessage('ESHOP_LOGISTIC_METHODS_ORDER_PROPERTY_DESC'),
				// Хранит JSON-ответ ТК (create/get). Без явного MAXLENGTH Bitrix
				// принудительно ограничивает свойства типа STRING 500 символами
				// (Bitrix\Sale\EntityProperty::checkValue), а ответ ТК столько не влезает.
				// Но ORM (Sale\Internals\OrderPropsTable::validateValue) всё равно режет значение
				// до 500 символов - поэтому ответ ТК хранится в сжатом виде, см. Unloading::compactAnswer().
				'SETTINGS' => array('MAXLENGTH' => 20000),
			),
			array(
				'CODE'  => "ESHOPLOGISTIC_CHOSE_FRAME",
				'NAME'  => GetMessage('ESHOP_LOGISTIC_CHOSE_FRAME_ORDER_PROPERTY_NAME'),
				'DESCR' => GetMessage('ESHOP_LOGISTIC_CHOSE_FRAME_ORDER_PROPERTY_DESC')
			)
		);
		foreach($arProps as $prop) {
			self::handleProperty($prop);
		}

	}

	protected static function handleProperty($arProp){
		$proprtyGet=CSaleOrderProps::GetList(array("SORT" => "ASC"),array("CODE" => $arProp['CODE']));
		$existedProps=array();
		while($propElement=$proprtyGet->Fetch())
			$existedProps[$propElement['PERSON_TYPE_ID']]=$propElement['ID'];

		$return = true;

		$personTypeGet = CSalePersonType::GetList(Array("SORT" => "ASC"), Array());
		$allPersons = array();
		while($personType=$personTypeGet->Fetch())
			$allPersons[]=$personType['ID'];

		foreach($allPersons as $person){
			$propsGroupGet = CSaleOrderPropsGroup::GetList(
				array("SORT" => "ASC"),
				array("PERSON_TYPE_ID" => $person),
				false,
				array('nTopCount' => '1')
			);
			$propsGroup=$propsGroupGet->Fetch();
			$arFields = array(
				"PERSON_TYPE_ID" => $person,
				"NAME" => $arProp['NAME'],
				"TYPE" => "TEXT",
				"REQUIED" => "N",
				"DEFAULT_VALUE" => "",
				"SORT" => 100,
				"CODE" => $arProp['CODE'],
				"USER_PROPS" => "N",
				"IS_LOCATION" => "N",
				"IS_LOCATION4TAX" => "N",
				"PROPS_GROUP_ID" => $propsGroup['ID'],
				"SIZE1" => 10,
				"SIZE2" => 1,
				"DESCRIPTION" => $arProp['DESCR'],
				"IS_EMAIL" => "N",
				"IS_PROFILE_NAME" => "N",
				"IS_PAYER" => "N",
				"IS_FILTERED" => "Y",
				"IS_ZIP" => "N",
				"UTIL" => "Y"
			);
			if (isset($arProp['SETTINGS'])) {
				$arFields['SETTINGS'] = $arProp['SETTINGS'];
			}
			if(!array_key_exists($person,$existedProps)) {
				if(!CSaleOrderProps::Add($arFields)) $return = false;
			} elseif (isset($arProp['SETTINGS'])) {
				// Свойство уже создано на этом сайте раньше (без явного MAXLENGTH) -
				// донастраиваем лимит длины и на уже установленных копиях модуля.
				if(!CSaleOrderProps::Update($existedProps[$person], array('SETTINGS' => $arProp['SETTINGS']))) $return = false;
			}
		}
		return $return;
	}


	function InstallEvents()
	{
		$eventManager = EventManager::getInstance();
		$eventManager->registerEventHandlerCompatible(
			'sale',
			'onSaleDeliveryHandlersClassNamesBuildList',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\DeliveryBuildList',
			'deliveryBuildList'
		);

		$eventManager->registerEventHandlerCompatible(
			'sale',
			'OnSaleComponentOrderOneStepDelivery',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\ComponentOrder',
			'orderDeliveryBuildList'
		);

		$eventManager->registerEventHandlerCompatible(
			'sale',
			'OnSaleComponentOrderProperties',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\ComponentOrder',
			'saleOrderPropertyPvzFill'
		);

		$eventManager->registerEventHandlerCompatible(
			'sale',
			'OnSaleComponentOrderJsData',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\ComponentOrder',
			'hideAddressForPvz'
		);

		$eventManager->registerEventHandlerCompatible(
			'sale',
			'OnSaleOrderBeforeSaved',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\ComponentOrder',
			'saleOrderBeforeSaved'
		);

		$eventManager->registerEventHandlerCompatible(
			'sale',
			'OnOrderNewSendEmail',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\ComponentOrder',
			'saleOrderPropertyMail'
		);

		$eventManager->registerEventHandlerCompatible(
			'main',
			'OnAdminContextMenuShow',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\Unloading',
			'OrderDetailAdminContextMenuShow'
		);

		$eventManager->registerEventHandler(
			'sale',
			'onSaleAdminOrderInfoBlockShow',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\Unloading',
			'orderInfoBlockShow'
		);

		// Автовыгрузка: постановка заказа в очередь при смене статуса/оплате
		$eventManager->registerEventHandler(
			'sale',
			'OnSaleOrderSaved',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Agent\AutoExportHandler',
			'onOrderSaved'
		);

		return true;
	}

	function UnInstallEvents()
	{
		$eventManager = EventManager::getInstance();
		$eventManager->unRegisterEventHandler(
			'sale',
			'onSaleDeliveryHandlersClassNamesBuildList',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\DeliveryBuildList',
			'deliveryBuildList'
		);

		$eventManager->unRegisterEventHandler(
			'sale',
			'OnSaleComponentOrderOneStepDelivery',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\ComponentOrder',
			'orderDeliveryBuildList'
		);

		$eventManager->unRegisterEventHandler(
			'sale',
			'OnSaleComponentOrderProperties',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\ComponentOrder',
			'saleOrderPropertyPvzFill'
		);

		$eventManager->unRegisterEventHandler(
			'sale',
			'OnSaleComponentOrderJsData',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\ComponentOrder',
			'hideAddressForPvz'
		);

		$eventManager->unRegisterEventHandler(
			'sale',
			'OnSaleOrderBeforeSaved',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\ComponentOrder',
			'saleOrderBeforeSaved'
		);

		$eventManager->unRegisterEventHandler(
			'sale',
			'OnOrderNewSendEmail',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\ComponentOrder',
			'saleOrderPropertyMail'
		);

		$eventManager->unRegisterEventHandler(
			'main',
			'OnAdminContextMenuShow',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\Unloading',
			'OrderDetailAdminContextMenuShow'
		);

		$eventManager->unRegisterEventHandler(
			'sale',
			'onSaleAdminOrderInfoBlockShow',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Event\Unloading',
			'orderInfoBlockShow'
		);

		$eventManager->unRegisterEventHandler(
			'sale',
			'OnSaleOrderSaved',
			$this->MODULE_ID,
			'Eshoplogistic\Delivery\Agent\AutoExportHandler',
			'onOrderSaved'
		);

		return true;
	}


	private function installAgents()
	{
		$dateTime =  DateTime::createFromPhp( new \DateTime('now'));

		\CAgent::AddAgent(
			"Eshoplogistic\Delivery\Agent\CacheHandler::clean();",
			$this->MODULE_ID,
			"N",
			86400,
			$dateTime,
			"Y",
			$dateTime
		);

		\CAgent::AddAgent(
			"Eshoplogistic\Delivery\Agent\UnloadingHandler::update();",
			$this->MODULE_ID,
			"N",
			86400,
			$dateTime,
			"N",
			$dateTime
		);

		// Автовыгрузка заказов: при выключенной настройке запуск ничего не делает
		\CAgent::AddAgent(
			"Eshoplogistic\Delivery\Agent\AutoExportHandler::run();",
			$this->MODULE_ID,
			"N",
			300,
			$dateTime,
			"Y",
			$dateTime
		);
	}


	public function unInstallAgents()
	{
		\CAgent::RemoveModuleAgents($this->MODULE_ID);
	}

	function InstallFiles() {
		CopyDirFiles($_SERVER["DOCUMENT_ROOT"]."/bitrix/modules/".$this->MODULE_ID."/install/js/", $_SERVER["DOCUMENT_ROOT"]."/bitrix/js/".$this->MODULE_ID, true, true);
		CopyDirFiles($_SERVER["DOCUMENT_ROOT"]."/bitrix/modules/".$this->MODULE_ID."/install/css/", $_SERVER["DOCUMENT_ROOT"]."/bitrix/css/".$this->MODULE_ID, true, true);
		CopyDirFiles($_SERVER['DOCUMENT_ROOT']."/bitrix/modules/".$this->MODULE_ID."/install/components/",$_SERVER['DOCUMENT_ROOT'].'/bitrix/components', true, true);
		CopyDirFiles($_SERVER['DOCUMENT_ROOT']."/bitrix/modules/".$this->MODULE_ID."/install/view/",$_SERVER['DOCUMENT_ROOT'].'/bitrix/admin/', true, true);

		// remove stale unnamespaced copy of the component left over from older module versions
		// (had no CSRF/auth checks) - must run AFTER CopyDirFiles above, which re-copies the
		// whole install/components/ tree and would otherwise restore it right back
		DeleteDirFilesEx("/bitrix/components/button");

		return true;
	}

	function UnInstallFiles()	{
		DeleteDirFilesEx("/bitrix/js/".$this->MODULE_ID);
		DeleteDirFilesEx("/bitrix/css/".$this->MODULE_ID);
		DeleteDirFilesEx("/bitrix/components/".$this->MODULE_SHORT_ID."/button");
		DeleteDirFilesEx("/bitrix/components/".$this->MODULE_SHORT_ID."/widget_easy");
		DeleteDirFilesEx("/bitrix/components/button");
		@unlink($_SERVER['DOCUMENT_ROOT']."/bitrix/admin/eshoplogistic_delivery_form.php");
		@unlink($_SERVER['DOCUMENT_ROOT']."/bitrix/admin/eshoplogistic_delivery_checkstatus.php");
		@unlink($_SERVER['DOCUMENT_ROOT']."/bitrix/admin/eshoplogistic_delivery_updatestatus.php");
		@unlink($_SERVER['DOCUMENT_ROOT']."/bitrix/admin/eshoplogistic_delivery_clearstatus.php");
		@unlink($_SERVER['DOCUMENT_ROOT']."/bitrix/admin/eshoplogistic_delivery_print.php");
		@unlink($_SERVER['DOCUMENT_ROOT']."/bitrix/admin/eshoplogistic_delivery_additionalservices.php");
		@unlink($_SERVER['DOCUMENT_ROOT']."/bitrix/admin/eshoplogistic_delivery_terminalsearch.php");
		@unlink($_SERVER['DOCUMENT_ROOT']."/bitrix/admin/eshoplogistic_delivery_dimensionfields.php");
		@unlink($_SERVER['DOCUMENT_ROOT']."/bitrix/admin/eshoplogistic_delivery_autoexport.php");

		return true;
	}

	function DoInstall()
	{
		global $APPLICATION;

        if(CheckVersion(ModuleManager::getVersion("main"), "16.00.28")){

			$this->InstallDB();
			$this->InstallFiles();
			$this->createProptyes();
			$this->InstallEvents();
			$this->installAgents();
            ModuleManager::registerModule($this->MODULE_ID);

        }else{

            $APPLICATION->ThrowException(Loc::getMessage("ESHOP_LOGISTIC_INSTALL_ERROR_VERSION"));
        }
	}

	/** Шаг 1 - форма "Сохранить данные" (install/unstep1.php), шаг 2 - удаление.
	 * Сессию проверяет partner_modules.php / module_admin.php до вызова, форма шага 1
	 * передаёт sessid дальше.
	 */
	function DoUninstall()
	{
		global $APPLICATION;
		if ($APPLICATION->GetGroupRight($this->MODULE_ID) != "W") {
			return false;
		}
		$step = isset($_REQUEST['step']) ? (int)$_REQUEST['step'] : 1;
		if ($step < 2) {
			$APPLICATION->IncludeAdminFile(Loc::getMessage('ESHOP_LOGISTIC_UNINSTALL_TITLE'), __DIR__ . '/unstep1.php');
			return false;   // сюда не доходит: IncludeAdminFile() завершает страницу
		}
		$this->uninstallModule(isset($_REQUEST['savedata']) && $_REQUEST['savedata'] === 'Y');
		return true;
	}
}
?>
