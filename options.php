<?
use Bitrix\Main\Localization\Loc,
	Bitrix\Main\HttpApplication,
	Bitrix\Main\Loader,
	Bitrix\Main\Config\Option,
	Bitrix\Main\Data\Cache,
	Bitrix\Main\UI;
use Bitrix\Sale\OrderStatus;
use Eshoplogistic\Delivery\Api\Counterparties;
use Eshoplogistic\Delivery\Config;
use Eshoplogistic\Delivery\Helpers\Dimensions;
use Eshoplogistic\Delivery\Helpers\ExportFileds;
use Eshoplogistic\Delivery\Helpers\ExportDataBuilder;
use Eshoplogistic\Delivery\Helpers\SenderCities;
use Eshoplogistic\Delivery\Helpers\StoreStock;
use Eshoplogistic\Delivery\Helpers\ShippingHelper;
use Eshoplogistic\Delivery\Agent\AutoExportHandler;

global $APPLICATION;

UI\Extension::load("ui.notification");

// Значок "?" с подсказкой при наведении (портируется текст из МойСклад, поле 'desc').
// __AdmSettingsDrawRow выводит подпись поля ($Option[1]) как есть, без экранирования,
// поэтому спан можно просто приклеить к тексту подписи. Сделано чистым CSS (см.
// .esl-hint в settings.css) вместо родового ui.hint - на этой странице подключаемые
// через UI\Extension ассеты не долетают до вывода (не тот пролог), а самодостаточный
// CSS-тултип работает без какого-либо JS вообще.
// $html = true - текст уже готовый HTML (из lang модуля, со ссылками): не экранируется.
function eslHint(string $text, string $modifier = '', bool $html = false): string
{
    $class = 'esl-hint' . ($modifier !== '' ? ' ' . $modifier : '');
    return $text === '' ? '' : ' <span class="' . htmlspecialcharsbx($class) . '" tabindex="0">?<span class="esl-hint__tip">' . ($html ? $text : htmlspecialcharsbx($text)) . '</span></span>';
}

// Приоритет источников габарита (Ширина/Высота/Длина): список из стандартного поля
// товара и/или произвольных свойств инфоблока, перебираемых по очереди - первое
// непустое значение и используется (см. Helpers\Dimensions::resolveForProducts).
// Сама панель - набор скрытых полей dimension_priority_{axis}, JSON которых собирает
// и перерисовывает settings.js (eslDimInit/eslDimAdd) по клику в диалоге-пикере
// (dimensionfields.php, тот же приём "не iframe", что и у "Поиск терминала").
function eslDimensionPriorityField(): string
{
    $axisLabels = array(
        'width' => Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_DIM_AXIS_WIDTH'),
        'height' => Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_DIM_AXIS_HEIGHT'),
        'length' => Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_DIM_AXIS_LENGTH'),
    );
    $config = Dimensions::getPriorityConfig();

    $html = '<div class="esl-dimpriority-wrap">';
    $html .= '<div class="esl-dimpriority-wrap__label">' . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_DIM_PRIORITY_TITLE')) . eslHint(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_DIM_PRIORITY_HINT')) . '</div>';
    $html .= '<div class="esl-dimpriority-wrap__content"><div class="esl-dimpriority" id="esl-dimpriority-root">';
    foreach ($axisLabels as $axis => $label) {
        // ENT_QUOTES явно: значение JSON (в т.ч. названия свойств из инфоблока, не
        // полностью доверенные данные) идёт в атрибут value='...' - по умолчанию
        // htmlspecialcharsbx не экранирует одинарные кавычки (ENT_COMPAT).
        $jsonValue = htmlspecialcharsbx(\Bitrix\Main\Web\Json::encode($config[$axis] ?? array()), ENT_QUOTES);
        $dialogUrl = '/bitrix/admin/eshoplogistic_delivery_dimensionfields.php?axis=' . $axis;
        $html .= '<div class="esl-dimpriority__axis" data-axis="' . $axis . '">'
            . '<div class="esl-dimpriority__head">'
            . '<span class="esl-dimpriority__title">' . htmlspecialcharsbx($label) . '</span>'
            . '<button type="button" class="esl-dimpriority__add" onclick="window.__eslDimDialog=(new BX.CAdminDialog({'
            . "'content_url': '" . $dialogUrl . "',"
            . "'draggable': true, 'resizable': true, 'width': 480, 'height': 420"
            . '}));window.__eslDimDialog.Show();">' . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_DIM_ADD_BUTTON')) . '</button>'
            . '</div>'
            . '<div class="esl-dimpriority__rows"></div>'
            . '<input type="hidden" class="esl-dimpriority__input" id="esl-dimpriority-input-' . $axis . '" name="dimension_priority_' . $axis . '" value=\'' . $jsonValue . '\'>'
            . '</div>';
    }
    $html .= '</div></div></div>';

    return $html;
}

// Дополнительные города отправки (портировано из МойСклад, sender-address-pvz-multi):
// список городов, из которых выбирается "Город-отправитель" в параметрах профиля доставки
// (см. Helpers\SenderCities). Тот же приём, что и у панели габаритов: скрытое поле
// sender_cities с JSON, которое собирает и перерисовывает settings.js (eslSenderCities*),
// города ищутся через API eShopLogistic (AjaxHandler::searchSenderCityAction).
function eslSenderCitiesField(): string
{
    $jsonValue = htmlspecialcharsbx(\Bitrix\Main\Web\Json::encode(SenderCities::getList()), ENT_QUOTES);

    return '<div class="esl-dimpriority-wrap esl-sendercities-wrap">'
        . '<div class="esl-dimpriority-wrap__label">' . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SENDER_CITIES_TITLE')) . eslHint(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SENDER_CITIES_HINT')) . '</div>'
        . '<div class="esl-dimpriority-wrap__content"><div class="esl-dimpriority" id="esl-sendercities-root">'
        . '<div class="esl-dimpriority__axis">'
        . '<div class="esl-dimpriority__rows esl-sendercities__rows"></div>'
        . '<div class="esl-sendercities__search">'
        . '<input type="text" class="esl-sendercities__query" placeholder="' . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SENDER_CITIES_PLACEHOLDER')) . '">'
        . '<button type="button" class="esl-dimpriority__add esl-sendercities__find">' . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SENDER_CITIES_FIND')) . '</button>'
        . '</div>'
        . '<div class="esl-sendercities__results"></div>'
        . '</div>'
        . '<input type="hidden" id="esl-sendercities-input" name="sender_cities" value=\'' . $jsonValue . '\'>'
        . '</div></div></div>';
}

// "Наличие на складах" (Helpers\StoreStock): каждому складу каталога выбираются города или
// регионы покупателей, которых он обслуживает. Таблицу и поиск рисует settings.js
// (eslStockStores*), выбор собирается JSON {ID склада: [коды]} в скрытое поле
// stock_store_locations (сохраняется ниже отдельно). Складу, который ещё ни разу не
// настраивали, подсказывается город из его названия (StoreStock::guessLocation).
function eslStockStoresField(array $storeList): string
{
    $saved = StoreStock::getStoreLocations();
    $labels = StoreStock::getLocationLabels(array_merge(array(), ...array_values($saved ?: array(array()))));

    $stores = array();
    $value = array();
    foreach ($storeList as $store) {
        $zones = array();
        if (array_key_exists($store['id'], $saved)) {
            foreach ($saved[$store['id']] as $code) {
                if (isset($labels[$code])) {
                    $zones[] = array('code' => $code, 'label' => $labels[$code]);
                }
            }
        } elseif ($guess = StoreStock::guessLocation($store['title'])) {
            $zones[] = $guess;
        }
        $store['zones'] = $zones;
        $stores[] = $store;
        $value[$store['id']] = array_column($zones, 'code');
    }

    $jsonStores = htmlspecialcharsbx(\Bitrix\Main\Web\Json::encode($stores), ENT_QUOTES);
    $jsonValue = htmlspecialcharsbx(\Bitrix\Main\Web\Json::encode((object)$value), ENT_QUOTES);

    return '<div class="esl-dimpriority-wrap esl-stockstores-wrap">'
        . '<div class="esl-dimpriority-wrap__label">' . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_STOCK_STORES')) . eslHint(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_STOCK_STORES_HINT')) . '</div>'
        . '<div class="esl-dimpriority-wrap__content"><div class="esl-stockstores" id="esl-stockstores-root" data-stores=\'' . $jsonStores . '\'></div>'
        . '<input type="hidden" id="esl-stockstores-input" name="' . StoreStock::OPTION_STORE_LOCATIONS . '" value=\'' . $jsonValue . '\'>'
        . '</div></div>';
}

