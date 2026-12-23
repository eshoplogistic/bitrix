<?php

if (IsModuleInstalled('eshoplogistic.delivery')) {
	\CModule::IncludeModule('eshoplogistic.delivery');

	if (is_dir(dirname(__FILE__).'/install/js')) {
		$updater->CopyFiles("install/js", "js/eshoplogistic.delivery");
	}
	if (is_dir(dirname(__FILE__).'/install/css')) {
		$updater->CopyFiles("install/css", "css/eshoplogistic.delivery");
	}
	if (is_dir(dirname(__FILE__).'/install/components')) {
		$updater->CopyFiles("install/components", "/bitrix/components");
	}
	if (is_dir(dirname(__FILE__).'/install/view')) {
		$updater->CopyFiles("install/view", "admin");
	}

	// One-time cleanup of files shipped in very old releases and never removed since
	// (incremental updates only add/overwrite - they never delete files missing from the
	// package). Both were flagged by the marketplace security scan:
	// - install/components/button/ (this module's own copy, under bitrix/modules/...) -
	//   legacy unnamespaced "quick order button" component; its ajax.php has no CSRF/auth
	//   checks and is directly web-reachable if hit before/without running the installer.
	// - bitrix/components/button/ - the runtime copy of the same legacy component, installed
	//   via CopyDirFiles in earlier versions' InstallFiles(). Current InstallFiles() already
	//   removes this on every fresh install/reinstall, but sites that only ever apply
	//   incremental updates (like this one) never re-run InstallFiles().
	// - lib/options.php - dead duplicate of the root options.php page, accidentally shipped
	//   in version 2.4.5 and never cleaned up.
	DeleteDirFilesEx('/bitrix/modules/eshoplogistic.delivery/install/components/button');
	DeleteDirFilesEx('/bitrix/components/button');
	@unlink($_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/eshoplogistic.delivery/lib/options.php');
	// Профили ГТД (КИТ для первой версии API, классы GtdDoor/GtdTerminal): не регистрируются
	// с 3.0.17, удалены в 4.1.39. Службы, созданные на них раньше, ядро пропускает
	// (Delivery\Services\Manager: нет класса - запись SALE_DELIVERY_CREATE_OBJECT_ERROR).
	foreach (array('lib/profile/gtddoor.php', 'lib/profile/gtdterminal.php', 'lang/ru/lib/profile/gtddoor.php', 'lang/ru/lib/profile/gtdterminal.php') as $eslGtdFile) {
		@unlink($_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/eshoplogistic.delivery/'.$eslGtdFile);
	}

	// Строка "Выгрузка в ТК" в верхнем блоке заказа (Unloading::orderInfoBlockShow) -
	// InstallEvents() на обновлениях не вызывается, регистрируем здесь (INSERT IGNORE,
	// повторный запуск безопасен).
	\Bitrix\Main\EventManager::getInstance()->registerEventHandler(
		'sale',
		'onSaleAdminOrderInfoBlockShow',
		'eshoplogistic.delivery',
		'Eshoplogistic\Delivery\Event\Unloading',
		'orderInfoBlockShow'
	);

	// Скрытие поля "Адрес доставки" на доставке до ПВЗ (ComponentOrder::hideAddressForPvz)
	\Bitrix\Main\EventManager::getInstance()->registerEventHandlerCompatible(
		'sale',
		'OnSaleComponentOrderJsData',
		'eshoplogistic.delivery',
		'Eshoplogistic\Delivery\Event\ComponentOrder',
		'hideAddressForPvz'
	);

	// Настройка "Сохранять адрес ПВЗ в качестве адреса доставки" убрана: адрес ПВЗ теперь
	// подставляется всегда (ComponentOrder::saleOrderPropertyPvzFill)
	\Bitrix\Main\Config\Option::delete('eshoplogistic.delivery', array('name' => 'requary_pvz_address'));

	// Автовыгрузка заказов (Agent\AutoExportHandler): таблица очереди, обработчик сохранения
	// заказа и агент. InstallDB/InstallEvents на обновлениях не вызываются; всё ниже
	// безопасно запускать повторно (таблица и агент создаются, только если их нет,
	// регистрация обработчика - INSERT IGNORE).
	// updater.php выполняется до копирования новых файлов в модуль, поэтому класса
	// AutoExportTable в установленной версии ещё нет - подключаем его из пакета обновления.
	if (!class_exists('\Eshoplogistic\Delivery\Internals\AutoExportTable')) {
		require_once dirname(__FILE__) . '/lib/internals/autoexporttable.php';
	}
	\Eshoplogistic\Delivery\Internals\AutoExportTable::createTableIfMissing();
	\Bitrix\Main\EventManager::getInstance()->registerEventHandler(
		'sale',
		'OnSaleOrderSaved',
		'eshoplogistic.delivery',
		'Eshoplogistic\Delivery\Agent\AutoExportHandler',
		'onOrderSaved'
	);
	$eslAutoExportAgent = "Eshoplogistic\\Delivery\\Agent\\AutoExportHandler::run();";
	if (!\CAgent::GetList(array(), array('NAME' => $eslAutoExportAgent, 'MODULE_ID' => 'eshoplogistic.delivery'))->Fetch()) {
		$eslNow = \Bitrix\Main\Type\DateTime::createFromPhp(new \DateTime('now'));
		\CAgent::AddAgent($eslAutoExportAgent, 'eshoplogistic.delivery', 'N', 300, $eslNow, 'Y', $eslNow);
	}
}
