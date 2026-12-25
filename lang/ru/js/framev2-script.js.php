<?
$MESS["ESHOP_LOGISTIC_FRAME_PVZ"] = "ПВЗ";
$MESS["ESHOP_LOGISTIC_FRAME_SELECT"] = "Закрыть";
$MESS["ESHOP_LOGISTIC_FRAME_POPUP_TITLE"] = "Способ доставки";
$MESS["ESHOP_LOGISTIC_FRAME_ERROR_PVZ"] = "Необходимо выбрать пункт самовывоза";
$MESS["ESHOP_LOGISTIC_WIDGET_CALC_ERROR"] = "Ошибка при расчёте стоимости доставки. Пожалуйста, попробуйте изменить адрес.";

$MESS["ESHOP_LOGISTIC_TERMINAL_DESC_1"] = "Всего доступно";
$MESS["ESHOP_LOGISTIC_TERMINAL_DESC_2"] = "служба доставки.";
$MESS["ESHOP_LOGISTIC_TERMINAL_DESC_3"] = "служб доставки.";
$MESS["ESHOP_LOGISTIC_TERMINAL_DESC_5"] = "службы доставки.";
$MESS["ESHOP_LOGISTIC_FRAME_SENDER_CITY"] = "Город отправки";
$MESS["ESHOP_LOGISTIC_TOTAL_DELIVERY_NOT_SELECTED"] = "не выбрана";

// Диагностика в консоли браузера (console.warn/console.error с префиксом «ESL:») - для разработчика сайта
$MESS["ESHOP_LOGISTIC_DIAG_MISSING_CITY"] = "калькулятор не запущен: на странице нет скрытого поля #widgetCityEsl с городом покупателя. Модуль выводит его в описании пункта «Калькулятор доставки eShopLogistic» (DESCRIPTION службы доставки): шаблон оформления заказа должен выводить описание службы. Если поле есть, но пусто - город не определён по полям из настройки модуля «Поле для адреса доставки».";
$MESS["ESHOP_LOGISTIC_DIAG_MISSING_PAYMENT"] = "калькулятор не запущен: не найдена выбранная оплата input[name=PAY_SYSTEM_ID]:checked. Шаблон оформления заказа должен выводить способы оплаты радиокнопками с name=\"PAY_SYSTEM_ID\", одна из них должна быть выбрана.";
$MESS["ESHOP_LOGISTIC_DIAG_MISSING_FRAME"] = "калькулятор не запущен: на странице нет блока виджета #eShopLogisticWidgetCart или скрытых полей #widgetOffersEsl / #widgetPaymentEsl. Модуль выводит их при первой (не AJAX) загрузке страницы оформления в событии компонента sale.order.ajax: проверьте, что используется sale.order.ajax и что шаблон или композитный кеш не вырезает этот вывод.";
$MESS["ESHOP_LOGISTIC_DIAG_BAD_JSON"] = "в скрытом поле ##ID# не JSON - значение изменено или обрезано шаблоном:";
$MESS["ESHOP_LOGISTIC_DIAG_NO_METHOD"] = "в ответе виджета для службы #SERVICE# нет данных доставки «#MODE#» (цена и срок), выбор не сохранён. Данные службы:";
$MESS["ESHOP_LOGISTIC_DIAG_ADDRESS_FIELD"] = "поле заказа ORDER_PROP_#ID# из настройки модуля «Поле для адреса доставки» не найдено на странице: шаблон его не выводит или свойство не относится к выбранному типу плательщика. Адрес ПВЗ в него не записывается, смена адреса не пересчитывает доставку.";
$MESS["ESHOP_LOGISTIC_DIAG_KEY_DOMAIN"] = "API eShopLogistic отклонил ключ виджета для домена #HOST# (в окне виджета «Доступ запрещён»). Проверьте в личном кабинете eShopLogistic, что домен #HOST# разрешён для этого ключа виджета, или укажите в настройках модуля ключ, выданный для этого домена. Ключ берётся из настройки модуля «Ключ виджета» (для нескольких сайтов - из ключа нужного сайта).";
$MESS["ESHOP_LOGISTIC_DIAG_KEY_INVALID"] = "API eShopLogistic не принял ключ виджета, домен #HOST# (в окне виджета: «#MESSAGE#»). Проверьте настройку модуля «Ключ виджета»: ключ скопирован из личного кабинета eShopLogistic целиком, без пробелов.";
$MESS["ESHOP_LOGISTIC_DIAG_WIDGET_ERROR"] = "виджет eShopLogistic показал ошибку: «#MESSAGE#».";
$MESS["ESHOP_LOGISTIC_DIAG_TIMEOUT_NO_SERVICES"] = "за 30 с калькулятор не загрузил службы. Последняя ошибка виджета: #MESSAGE#.";
$MESS["ESHOP_LOGISTIC_DIAG_TIMEOUT_NO_CONTAINER"] = "за 30 с калькулятор не загрузил службы: блока виджета #eShopLogisticWidgetCart нет на странице.";
$MESS["ESHOP_LOGISTIC_DIAG_TIMEOUT_NO_APP"] = "за 30 с калькулятор не загрузил службы: скрипт виджета https://api.esplc.ru/widgets/cart/app.js не запустился (событие onLoadApp не пришло). Проверьте, что скрипт не блокируется (Content-Security-Policy, блокировщик рекламы) и загружается без ошибок.";
$MESS["ESHOP_LOGISTIC_DIAG_TIMEOUT_NO_REQUESTS"] = "за 30 с калькулятор не загрузил службы: виджет запустился, но не обратился к модулю (widgetData). Обычно это значит, что калькулятор не получил город, товары или оплату - смотрите сообщения «ESL:» выше.";
$MESS["ESHOP_LOGISTIC_DIAG_INVALID_CITY_CODE"] = "виджет не принял код города покупателя (ФИАС). Город, оплата и товары, переданные виджету:";
$MESS["ESHOP_LOGISTIC_DIAG_INVALID_CITY_NAME"] = "виджет не принял название города покупателя. Город, оплата и товары, переданные виджету:";
$MESS["ESHOP_LOGISTIC_DIAG_INVALID_SERVICES"] = "виджет не принял список служб для города покупателя (в данных города нет services). Город, оплата и товары, переданные виджету:";
$MESS["ESHOP_LOGISTIC_DIAG_INVALID_PAYMENT"] = "виджет не получил способ оплаты. Проверьте настройку модуля «Способы оплаты». Город, оплата и товары, переданные виджету:";
$MESS["ESHOP_LOGISTIC_DIAG_INVALID_OFFERS"] = "виджет не получил товары корзины (#widgetOffersEsl). Город, оплата и товары, переданные виджету:";
$MESS["ESHOP_LOGISTIC_DIAG_NOT_AVAILABLE"] = "ни одна служба не доступна для этого города и корзины. Ответ виджета:";