// Доп. ключи виджета ESL для сайтов, кроме основного (мультисайтовость): виджет
// привязан к домену на стороне вендора, поэтому каждому доп. сайту нужен свой
// data-key. Хранится штатным сайто-специфичным Option (таблица b_option_site,
// см. Option::set(..., $siteId)) - Option::get сам подставляет общий ключ модуля,
// если для сайта override не задан, поэтому отдельной fallback-логики не нужно.
function eslWidgetKeySitesField(array $siteList, string $moduleId): string
{
    if (count($siteList) <= 1) {
        return '';
    }

    $html = '<div class="esl-sitekeys-wrap">';
    $html .= '<div class="esl-sitekeys-wrap__label">' . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_WIDGET_KEY_SITES_TITLE')) . eslHint(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_WIDGET_KEY_SITES_HINT')) . '</div>';
    $html .= '<div class="esl-sitekeys-wrap__content"><div class="esl-sitekeys">';
    foreach ($siteList as $siteId => $siteLabel) {
        // getRealValue (а не get) - чтобы показать именно override сайта, не
        // "подсвеченный" общий ключ: иначе непонятно, какие сайты реально
        // переопределены, а какие просто наследуют общий ключ.
        $value = Option::getRealValue($moduleId, 'widget_key', $siteId);
        $html .= '<div class="esl-sitekeys__row">'
            . '<span class="esl-sitekeys__site">' . htmlspecialcharsbx($siteLabel) . '</span>'
            . '<input type="text" class="esl-sitekeys__input" name="widget_key_site[' . htmlspecialcharsbx($siteId) . ']" value="' . htmlspecialcharsbx((string)$value) . '" placeholder="' . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_WIDGET_KEY_SITES_PLACEHOLDER')) . '">'
            . '</div>';
    }
    $html .= '</div></div></div>';

    return $html;
}

/** Предупреждение под «Ключом виджета»: при включённом виджете ключ пустой или API его
 * отклонил (Helpers\WidgetKey) - профили модуля на оформлении заказа скрыты.
 * @param array $siteList [SITE_ID => название]
 * @return array|null строка 'note' для __AdmSettingsDrawRow или null
 */
function eslWidgetKeyWarning(array $siteList): ?array
{
    if (!Option::get(Config::MODULE_ID, 'frame_lib')) {
        return null;
    }
    // Ключ => сайты с этим ключом. Сайты называем, только если ключи у них разные
    // (иначе у всех общий ключ модуля и список сайтов лишний).
    $byKey = array();
    foreach (($siteList ? array_keys($siteList) : array(false)) as $siteId) {
        $byKey[\Eshoplogistic\Delivery\Helpers\WidgetKey::getKey($siteId)][] = $siteId !== false ? (string)$siteList[$siteId] : '';
    }
    $lines = array();
    foreach ($byKey as $key => $sites) {
        $site = count($byKey) > 1 ? Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_WIDGET_KEY_WARN_SITES', array('#SITES#' => implode(', ', array_filter($sites)))) : '';
        if ($key === '') {
            $lines[] = Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_WIDGET_KEY_EMPTY_WARN', array('#SITE#' => $site));
            continue;
        }
        $at = \Eshoplogistic\Delivery\Helpers\WidgetKey::rejectedAt((string)$key);
        if ($at > 0) {
            $lines[] = Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_WIDGET_KEY_REJECTED_WARN', array(
                '#KEY#' => '***' . mb_substr((string)$key, -4),
                '#SITE#' => $site,
                '#DATE#' => ConvertTimeStamp($at, 'FULL'),
            ));
        }
    }
    if (!$lines) {
        return null;
    }
    return array('note' => '<div class="esl-status-note esl-status-note--warn esl-widget-key-warning">'
        . implode('<br>', array_map('htmlspecialcharsbx', $lines)) . '</div>');
}

/** Ключи виджета: '' => общий ключ модуля, SITE_ID => собственный ключ сайта (если задан)
 * @param array $siteList [SITE_ID => название]
 * @param string $moduleId
 * @return array
 */
function eslWidgetKeysBySite(array $siteList, string $moduleId): array
{
    $keys = array('' => trim((string)Option::getRealValue($moduleId, 'widget_key', '')));
    if (count($siteList) > 1) {
        foreach (array_keys($siteList) as $siteId) {
            $value = trim((string)Option::getRealValue($moduleId, 'widget_key', $siteId));
            if ($value !== '') {
                $keys[(string)$siteId] = $value;
            }
        }
    }
    return $keys;
}

/** Проверка ключей виджета в API после сохранения настроек (1 запрос widget/client на ключ).
 * Проверяется ключ, который изменился, и ключ, который сейчас помечен отклонённым (чтобы
 * отметка снялась сразу, когда ключ снова рабочий). Результат показывается после редиректа
 * (eslShowWidgetKeyCheck), отказ помечается так же, как отказ на оформлении заказа.
 * @param array $before eslWidgetKeysBySite до сохранения
 * @param array $after eslWidgetKeysBySite после сохранения
 * @param array $siteList [SITE_ID => название]
 */
function eslCheckWidgetKeysOnSave(array $before, array $after, array $siteList): void
{
    $sitesByKey = array();
    foreach ($after as $siteId => $key) {
        if ($key === '') {
            continue;
        }
        $changed = !array_key_exists($siteId, $before) || $before[$siteId] !== $key;
        if (!$changed && \Eshoplogistic\Delivery\Helpers\WidgetKey::rejectedAt($key) === 0) {
            continue;
        }
        $sitesByKey[$key][] = $siteId === '' ? '' : (string)($siteList[$siteId] ?? $siteId);
    }
    $results = array();
    foreach ($sitesByKey as $key => $sites) {
        $state = \Eshoplogistic\Delivery\Helpers\WidgetKey::checkOnSave((string)$key, function ($k) {
            return \Eshoplogistic\Delivery\Controller\AjaxHandler::ApiQuery('widget/client', ['key' => $k]);
        });
        $results[] = array(
            'key' => '***' . mb_substr((string)$key, -4),
            'sites' => count($sitesByKey) > 1 ? array_values(array_filter($sites)) : array(),
            'state' => $state,
        );
    }
    if ($results) {
        \Bitrix\Main\Application::getInstance()->getSession()->set('esl_widget_key_check', $results);
    }
}

/** Сообщения о проверке ключей виджета после сохранения настроек (показываются один раз) */
function eslShowWidgetKeyCheck(): void
{
    $session = \Bitrix\Main\Application::getInstance()->getSession();
    $results = $session->get('esl_widget_key_check');
    $session->remove('esl_widget_key_check');
    if (!is_array($results)) {
        return;
    }
    $codes = array(
        'accepted' => 'ESHOP_LOGISTIC_OPTIONS_WIDGET_KEY_CHECK_OK',
        'rejected' => 'ESHOP_LOGISTIC_OPTIONS_WIDGET_KEY_CHECK_REJECTED',
        'unknown' => 'ESHOP_LOGISTIC_OPTIONS_WIDGET_KEY_CHECK_UNKNOWN',
    );
    foreach ($results as $result) {
        $state = (string)($result['state'] ?? '');
        if (!isset($codes[$state])) {
            continue;
        }
        $sites = !empty($result['sites'])
            ? Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_WIDGET_KEY_WARN_SITES', array('#SITES#' => implode(', ', (array)$result['sites'])))
            : '';
        $text = Loc::getMessage($codes[$state], array('#KEY#' => (string)($result['key'] ?? ''), '#SITE#' => $sites));
        if ($state === 'rejected') {
            CAdminMessage::ShowMessage(array('MESSAGE' => $text, 'TYPE' => 'ERROR'));
        } else {
            CAdminMessage::ShowNote($text);
        }
    }
}

function eslSettingsToolbar(bool $withCache = false): string
{
    $html = '<div class="esl-toolbar" data-esl-toolbar>';
    if ($withCache) {
        $html .= '<div class="esl-toolbar-cache">'
            . '<button type="button" class="esl-toolbar-btn esl-toolbar-cache__button" onclick="eslogClearCach(this)" aria-describedby="esl-cache-help">'
            . '<span class="esl-toolbar-cache__icon" aria-hidden="true">&#8635;</span>'
            . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_CLEAR_CACHE_BTN')) . '</button>'
            . '<span class="esl-toolbar-cache__help" id="esl-cache-help">'
            . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_CLEAR_CACHE_HINT')) . '</span></div>';
    }

    return $html . '<div class="esl-toolbar-actions" role="group" aria-label="'
        . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SECTION_CONTROLS')) . '">'
        . '<button type="button" class="esl-toolbar-btn" data-esl-action="expand-all">'
        . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_EXPAND_ALL')) . '</button>'
        . '<button type="button" class="esl-toolbar-btn" data-esl-action="collapse-all">'
        . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_COLLAPSE_ALL')) . '</button>'
        . '</div></div>';
}

$request = HttpApplication::getInstance()->getContext()->getRequest();
$module_id = htmlspecialcharsbx($request["mid"] != "" ? $request["mid"] : $request["id"]);
$cacheDir = 'eshoplogistic';

$LOG_ELEMUPD_RIGHT = $APPLICATION->GetGroupRight($module_id);
if ($LOG_ELEMUPD_RIGHT>="R") :

	Loc::loadMessages(__FILE__);
	Loc::loadMessages($_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/eshoplogistic.delivery/lib/helpers/exportfileds.php');
	// Стандартные тексты ошибок оформления заказа - подсказкой в полях chose_frame/terminal_pvz.
	Loc::loadMessages($_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/eshoplogistic.delivery/lib/event/componentorder.php');
	Loader::includeModule($module_id);
	Loader::includeModule('sale');

	$siteClass = new EshopLogistic\Delivery\Api\Site();
	$authStatus = $siteClass->getAuthStatus();

	if($authStatus['success'] == true) {

		// Сколько дней аккаунт ещё проработает: бесплатные дни + оплаченные балансом.
		// При малом остатке статус жёлтый с просьбой пополнить баланс, а не зелёный.
		$daysLeft = (int)$authStatus['free_days'] + (int)$authStatus['paid_days'];
		$expiringSoon = false;
		if ($authStatus['blocked']) {
			$accountStatus = Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_BLOCKED");
			$noteStatusClass = 'esl-status-note--error';
		} else {
			$accountStatus = Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_ACTIVE");
			$expiringSoon = $daysLeft <= Config::AUTH_EXPIRING_DAYS;
			$noteStatusClass = $expiringSoon ? 'esl-status-note--warn' : 'esl-status-note--ok';
		}

		$note = Loc::getMessage(
			"ESHOP_LOGISTIC_AUTH_STATUS",
			array(
				'#BLOCKED#'    => $accountStatus,
				'#BALANSE#'    => $authStatus['balance'],
				'#FREE_DAYS#'  => $authStatus['free_days'],
				'#PAID_DAYS#' => $authStatus['paid_days'],
			)
		);
		if ($authStatus['blocked']) {
			$note .= '<br>' . Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_BLOCKED_HINT");
		} elseif ($expiringSoon) {
			$note .= '<br>' . Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_EXPIRING_HINT");
		}
	} else {
		$note = Loc::getMessage("ESHOP_LOGISTIC_UNAUTHORIZED");
		$noteStatusClass = 'esl-status-note--error';
	}
	$note = '<div class="esl-status-note ' . $noteStatusClass . '">' . $note . '</div>';

	$paySystemResult = \Bitrix\Sale\PaySystem\Manager::getList(array(
		'filter'  => array('ACTIVE' => 'Y'),
		'select' => array('ID', 'PAY_SYSTEM_ID', 'NAME')
	));

	$paySystemList = array();

	while ($paySystem = $paySystemResult->fetch())

	{
		if(!$paySystem['ID']) continue;
		$paySystemList[$paySystem['ID']] = $paySystem['NAME'].'['.$paySystem['ID'].']';
	}

    $statusesList = OrderStatus::getAllStatusesNames();

    \CUtil::InitJSCore(array('html5sortable'));
    \CUtil::InitJSCore(array('settings_lib'));
    $dbStatus = CSaleStatus::GetList(Array("SORT" => "ASC"), Array("LID" => LANGUAGE_ID), false, false, Array("ID", "NAME", "SORT"));
    while ($arStatus = $dbStatus->GetNext())
    {
        $statusBx[$arStatus["ID"]] = "[".$arStatus["ID"]."] ".$arStatus["NAME"];
    }
    $status_translate = Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_STATUS_TRANSLATE");
    $status_form = [];
    $status_form = Option::get(Config::MODULE_ID, 'status-form');
    if($status_form){
        $status_form = json_decode($status_form, true);
    }

    // Без кэша это синхронный сетевой запрос к api.esplc.ru (до ~10с при недоступном
    // API - см. Client) при КАЖДОМ открытии страницы настроек, даже если открыта вкладка
    // другого перевозчика. Кэшируем на тот же срок, что и остальные API-вызовы модуля.
    $counterpartiesCache = Cache::createInstance();
    $counterpartiesCacheKey = 'options-counterparties-delline-requesters';
    if ($counterpartiesCache->initCache(Config::CACHE_TIME, $counterpartiesCacheKey, Config::CACHE_DIR)) {
        $counterparties = $counterpartiesCache->getVars()['counterparties'];
    } elseif ($counterpartiesCache->startDataCache()) {
        $counterparties = new Counterparties();
        $counterparties = $counterparties->sendExport('delline', 'counterparties');
        $counterparties = $counterparties['data']??'';
        if (isset($counterparties['counterparties'])) {
            $counterpartiesCache->endDataCache(['counterparties' => $counterparties]);
        } else {
            $counterpartiesCache->abortDataCache();
        }
    } else {
        $counterparties = '';
    }
    // Заказчик перевозки ДЛ - выбор из контрагентов, доступных по учётным данным ДЛ
    // (WP 3.2.08). Пустое значение - брать из общих настроек кабинета eShopLogistic;
    // сохранённый ранее UID, которого нет в списке, не теряется при пересохранении.
    $dellineRequesters = array('' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_UID_DELLINE_DEFAULT"));
    foreach ((array)($counterparties['counterparties'] ?? array()) as $value) {
        if (isset($value['uid'], $value['name']) && is_string($value['uid']) && $value['uid'] !== '') {
            $dellineRequesters[$value['uid']] = $value['name'];
        }
    }
    $dellineRequesterHint = count($dellineRequesters) > 1
        ? Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_UID_DELLINE_HINT")
        : Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_UID_DELLINE_HINT_EMPTY");
    $dellineSavedRequester = (string)Option::get(Config::MODULE_ID, 'sender-uid-delline');
    if (!isset($dellineRequesters[$dellineSavedRequester])) {
        $dellineRequesters[$dellineSavedRequester] = Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_UID_DELLINE_SAVED", array('#UID#' => $dellineSavedRequester));
    }
    $counterFields = array('selectbox', $dellineRequesters);

    // Список свойств заказа для "api_address_requar". Свойства в Bitrix заводятся
    // отдельно на каждый тип плательщика (физ./юр. лицо), поэтому одноимённые поля
    // различаем подписью "Название [КОД] - Тип плательщика". Служебные (UTIL) свойства,
    // в т.ч. созданные самим модулем, на чекауте не выводятся - адрес ПВЗ в них не
    // подставить, поэтому их не показываем (кроме уже выбранных ранее, чтобы
    // пересохранение настроек не сбросило значение молча).
    $personTypeNames = array();
    $personTypeSites = array();
    $dbPersonTypes = CSalePersonType::GetList(array("SORT" => "ASC"), array());
    while ($personType = $dbPersonTypes->Fetch())
    {
        $personTypeNames[$personType['ID']] = $personType['NAME'];
        $personTypeSites[$personType['ID']] = implode(', ', (array)$personType['LIDS']);
    }
    // Несколько сайтов - у каждого свои типы плательщиков с одинаковыми названиями
    if (count(array_unique($personTypeSites)) > 1) {
        foreach ($personTypeNames as $id => $name) {
            $personTypeNames[$id] = $name . ' (' . $personTypeSites[$id] . ')';
        }
    }
    $addressRequarSelected = array_filter(array_map('trim', explode(',', (string)Option::get($module_id, 'api_address_requar'))));

    $fieldsFeatures = array();
    $dbRes = CSaleOrderProps::GetList(
        array(
            "PERSON_TYPE_ID" => "ASC",
            "SORT" => "ASC",
        )
    );
    while ($item = $dbRes->fetch())
    {
        if ($item['UTIL'] === 'Y' && !in_array((string)$item['ID'], $addressRequarSelected, true))
            continue;

        $label = $item['NAME'];
        if ($item['CODE'] !== '')
            $label .= ' [' . $item['CODE'] . ']';
        if (isset($personTypeNames[$item['PERSON_TYPE_ID']]))
            $label .= ' - ' . $personTypeNames[$item['PERSON_TYPE_ID']];
        $fieldsFeatures[$item['ID']] = $label;
    }

    // Свойства заказа в штатном порядке (плательщик, сортировка) - для настроек источника
    // данных получателя ниже: там приоритет = этот порядок.
    $orderPropsList = $fieldsFeatures;

    // Порядок выбранных полей = приоритет поиска адреса (первое заполненное).
    // Штатный multiselectbox отправляет значения в порядке <option> в DOM, поэтому
    // выбранные выводим первыми в сохранённом порядке; settings.js
    // (eslAddressOrderInit) переставляет <option> при изменении порядка пользователем.
    $fieldsFeaturesOrdered = array();
    foreach ($addressRequarSelected as $selectedId) {
        if (isset($fieldsFeatures[$selectedId])) {
            $fieldsFeaturesOrdered[$selectedId] = $fieldsFeatures[$selectedId];
        }
    }
    $fieldsFeatures = $fieldsFeaturesOrdered + $fieldsFeatures;

    // Настройки по умолчанию для выгрузки заказов по каждой службе доставки (ТК).
    // Общий набор полей строится циклом по списку служб, чтобы не дублировать одинаковые
    // 11 полей 14 раз; уникальные для отдельных ТК поля описаны в $transportServiceNiche.
    $paymentTypeValues = array(
        'not_selected'    => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PAYMENT_NONE"),
        'already_paid'    => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PAYMENT_PAID"),
        'cash_on_receipt' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PAYMENT_RECEIPT"),
    );
    $pickupValues = array(
        '1' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PICKUP_TK"),
        '0' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PICKUP_SELF"),
    );
    $vatValues = array(
        '-1' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_VAT_NONE"),
        '0'  => '0%',
        '5'  => '5%',
        '7'  => '7%',
        '10' => '10%',
        '22' => '22%',
    );
    $payerValues2 = array(
        'sender'   => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PAYER_SENDER"),
        'receiver' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PAYER_RECEIVER"),
    );
    $payerValues3 = $payerValues2 + array(
        'third' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PAYER_THIRD"),
    );

    $transportServiceNiche = array(
        'sdek' => array(
            array(
                "type-order-sdek",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_TYPE_ORDER_SDEK"),
                "1",
                array('selectbox', Loc::getMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_SDEK_1"))
            ),
        ),
        'boxberry' => array(
            array(
                "type_order-boxberry",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_TYPE_ORDER_BB"),
                "0",
                array('selectbox', Loc::getMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_BOXBERRY_1"))
            ),
            array(
                "packing_type-boxberry",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PACKING_BB"),
                "1",
                array('selectbox', Loc::getMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_BOXBERRY_2"))
            ),
            array(
                "order_issue-boxberry",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_ISSUE_BB"),
                "0",
                array('selectbox', Loc::getMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_BOXBERRY_3"))
            ),
        ),
        'yandex' => array(
            array(
                "platform_id-yandex",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PLATFORM_ID_YANDEX") . eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PLATFORM_ID_YANDEX_HINT")),
                "",
                array("text")
            ),
        ),
        'fivepost' => array(
            array(
                "platform_id-fivepost",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PLATFORM_ID_FIVEPOST") . eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PLATFORM_ID_FIVEPOST_HINT")),
                "",
                array("text")
            ),
        ),
        'delline' => array(
            array(
                "sender-time-from-delline",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_TIME_FROM_DELLINE"),
                "",
                array("text")
            ),
            array(
                "sender-time-to-delline",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_TIME_TO_DELLINE"),
                "",
                array("text")
            ),
            array(
                "sender-uid-delline",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_UID_DELLINE") . eslHint($dellineRequesterHint),
                "",
                $counterFields
            ),
            array(
                "mode-delline",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_MODE_DELLINE"),
                "auto",
                array('selectbox', Loc::getMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_DELLINE_2"))
            ),
            array(
                "sender-payer-delline",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PAYER") . eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PAYER_DELLINE_HINT")),
                "sender",
                array('selectbox', $payerValues3)
            ),
            array(
                "order-accept-delline",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_ACCEPT_DELLINE") . eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_ACCEPT_DELLINE_HINT")),
                "1",
                array('selectbox', Loc::getMessage("ESHOP_LOGISTIC_HELPERS_EXPORT_DELLINE_1"))
            ),
            array(
                "order-freight-type-delline",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_FREIGHT_TYPE"),
                "",
                array("text")
            ),
            array(
                "sender-counteragent-from-delline",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_COUNTERAGENT_FORM"),
                "0x92ee03691f25a9fe4be9910cd87ca9ca",
                array('selectbox', ExportFileds::dellineCounteragentForms())
            ),
            array(
                "sender-counteragent-name-delline",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_COUNTERAGENT_NAME"),
                "",
                array("text")
            ),
            array(
                "sender-counteragent-inn-delline",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_COUNTERAGENT_INN"),
                "",
                array("text")
            ),
            array(
                "order-comment-delline",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_COMMENT_DELLINE"),
                "",
                array("textarea", 3, 40)
            ),
        ),
        'kit' => array(
            array(
                "sender-uid-kit",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_UID_KIT") . eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_UID_KIT_HINT")),
                "",
                array("text")
            ),
        ),
        'pecom' => array(
            array(
                "order-content-pecom",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_CONTENT") . eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_CONTENT_PECOM_HINT")),
                "",
                array("text")
            ),
            array(
                "sender-payer-pecom",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PAYER"),
                "sender",
                array('selectbox', $payerValues2)
            ),
            array(
                "sender-requisites-name-pecom",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_REQUISITES_NAME_PECOM"),
                "",
                array("text")
            ),
            array(
                "sender-requisites-inn-pecom",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_REQUISITES_INN_PECOM"),
                "",
                array("text")
            ),
            array(
                "sender-org-type-pecom",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_ORG_TYPE_PECOM"),
                "3",
                array('selectbox', array(
                    '1' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_LEGAL"),
                    '2' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_IP_FULL_PECOM"),
                    '3' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_NATURAL"),
                ))
            ),
            array(
                "sender-identity-type-pecom",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_IDENTITY_TYPE_PECOM"),
                "passport",
                array('selectbox', ExportFileds::pecomSenderDocuments(true))
            ),
            array(
                "sender-identity-series-pecom",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_IDENTITY_SERIES_PECOM"),
                "",
                array("text")
            ),
            array(
                "sender-identity-number-pecom",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_IDENTITY_NUMBER_PECOM"),
                "",
                array("text")
            ),
            array(
                "sender-identity-date-pecom",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_IDENTITY_DATE_PECOM"),
                "",
                array("text")
            ),
            array(
                "sender-identity-first-name-pecom",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_IDENTITY_FIRST_NAME_PECOM"),
                "",
                array("text")
            ),
            array(
                "sender-identity-last-name-pecom",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_IDENTITY_LAST_NAME_PECOM"),
                "",
                array("text")
            ),
            array(
                "sender-identity-patronymic-pecom",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_IDENTITY_PATRONYMIC_PECOM"),
                "",
                array("text")
            ),
        ),
        'baikal' => array(
            array(
                "order-content-baikal",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_CONTENT"),
                "",
                array("text")
            ),
            array(
                "sender-payer-baikal",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PAYER"),
                "sender",
                array('selectbox', $payerValues2)
            ),
            array(
                "sender-email-baikal",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_EMAIL_BAIKAL"),
                "",
                array("text")
            ),
            array(
                "sender-type-baikal",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_SENDER_TYPE_BAIKAL"),
                "1",
                array('selectbox', array(
                    '1' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_LEGAL"),
                    '2' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_NATURAL"),
                ))
            ),
            array(
                "sender-org-form-baikal",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_ORG_FORM_BAIKAL"),
                "5",
                array('selectbox', array(
                    '1'  => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_NATURAL"),
                    '5'  => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_OOO"),
                    '6'  => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_OAO"),
                    '7'  => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_ZAO"),
                    '8'  => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_PAO"),
                    '9'  => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_IP"),
                    '12' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_AO"),
                ))
            ),
            array(
                "sender-company-baikal",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_COMPANY_BAIKAL"),
                "",
                array("text")
            ),
            array(
                "sender-inn-baikal",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_INN_BAIKAL"),
                "",
                array("text")
            ),
            array(
                "sender-kpp-baikal",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_KPP_BAIKAL"),
                "",
                array("text")
            ),
            array(
                "sender-identity-series-baikal",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_IDENTITY_SERIES_BAIKAL"),
                "",
                array("text")
            ),
            array(
                "sender-identity-number-baikal",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_IDENTITY_NUMBER_BAIKAL"),
                "",
                array("text")
            ),
            array(
                "sender-pickup-comment-baikal",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PICKUP_COMMENT_BAIKAL"),
                "",
                array("textarea", 3, 40)
            ),
        ),
        'dpd' => array(
            array(
                "order-content-dpd",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_CONTENT"),
                "",
                array("text")
            ),
            array(
                "order-costly-dpd",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_COSTLY_DPD"),
                "",
                array("checkbox")
            ),
            array(
                "produce-time-interval-dpd",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PRODUCE_TIME_DPD"),
                "9-18",
                array('selectbox', Loc::getMessage('ESHOP_LOGISTIC_HELPERS_PRODUCE_TIME_DPD'))
            ),
            array(
                "sender-email-dpd",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_EMAIL_DPD"),
                "",
                array("text")
            ),
            array(
                "sender-company-dpd",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_COMPANY_DPD"),
                "",
                array("text")
            ),
        ),
    );

    $transportServices = array(
        'sdek' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TK_SDEK"),
        'yandex' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TK_YANDEX"),
        'fivepost' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TK_FIVEPOST"),
        'postrf' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TK_POSTRF"),
        'delline' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TK_DELLINE"),
        'pecom' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TK_PECOM"),
        'baikal' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TK_BAIKAL"),
        'kit' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TK_KIT"),
        'halva' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TK_HALVA"),
        'magnit' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TK_MAGNIT"),
        'dpd' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TK_DPD"),
        'integral' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TK_INTEGRAL"),
        'sberlogistics' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TK_SBERLOGISTICS"),
        'pochtalion' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TK_POCHTALION"),
    );

    // Службы, для которых МойСклад показывает кнопку поиска терминала (совпадает с
    // теми, у кого в Iframe.php поле sender-terminal-* имеет type=textNbutton).
    $terminalSearchServices = array('sdek', 'boxberry', 'yandex', 'kit', 'pecom', 'delline', 'dpd', 'baikal');

    // Сверка с МойСклад (Iframe.php, по каждой службе): часть общих полей там
    // показывается не всем ТК, а только тем, где они осмысленны. Список служб по
    // каждой фиче - общий с form.php/unloading.php, см. Config::CARRIER_FEATURE_SCOPE.
    $pickupTerminalServices = Config::CARRIER_FEATURE_SCOPE['pickup_terminal'];
    $typePriceNullServices = Config::CARRIER_FEATURE_SCOPE['type_price_null'];
    $takePaymentServices = Config::CARRIER_FEATURE_SCOPE['take_payment'];
    $combinePlacesServices = Config::CARRIER_FEATURE_SCOPE['combine_places'];
    $sellerServices = Config::CARRIER_FEATURE_SCOPE['seller'];

    $transportServiceNiche['yandex'][] = array(
        'print-count-yandex',
        Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_PRINT_COUNT_YANDEX'),
        '',
        array('selectbox', Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_PRINT_COUNTS_YANDEX'))
    );
    $transportServiceNiche['integral'] = array(
        array('delivery-variant-integral', Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_VARIANT'), 'sdek', array('selectbox', ExportFileds::integralVariants())),
        array('order-content-integral', Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_CONTENT'), '', array('text')),
    );
    $transportServiceNiche['halva'][] = array('order-packing-halva', Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_PACKING'), '', array('checkbox'));
    $transportServiceNiche['magnit'][] = array('receiver-last-name-magnit', Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_RECEIVER_LAST_NAME'), '', array('text'));
    $transportServiceNiche['kit'][] = array('delivery-variant-kit', Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_VARIANT'), '1', array('selectbox', Loc::getMessage('ESHOP_LOGISTIC_HELPERS_EXPORT_KIT_2')));
    $transportServiceNiche['kit'][] = array('pickup-comment-kit', Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_PICKUP_COMMENT_BAIKAL'), '', array('textarea', 3, 40));

    foreach (Config::PRINT_FORM_PAPER_TYPES as $carrier => $formats) {
        $transportServiceNiche[$carrier][] = array(
            'print-paper-' . $carrier,
            Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_PRINT_PAPER'),
            '',
            array('selectbox', array('' => Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_PAYMENT_NONE')) + array_combine($formats, $formats))
        );
    }

    $receiverDefaults = array(
        'sdek' => array(
            'receiver-type' => array('selectbox', Loc::getMessage('ESHOP_LOGISTIC_HELPERS_RECEIVER_TYPES')),
        ),
        'kit' => array(
            'receiver-legal' => array('selectbox', Loc::getMessage('ESHOP_LOGISTIC_HELPERS_EXPORT_KIT_1')),
            'receiver-company' => array('text'),
            'receiver-inn' => array('text'),
            'receiver-kpp' => array('text'),
            'receiver-unp' => array('text'),
            'receiver-bin' => array('text'),
        ),
    );
    foreach ($receiverDefaults as $carrier => $fields) {
        foreach ($fields as $key => $type) {
            $transportServiceNiche[$carrier][] = array(
                $key . '-' . $carrier,
                Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_' . strtoupper(str_replace('-', '_', $key))),
                isset($type[1]) ? (string)key($type[1]) : '',
                $type
            );
        }
    }

    $transportOptions = array('<span id="esl-carriers-boundary-start" hidden></span>');
    foreach ($transportServices as $svcCode => $svcHeading) {
        $transportOptions[] = '<span class="esl-carrier-heading" data-esl-service="' . htmlspecialcharsbx($svcCode) . '">' . htmlspecialcharsbx($svcHeading) . '</span>';
        $transportOptions[] = array(
            "payment_type-$svcCode",
            Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PAYMENT_TYPE"),
            "not_selected",
            array('selectbox', $paymentTypeValues)
        );
        if (in_array($svcCode, $pickupTerminalServices, true)) {
            $transportOptions[] = array(
                "type_delivery_from_tk-$svcCode",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PICKUP") . eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PICKUP_HINT")),
                "0",
                array('selectbox', $pickupValues)
            );
            $transportOptions[] = array(
                "sender-terminal-$svcCode",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_TERMINAL") . eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_TERMINAL_HINT")),
                "",
                array("text")
            );
            // Поиск терминала по адресу доступен только там, где он есть в МойСклад
            // (в 5Post он там же отключён, а у остальных служб этого поля вообще нет).
            if (in_array($svcCode, $terminalSearchServices, true)) {
                // Кнопка переезжает в ячейку поля "Код терминала отгрузки" рядом с инпутом
                // (см. relocateInlineButtons() в settings.js) - здесь она лишь временно
                // рендерится отдельной строкой, которую JS сразу убирает.
                $transportOptions[] = array(
                    'note' => '<button type="button" class="esl-inline-btn esl-terminal-search-btn" title="' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_TERMINAL_SEARCH_BUTTON")) . '" onclick="window.__eslTerminalDialog=(new BX.CAdminDialog({'
                        . "'content_url': '/bitrix/admin/eshoplogistic_delivery_terminalsearch.php?service=" . $svcCode . "&target=sender-terminal-" . $svcCode . "',"
                        . "'draggable': true, 'resizable': true, 'width': 620, 'height': 480"
                        . '}));window.__eslTerminalDialog.Show();"><svg width="14" height="14" viewBox="0 0 15 15" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M10.6 10.6L14 14M12.3 6.65C12.3 9.73 9.73 12.3 6.65 12.3C3.57 12.3 1 9.73 1 6.65C1 3.57 3.57 1 6.65 1C9.73 1 12.3 3.57 12.3 6.65Z" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg></button>'
                );
            }
        }
        if (in_array($svcCode, $typePriceNullServices, true)) {
            $transportOptions[] = array(
                "type-price-null-$svcCode",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PRICE_NULL") . eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_PRICE_NULL_HINT")),
                "",
                array("checkbox")
            );
        }
        if (in_array($svcCode, $takePaymentServices, true)) {
            $transportOptions[] = array(
                "take-payment-default-$svcCode",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_TAKE_PAYMENT"),
                "",
                array("checkbox")
            );
        }
        $transportOptions[] = array(
            "cost-custom-delivery-$svcCode",
            Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_VAT") . ($svcCode === 'sdek' ? eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_VAT_SDEK_HINT")) : ''),
            "-1",
            array('selectbox', $vatValues)
        );
        if (in_array($svcCode, $sellerServices, true)) {
            $transportOptions[] = array(
                "seller-name-$svcCode",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_SELLER_NAME") . ($svcCode === 'sdek' ? eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_SELLER_NAME_HINT")) : ''),
                "",
                array("text")
            );
            $transportOptions[] = array(
                "seller-phone-$svcCode",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_SELLER_PHONE") . ($svcCode === 'sdek' ? eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_SELLER_PHONE_HINT")) : ''),
                "",
                array("text")
            );
        }

        if (Config::isCarrierFeatureEnabled('sender_company', $svcCode)) {
            $transportOptions[] = array(
                'sender-company-' . $svcCode,
                Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_SENDER_COMPANY'),
                '',
                array('text')
            );
        }

        if (isset($transportServiceNiche[$svcCode])) {
            foreach ($transportServiceNiche[$svcCode] as $nicheField) {
                $transportOptions[] = $nicheField;
                if (in_array($nicheField[0], ['order-freight-type-delline', 'order-content-baikal'], true)) {
                    $transportOptions[] = [
                        'note' => '<button type="button" class="esl-inline-btn esl-freight-search" data-service="' . $svcCode . '" data-target="' . $nicheField[0] . '">'
                            . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_FREIGHT_SEARCH')) . '</button>',
                    ];
                }
            }
        }

        if (in_array($svcCode, $combinePlacesServices, true)) {
            $transportOptions[] = htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_MERGE_SECTION"));
            $transportOptions[] = array(
                "combine-places-apply-$svcCode",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_COMBINE_PLACES") . ($svcCode === 'sdek' ? eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_COMBINE_PLACES_SDEK_HINT")) : ''),
                "",
                array("checkbox")
            );
            $transportOptions[] = array(
                "combine-places-dimensions-$svcCode",
                Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_COMBINE_PLACES_DIMENSIONS") . ($svcCode === 'sdek' ? eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_COMBINE_PLACES_DIMENSIONS_SDEK_HINT")) : ''),
                "",
                array("text")
            );
            // Вес итогового места передаётся только Магниту (WP 3.2.15).
            if ($svcCode === 'magnit') {
                $transportOptions[] = array(
                    "combine-places-weight-$svcCode",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_COMBINE_PLACES_WEIGHT"),
                    "",
                    array("text")
                );
            }
        }

        // Кнопка добавления доп.полей - всегда последней строкой блока службы
        // (после всех общих и нишевых полей), а не сразу под заголовком.
        $transportOptions[] = array(
            'note' => '<input type="button" class="button esl-addservice-btn" value="' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TKD_ADDFIELD_BUTTON")) . '" onclick="(new BX.CAdminDialog({'
                . "'content_url': '/bitrix/admin/eshoplogistic_delivery_additionalservices.php?service=" . $svcCode . "',"
                . "'draggable': true, 'resizable': true, 'width': 700, 'height': 500"
                . '})).Show();">'
        );
    }
    $transportOptions[] = '<span id="esl-carriers-boundary-end" hidden></span>';

    // ТК для автовыгрузки - все службы с выгрузкой заказа (Boxberry в настройках ТК нет)
    $autoExportCarriers = array();
    foreach (ShippingHelper::UNLOADING_CODES as $carrierCode) {
        $autoExportCarriers[$carrierCode] = $transportServices[$carrierCode]
            ?? ((string)Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TK_' . strtoupper($carrierCode)) ?: $carrierCode);
    }

    // Предупреждение: автовыгрузка включена для Деловых Линий (выбраны явно или "все", и
    // служба подключена в кабинете ESL), а наименования и ИНН отправителя в настройках нет.
    $autoExportSelected = array_filter(explode(',', (string)Option::get($module_id, AutoExportHandler::OPTION_CARRIERS)));
    $autoExportDellineWarning = AutoExportHandler::isEnabled()
        && ($autoExportSelected ? in_array('delline', $autoExportSelected, true) : isset($authStatus['settings']['delline']))
        && trim((string)Option::get($module_id, 'sender-counteragent-name-delline')) === ''
        && trim((string)Option::get($module_id, 'sender-counteragent-inn-delline')) === '';

    foreach ($transportOptions as &$transportOption) {
        if (($transportOption[3][0] ?? null) === 'text' && !isset($transportOption[3][1])) {
            $transportOption[3][1] = 30;
        }
    }
    unset($transportOption);

    // Список сайтов для доп. ключей виджета (см. eslWidgetKeySitesField) - нужен и
    // при отрисовке формы, и при сохранении (ниже).
    $siteList = array();
    $dbSite = \CSite::GetList('sort', 'asc', array('ACTIVE' => 'Y'));
    while ($site = $dbSite->Fetch()) {
        $siteList[$site['LID']] = $site['NAME'] . ' (' . $site['SERVER_NAME'] . ')';
    }

    // Склады каталога для "Наличия на складах" (Helpers\StoreStock)
    $storeList = StoreStock::getStoreList();

    $aTabs = array(
		array(
			"DIV"       => "edit",
			"TAB"       => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TAB_NAME"),
			"OPTIONS" => array(
				array('note' => eslSettingsToolbar(true)),
				'<span class="esl-section-heading">' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_SECTION_ACCESS")) . '</span>',
				array(
					'note' => $note
				),
				array(
					"api_key",
					Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_API_KEY"),
					"",
					array("text")
				),
				array(
					"api_yamap_key",
					Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_API_YAMAP_KEY"),
					"",
					array("text")
				),
                array(
                    'note' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_API_YAMAP_KEY_DESC")
                ),
				'<span class="esl-section-heading" id="esl-diagnostics-title">' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_SECTION_DIAGNOSTICS")) . '</span>',
				array(
					"api_log",
					Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_API_LOG"),
					"",
					array("checkbox")
				),
                array(
                    'note' => '<div class="esl-settings-note-action">'
                        . '<span>' . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_API_LOG_DESC')) . '</span>'
                        . '<a class="esl-toolbar-btn" href="/bitrix/admin/event_log.php?set_filter=Y&amp;find_module_id=' . urlencode(Config::MODULE_ID)
                        . '&amp;lang=' . htmlspecialcharsbx(LANGUAGE_ID) . '" target="_blank" rel="noopener">'
                        . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_OPEN_EVENT_LOG')) . '</a></div>'
                ),
                '<span class="esl-section-heading" id="esl-widget-title">' . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SECTION_WIDGET')) . '</span>',
                array(
                    "frame_lib",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_FRAME_LIB"),
                    "",
                    array("checkbox")
                ),
                // Ключи виджета показываются только при включённом корзинном виджете
                // (правило 'frame_lib' в ESL_VISIBILITY_RULES, install/js/settings.js).
                array(
                    "widget_key",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_WIDGET_KEY"),
                    "",
                    array("text")
                ),
                // null - пропускается __AdmSettingsDrawRow без вывода строки (при
                // одном сайте отдельные ключи ни к чему).
                count($siteList) > 1 ? array('note' => eslWidgetKeySitesField($siteList, $module_id)) : null,
                // Ключ пустой или отклонён API - доставка модуля скрыта на чекауте (Helpers\WidgetKey)
                eslWidgetKeyWarning($siteList),
                // Сопоставление оплат влияет на расчёт доставки - сразу после доступа,
                // а не в конце длинной страницы.
				'<span class="esl-section-heading">' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_SECTION_PAYMENT")) . '</span>',
                array(
                    "api_payment_check",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_PAYMENT_CHECK"),
                    "",
                    array("checkbox")
                ),
                array(
                    'note' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_PAYMENT_DESCRIPTION")
                ),
				array(
					"api_payment_card",
					Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_PAYMENT_CARD"),
                    '',
					['multiselectbox', $paySystemList]
				),
				array(
					"api_payment_cache",
					Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_PAYMENT_CACHE"),
                    '',
					['multiselectbox', $paySystemList]
				),
				array(
					"api_payment_cashless",
					Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_PAYMENT_CASHLESS"),
                    '',
					['multiselectbox', $paySystemList]
				),
				array(
					"api_payment_prepay",
					Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_PAYMENT_PREPAY"),
                    '',
					['multiselectbox', $paySystemList]
				),
                array(
                    "api_payment_upon_receipt",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_PAYMENT_RECEIPT"),
                    '',
                    ['multiselectbox', $paySystemList]
                ),
				'<span class="esl-section-heading">' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_SECTION_PACKAGE")) . '</span>',
                // Сначала откуда брать габариты, затем запасные значения - в том же
                // порядке, в каком модуль их применяет.
                eslDimensionPriorityField(),
                array(
                    'note' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_PACKAGE_DEFAULTS_NOTE")
                ),
                array(
                    "weight_default",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_WEIGHT_DEFAULT"),
                    "1",
                    array("text")
                ),
                array(
                    "width_default",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_WIDTH_DEFAULT"),
                    "",
                    array("text")
                ),
                array(
                    "height_default",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_HEIGHT_DEFAULT"),
                    "",
                    array("text")
                ),
                array(
                    "length_default",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_LENGTH_DEFAULT"),
                    "",
                    array("text")
                ),
				'<span class="esl-section-heading">' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_SECTION_SENDER_CITIES")) . '</span>',
                eslSenderCitiesField(),
				'<span class="esl-section-heading">' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_SECTION_STOCK")) . '</span>',
                array(
                    StoreStock::OPTION_ENABLED,
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_STOCK_CHECK") . eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_STOCK_CHECK_HINT")),
                    "",
                    array("checkbox")
                ),
                array(
                    StoreStock::OPTION_MODE,
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_STOCK_MODE"),
                    StoreStock::MODE_FULL,
                    array("selectbox", array(
                        StoreStock::MODE_FULL => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_STOCK_MODE_FULL"),
                        StoreStock::MODE_ANY => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_STOCK_MODE_ANY"),
                    ))
                ),
                array(
                    StoreStock::OPTION_RESERVE,
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_STOCK_RESERVE") . eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_STOCK_RESERVE_HINT")),
                    "",
                    array("checkbox")
                ),
                $storeList
                    ? eslStockStoresField($storeList)
                    : array('note' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_STOCK_NO_STORES")),
                // Проверка включена, а ни у одного склада нет городов: предупреждение показывает
                // settings.js (eslStockWarningUpdate) по текущему состоянию формы.
                $storeList
                    ? array('note' => '<div class="esl-status-note esl-status-note--warn esl-stock-warning"></div>')
                    : null,
				'<span class="esl-section-heading" id="esl-address-title">' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_SECTION_ADDRESS")) . '</span>',
                array(
                    "api_address_requar",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_ADDRESS_REQUAR") . eslHint(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_ADDRESS_REQUAR_HINT")),
                    '',
                    ['multiselectbox', $fieldsFeatures]
                ),
				'<span class="esl-section-heading" id="esl-price-title">' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_SECTION_PRICE")) . '</span>',
                array(
                    "price_hide",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_PRICE_HIDE"),
                    "",
                    array("checkbox")
                ),
                array(
                    "price_empty",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_PRICE_EMPTY"),
                    "",
                    array("text")
                ),
				'<span class="esl-section-heading">' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_SECTION_CHECKOUT_CHECKS")) . '</span>',
                array(
                    "requary_pvz",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_REQUARY_PVZ"),
                    "",
                    array("checkbox")
                ),
                array(
                    "terminal_pvz",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TERMINAL_PVZ"),
                    "",
                    array("text")
                ),
                array(
                    "chose_frame",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_CHOSE_FRAME"),
                    "",
                    array("text")
                ),
			),
		),
        array(
            "DIV"       => "unloading",
            "TAB"       => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_UNLOADING_TITLE"),
            "OPTIONS" => array_merge(array(
                array('note' => eslSettingsToolbar()),
                '<span class="esl-section-heading">' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_SECTION_SENDER")) . '</span>',
                array(
                    "sender-name",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_NAME"),
                    "",
                    array("text")
                ),
                array(
                    "sender-phone",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_PHONE"),
                    "",
                    array("text")
                ),
                array(
                    "sender-email",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_EMAIL"),
                    "",
                    array("text")
                ),
                array(
                    "sender-region",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_REGION"),
                    "",
                    array("text")
                ),
                array(
                    "sender-city",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_CITY"),
                    "",
                    array("text")
                ),
                array(
                    "sender-street",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_STREET"),
                    "",
                    array("text")
                ),
                array(
                    "sender-house",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_HOUSE"),
                    "",
                    array("text")
                ),
                array(
                    "sender-room",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_S_ROOM"),
                    "",
                    array("text")
                ),
            ), array(
                '<span class="esl-section-heading" id="esl-carriers-title">' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_SECTION_CARRIERS")) . '</span>',
            ), $transportOptions, array(
                '<span class="esl-section-heading">' . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_EXPORT_ACTIONS')) . '</span>',
                array(
                    'after-unloading-status',
                    Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_AFTER_EXPORT'),
                    '',
                    array('selectbox', array('' => Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_PAYMENT_NONE')) + $statusesList)
                ),
                // Дата передачи груза по умолчанию - ExportFileds::shipmentDate()
                array(
                    'shipment-days',
                    Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SHIPMENT_DAYS') . eslHint(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SHIPMENT_DAYS_HINT')),
                    '1',
                    array('selectbox', array_combine(range(0, 10), range(0, 10)))
                ),
                array(
                    ExportFileds::OPTION_SHIPMENT_WEEKENDS,
                    Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SHIPMENT_WEEKENDS') . eslHint(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SHIPMENT_WEEKENDS_HINT')),
                    ExportFileds::SHIPMENT_WEEKENDS_DEFAULT,
                    array('multiselectbox', array_combine(range(1, 7), array_map(function ($day) {
                        return Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_WEEKDAY_' . $day);
                    }, range(1, 7))))
                ),
                // Откуда брать данные получателя - ExportDataBuilder::RECEIVER_PROPERTY_OPTIONS
                array(
                    ExportDataBuilder::RECEIVER_PROPERTY_OPTIONS['FIO'],
                    Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_RECEIVER_NAME_PROPS') . eslHint(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_RECEIVER_PROPS_HINT')),
                    '',
                    array('multiselectbox', $orderPropsList)
                ),
                array(
                    ExportDataBuilder::RECEIVER_PROPERTY_OPTIONS['PHONE'],
                    Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_RECEIVER_PHONE_PROPS') . eslHint(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_RECEIVER_PROPS_HINT')),
                    '',
                    array('multiselectbox', $orderPropsList)
                ),
                array(
                    ExportDataBuilder::RECEIVER_PROPERTY_OPTIONS['EMAIL'],
                    Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_RECEIVER_EMAIL_PROPS') . eslHint(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_RECEIVER_PROPS_HINT')),
                    '',
                    array('multiselectbox', $orderPropsList)
                ),
                array(
                    ExportDataBuilder::RECEIVER_PROPERTY_OPTIONS['COMPANY'],
                    Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_RECEIVER_COMPANY_PROPS') . eslHint(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_RECEIVER_COMPANY_PROPS_HINT')),
                    '',
                    array('multiselectbox', $orderPropsList)
                ),
                array(
                    ExportDataBuilder::RECEIVER_PROPERTY_OPTIONS['RECEIVER_INN'],
                    Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_RECEIVER_INN_PROPS') . eslHint(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_RECEIVER_INN_PROPS_HINT')),
                    '',
                    array('multiselectbox', $orderPropsList)
                ),
                // Автовыгрузка заказов - Agent\AutoExportHandler
                '<span class="esl-section-heading">' . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_AUTO_EXPORT')) . '</span>',
                // Описание автовыгрузки - в подсказке у галки (HTML из lang: абзацы и ссылка на
                // документацию Битрикса; esl-hint--interactive - на подсказку можно навести курсор
                // и нажать ссылку), под заголовком - только ссылка на журнал.
                array('note' => '<div class="esl-settings-note-action esl-autoexport-journal">'
                    . '<a href="eshoplogistic_delivery_autoexport.php?lang=' . htmlspecialcharsbx(LANGUAGE_ID) . '">'
                    . htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_AUTO_EXPORT_JOURNAL')) . '</a></div>'),
                array(
                    AutoExportHandler::OPTION_ENABLED,
                    Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_AUTO_EXPORT_ENABLED')
                        . eslHint((string)Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_AUTO_EXPORT_NOTE', array(
                            '#CRON_DOC_URL#' => 'https://dev.1c-bitrix.ru/learning/course/index.php?COURSE_ID=37&amp;LESSON_ID=5507',
                        )), 'esl-hint--wide esl-hint--interactive', true),
                    'N',
                    array('checkbox')
                ),
                array(
                    AutoExportHandler::OPTION_STATUSES,
                    Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_AUTO_EXPORT_STATUSES'),
                    '',
                    array('multiselectbox', $statusesList)
                ),
                array(
                    AutoExportHandler::OPTION_CARRIERS,
                    Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_AUTO_EXPORT_CARRIERS'),
                    '',
                    array('multiselectbox', $autoExportCarriers)
                ),
                array(
                    AutoExportHandler::OPTION_DELAY,
                    Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_AUTO_EXPORT_DELAY') . eslHint(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_AUTO_EXPORT_DELAY_HINT')),
                    '0',
                    array('selectbox', array_combine(AutoExportHandler::DELAY_VALUES, array_map(function ($minutes) {
                        return $minutes === 0
                            ? Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_AUTO_EXPORT_DELAY_NONE')
                            : Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_AUTO_EXPORT_DELAY_MIN', array('#N#' => $minutes));
                    }, AutoExportHandler::DELAY_VALUES)))
                ),
                array(
                    AutoExportHandler::OPTION_ONLY_PAID,
                    Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_AUTO_EXPORT_ONLY_PAID'),
                    'N',
                    array('checkbox')
                ),
                array(
                    AutoExportHandler::OPTION_ERROR_STATUS,
                    Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_AUTO_EXPORT_ERROR_STATUS'),
                    '',
                    array('selectbox', array('' => Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_TKD_PAYMENT_NONE')) + $statusesList)
                ),
                // Деловые Линии без наименования и ИНН отправителя не примут заказ - агент
                // отклонит каждый такой заказ (ExportValidator::validateAuto). Предупреждаем
                // заранее по сохранённым настройкам.
                $autoExportDellineWarning
                    ? array('note' => '<div class="esl-status-note esl-status-note--warn">' . Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_AUTO_EXPORT_DELLINE_WARN') . '</div>')
                    : null,
                '<span class="esl-section-heading">' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_STATUS_UNLOADING")) . '</span>',
                array(
                    'note' => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_CRON_URL_UNLOADING")
                ),
                array(
                    "cron-status-unloading",
                    Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_CRON_UNLOADING_STATUS"),
                    '',
                    ['multiselectbox', $statusesList]
                ),
                array(
                    "status-form",
                    "",
                    "",
                    array("text")
                ),
                '<span class="esl-section-heading">' . htmlspecialcharsbx(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_STATUS_ORDER")) . '</span>',
            )),
        ),
		array(
			"DIV"       => "faq",
			"TAB"       => Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_TAB2_NAME"),
		),
	);

	// Создаётся до обработки POST: конструктор читает tabControl_active_tab из запроса,
	// и после сохранения редирект возвращает на ту же вкладку (ActiveTabParam).
	$tabControl = new CAdminTabControl(
		"tabControl",
		$aTabs
	);

	if($request->isPost() && $request["apply"] && check_bitrix_sessid() && $LOG_ELEMUPD_RIGHT>="W"){

		Cache::clearCache(true, $cacheDir);
		// Кроме файлового кэша (статус авторизации, город отправления) чистим ещё и
		// managed-кэш результатов расчёта доставки (см. Api\Delivery::getLocationDeliveryData) -
		// иначе после исправления ключа покупатели ещё до часа получали бы старую ошибку расчёта.
		\Bitrix\Main\Application::getInstance()->getManagedCache()->cleanDir($cacheDir);

		$autoExportWasEnabled = AutoExportHandler::isEnabled();

		// Ключи виджета до сохранения: после сохранения в API проверяются только изменённые
		// (и помеченные отклонёнными) - см. eslCheckWidgetKeysOnSave.
		$widgetKeysBefore = eslWidgetKeysBySite($siteList, $module_id);

		foreach($aTabs as $aTab){
			foreach(($aTab["OPTIONS"] ?? array()) as $arOption){
				if(!is_array($arOption) || isset($arOption["note"])){
					continue;
				}
				$optionValue = $request->getPost($arOption[0]);
				// Габарит 0 означает "не задано" - храним пустым, чтобы поле не показывало
				// ноль, будто это настоящий размер.
				if (in_array($arOption[0], array('width_default', 'height_default', 'length_default'), true)
					&& is_string($optionValue) && preg_match('/^\s*0*\s*$/', $optionValue)) {
					$optionValue = '';
				}
				Option::set($module_id, $arOption[0], is_array($optionValue) ? implode(",", $optionValue) : (string)$optionValue);
			}
		}

		// Момент включения автовыгрузки: агент подбирает пропущенные событием заказы только
		// изменившие статус после него - иначе включение выгрузило бы разом старые заказы.
		if (!$autoExportWasEnabled && AutoExportHandler::isEnabled()) {
			Option::set($module_id, AutoExportHandler::OPTION_ENABLED_AT, (string)time());
		}

		// Поля ниже - 'note'-блоки или "сырые" JSON-строки, общий цикл выше их не видит,
		// поэтому сохраняются отдельно.
		$postedJson = function ($name) use ($request) {
			$posted = $request->getPost($name);
			$decoded = ($posted !== null && $posted !== '') ? json_decode($posted, true) : array();
			return is_array($decoded) ? $decoded : array();
		};

		// Приоритет источников габаритов (eslDimensionPriorityField).
		$dimensionRawConfig = array();
		foreach (Dimensions::AXES as $axis) {
			$dimensionRawConfig[$axis] = $postedJson('dimension_priority_' . $axis);
		}
		Dimensions::saveConfig($dimensionRawConfig);

		// Города отправки (eslSenderCitiesField).
		SenderCities::saveList($postedJson('sender_cities'));

		// Зоны складов для "Наличия на складах" (eslStockStoresField).
		StoreStock::saveStoreLocations($postedJson(StoreStock::OPTION_STORE_LOCATIONS));

		// Ключи виджета для доп. сайтов (мультисайтовость, см. eslWidgetKeySitesField):
		// несколько полей ссылаются на одну опцию 'widget_key', различаясь только SITE_ID.
		// Пустое значение - не "пустой ключ", а "override для сайта не нужен" (см.
		// getRealValue), поэтому строку удаляем.
		if (count($siteList) > 1) {
			$postedSiteKeys = $request->getPost('widget_key_site');
			foreach ($siteList as $siteId => $siteLabel) {
				$siteKeyValue = is_array($postedSiteKeys) && isset($postedSiteKeys[$siteId])
					? trim((string)$postedSiteKeys[$siteId])
					: '';
				if ($siteKeyValue !== '') {
					Option::set($module_id, 'widget_key', $siteKeyValue, $siteId);
				} else {
					Option::delete($module_id, array('name' => 'widget_key', 'site_id' => $siteId));
				}
			}
		}

		eslCheckWidgetKeysOnSave($widgetKeysBefore, eslWidgetKeysBySite($siteList, $module_id), $siteList);

		LocalRedirect($APPLICATION->GetCurPage()."?mid=".urlencode($module_id)."&lang=".urlencode(LANG)."&".$tabControl->ActiveTabParam()."&esl_saved=Y");
	}

	if ($request->get('esl_saved') === 'Y') {
		CAdminMessage::ShowNote(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_SAVED"));
		eslShowWidgetKeyCheck();
		// Убираем флаг из адреса, чтобы сообщение не появлялось снова при обновлении страницы.
		?><script>if (window.history && history.replaceState) { history.replaceState(null, '', location.href.replace(/([?&])esl_saved=Y(&|$)/, function (m, p1, p2) { return p2 ? p1 : ''; })); }</script><?
	}
	?>
	<form action="<? echo(htmlspecialcharsbx($APPLICATION->GetCurPage())); ?>?mid=<? echo($module_id); ?>&lang=<? echo(htmlspecialcharsbx(LANG)); ?>" method="post">
		<?
		// Begin/End внутри формы: End() выводит скрытое поле tabControl_active_tab,
		// без него в POST не приходит текущая вкладка.
		$tabControl->Begin();
		foreach($aTabs as $aTab){
			if($aTab["DIV"] == 'edit') {

				$tabControl->BeginNextTab();
				__AdmSettingsDrawList($module_id, $aTab["OPTIONS"]);
			}
            if ($aTab['DIV'] === 'faq') {
                $tabControl->BeginNextTab(['showTitle' => false]);
                ?>
                <tr>
                    <td class="esl-guide-cell" colspan="2">
                        <div class="esl-install-guide">
                            <section class="esl-guide-card" aria-labelledby="esl-guide-install">
                                <header class="esl-guide-card__header">
                                    <h2 id="esl-guide-install"><?= htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_INSTALL_TITLE')) ?></h2>
                                    <button type="button" class="esl-toolbar-btn" onclick="tabControl.SelectTab('edit')">
                                        <?= htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_INSTALL_OPEN')) ?>
                                    </button>
                                </header>
                                <p class="esl-guide-path"><?= htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_INSTALL_PATH')) ?></p>
                                <ol class="esl-guide-steps">
                                    <?php foreach (Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_INSTALL_STEPS') as $step): ?>
                                        <li><?= htmlspecialcharsbx($step) ?></li>
                                    <?php endforeach; ?>
                                </ol>
                            </section>

                            <section class="esl-guide-card" aria-labelledby="esl-guide-delivery">
                                <header class="esl-guide-card__header">
                                    <h2 id="esl-guide-delivery"><?= htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SETTING_TITLE')) ?></h2>
                                    <a class="esl-toolbar-btn" href="/bitrix/admin/sale_delivery_service_list.php?lang=<?= urlencode(LANGUAGE_ID) ?>">
                                        <?= htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SETTING_OPEN')) ?>
                                    </a>
                                </header>
                                <p class="esl-guide-path"><?= htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SETTING_PATH')) ?></p>
                                <ol class="esl-guide-steps">
                                    <?php foreach (Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SETTING_STEPS') as $step): ?>
                                        <li><?= htmlspecialcharsbx($step) ?></li>
                                    <?php endforeach; ?>
                                </ol>
                                <div class="esl-guide-note">
                                    <span><?= htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_SETTING_PVZ')) ?></span>
                                    <code>#ESHOPLOGISTIC_PVZ#</code>
                                </div>
                            </section>

                            <div class="esl-guide-reference">
                                <section class="esl-guide-card">
                                    <h2><?= htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_MOMENTS_CACHE_TITLE')) ?></h2>
                                    <p><?= htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_MOMENTS_CACHE_DESC')) ?></p>
                                </section>
                                <section class="esl-guide-card">
                                    <h2><?= htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_MOMENTS_WIDGET_TITLE')) ?></h2>
                                    <p><?= htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_MOMENTS_WIDGET_DESC')) ?></p>
                                </section>
                            </div>
                        </div>
                    </td>
                </tr>
                <?php
            }
            if($aTab["DIV"] == 'unloading'){
				$tabControl->BeginNextTab();

                __AdmSettingsDrawList($module_id, $aTab["OPTIONS"]);
				?>
                <tr class="esl-section_drag">
                    <td colspan="2">
                        <div class="esl-status-layout">
                            <div class="esl-status-targets">
                                <h3><?= htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_STATUS_CARRIER_LIST')) ?></h3>
                                <div class="esl-status-grid">
                                    <?php foreach ($status_translate as $key => $name): ?>
                                        <div class="esl-status-target">
                                            <div class="esl-status_api"><?= htmlspecialcharsbx((string)$name) ?></div>
                                            <ul class="js-inner-connected sortable" name="<?= htmlspecialcharsbx((string)$key) ?>"
                                                data-empty-text="<?= htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_STATUS_DROP_HERE')) ?>"
                                                aria-label="<?= htmlspecialcharsbx((string)$name) ?>">
                                                <?php foreach (($status_form[$key] ?? []) as $item): ?>
                                                    <li name="<?= htmlspecialcharsbx((string)$item['name']) ?>"
                                                        data-desc="<?= htmlspecialcharsbx((string)$item['desc']) ?>" class="esl-status__wp">
                                                        <span draggable="true"><?= htmlspecialcharsbx((string)$item['desc']) ?></span>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div class="esl-status-source">
                                <h3><?= htmlspecialcharsbx(Loc::getMessage('ESHOP_LOGISTIC_OPTIONS_STATUS_BITRIX_LIST')) ?></h3>
                                <ul class="js-connected sortable-copy">
                                    <?php foreach ($statusBx as $key => $value): ?>
                                        <li name="<?= htmlspecialcharsbx((string)$key) ?>"
                                            data-desc="<?= htmlspecialcharsbx((string)$value) ?>" class="esl-status__wp">
                                            <span draggable="true"><?= htmlspecialcharsbx((string)$value) ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        </div>
                    </td>
                </tr>
				<?
            }
		}

		$tabControl->Buttons();
		?>

		<input type="submit" name="apply" value="<? echo(Loc::GetMessage("ESHOP_LOGISTIC_OPTIONS_INPUT_APPLY")); ?>" class="adm-btn-save esl-settings-save" />
		<?
		echo(bitrix_sessid_post());

		$tabControl->End();
		?>
	</form>
	<script>
		// Пустое поле = стандартный текст ошибки (см. Event\ComponentOrder) - показываем его подсказкой.
		BX.ready(function () {
			var placeholders = <?= \Bitrix\Main\Web\Json::encode(array(
				'chose_frame' => Loc::getMessage('ESHOP_LOGISTIC_CHOSE_FRAME_EMPTY'),
				'terminal_pvz' => Loc::getMessage('ESHOP_LOGISTIC_TERMINAL_PVZ_FIELD_EMPTY'),
			)) ?>;
			Object.keys(placeholders).forEach(function (name) {
				var input = document.querySelector('input[name="' + name + '"]');
				if (input) {
					input.placeholder = placeholders[name];
				}
			});
		});
	</script>
<?endif;?>
<script>
    function eslogClearCach(button)
    {
        button.disabled = true;
        var request = BX.ajax.runAction('eshoplogistic:delivery.api.AjaxHandler.clearCache', {
            data: {}
        });

        request.then(function(response){
            button.disabled = false;
            BX.UI.Notification.Center.notify({
                content: response.data
            });
        }, function(response){
            button.disabled = false;
            // BX.ajax.runAction реджектит промис при success:false (например когда
            // clearCacheAction() отказал из-за !$USER->IsAdmin() - эта ajax-точка публична,
            // её дергает и виджет на витрине, поэтому проверка прав в контроллере namеренно
            // строгая). Раньше здесь не было reject-хендлера вообще - при отказе кнопка
            // молча ничего не показывала, и было не отличить "кэш очищен" от "запрос не прошёл".
            var message = (response && response.errors && response.errors[0] && response.errors[0].message)
                ? response.errors[0].message
                : '<?= CUtil::JSEscape(Loc::getMessage("ESHOP_LOGISTIC_OPTIONS_CACHE_CLEAR_ERROR")) ?>';
            BX.UI.Notification.Center.notify({
                content: message
            });
        });
    }

</script>
