<?
$MESS["ESHOP_LOGISTIC_SETTINGS_DIM_UNIT_MM"] = "мм";
$MESS["ESHOP_LOGISTIC_SETTINGS_DIM_UNIT_CM"] = "см";
$MESS["ESHOP_LOGISTIC_SETTINGS_DIM_SOURCE_STANDARD"] = "станд. поле";
$MESS["ESHOP_LOGISTIC_SETTINGS_DIM_SOURCE_PROPERTY"] = "свойство";
$MESS["ESHOP_LOGISTIC_SETTINGS_DIM_EMPTY_LIST"] = "Список пуст - используется стандартное поле";
$MESS["ESHOP_LOGISTIC_SETTINGS_DIM_REMOVE_TITLE"] = "Убрать";
$MESS["ESHOP_LOGISTIC_SETTINGS_SENDER_CITIES_EMPTY"] = "Список пуст - все профили считаются от города из личного кабинета eShopLogistic";
$MESS["ESHOP_LOGISTIC_SETTINGS_SENDER_CITIES_NOT_FOUND"] = "Город не найден";
$MESS["ESHOP_LOGISTIC_SETTINGS_SENDER_CITIES_SEARCHING"] = "Поиск...";
$MESS["ESHOP_LOGISTIC_SETTINGS_SENDER_CITIES_ERROR"] = "Не удалось выполнить поиск";

$MESS['ESHOP_LOGISTIC_SETTINGS_FREIGHT_QUERY'] = 'Название груза';
$MESS['ESHOP_LOGISTIC_SETTINGS_FREIGHT_EMPTY'] = 'Подходящие варианты не найдены';
$MESS['ESHOP_LOGISTIC_SETTINGS_FREIGHT_ERROR'] = 'Не удалось получить список грузов';

$MESS['ESHOP_LOGISTIC_SETTINGS_STATUS_REMOVE'] = 'Удалить соответствие';
$MESS['ESHOP_LOGISTIC_SETTINGS_DIM_UNIT_LABEL'] = 'Единица измерения';
$MESS['ESHOP_LOGISTIC_SETTINGS_ADDR_EMPTY'] = 'Поля не выбраны - город берётся из стандартного поля «Местоположение»';
$MESS['ESHOP_LOGISTIC_SETTINGS_ADDR_ADD'] = '+ Добавить поле...';
$MESS['ESHOP_LOGISTIC_SETTINGS_ADDR_UP'] = 'Выше по приоритету';
$MESS['ESHOP_LOGISTIC_SETTINGS_ADDR_DOWN'] = 'Ниже по приоритету';

// Проверка полей страницы настроек (eslSettingsValidate в settings.js)
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_TITLE'] = 'Настройки не сохранены - проверьте поля:';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_SPACES'] = 'уберите пробелы и переносы строк - в ключе их не бывает';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_WEIGHT_DEFAULT'] = 'целое число не меньше 1 - дробная часть при расчёте отбрасывается';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_DIMENSION_DEFAULT'] = 'целое неотрицательное число';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_PHONE'] = 'телефон должен содержать от 10 до 15 цифр (допустимы +, пробелы, скобки и дефис)';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_EMAIL'] = 'неверный формат e-mail';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_INN'] = 'ИНН - 10 цифр (организация) или 12 цифр (ИП, физлицо)';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_KPP'] = 'КПП - 9 символов';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_UNP'] = 'УНП - 9 цифр';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_BIN'] = 'БИН - 12 цифр';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_PASSPORT_SERIES'] = 'серия паспорта РФ - 4 цифры';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_PASSPORT_NUMBER'] = 'номер паспорта РФ - 6 цифр';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_DATE'] = 'неверная дата';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_DATE_FUTURE'] = 'дата не может быть в будущем';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_TIME_RANGE'] = 'время окончания должно быть позже времени начала';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_DIMENSIONS'] = 'габариты в формате Д*Ш*В, сантиметры, например 30*20*10';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_WEIGHT'] = 'вес - положительное число';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_API_KEY_REQUIRED'] = 'укажите ключ - без него модуль не рассчитывает доставку и не выгружает заказы';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_WIDGET_KEY_REQUIRED'] = 'укажите ключ - при включённом виджете без ключа виджет на оформлении заказа не выводится';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_PAYMENT_DUPLICATE'] = '#SYSTEMS# уже выбрано в группе «#GROUP#» - при расчёте учитывается только она, здесь выбор не действует';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_PAYMENT_DUPLICATE_ALL'] = 'все выбранные здесь платёжные системы уже выбраны в группе «#GROUP#» - при расчёте учитывается только она, здесь выбор не действует';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_PAYMENT_MORE'] = ' и ещё #COUNT#';
$MESS['ESHOP_LOGISTIC_SETTINGS_VALIDATE_STATUS_NOT_TRACKED'] = 'этого статуса нет в списке «Статусы заказов для работы агента» - после выгрузки агент перестанет обновлять статус заказа';
$MESS["ESHOP_LOGISTIC_SETTINGS_STOCK_STORE"] = "Склад";
$MESS["ESHOP_LOGISTIC_SETTINGS_STOCK_ZONES"] = "Обслуживает покупателей из";
$MESS["ESHOP_LOGISTIC_SETTINGS_STOCK_ZONES_EMPTY"] = "Не участвует";
$MESS["ESHOP_LOGISTIC_SETTINGS_STOCK_ZONE_PLACEHOLDER"] = "Добавить город или регион";
$MESS["ESHOP_LOGISTIC_SETTINGS_STOCK_ZONE_SEARCHING"] = "Поиск...";
$MESS["ESHOP_LOGISTIC_SETTINGS_STOCK_ZONE_NOT_FOUND"] = "Ничего не найдено";
$MESS["ESHOP_LOGISTIC_SETTINGS_STOCK_ZONE_ERROR"] = "Не удалось выполнить поиск";
$MESS["ESHOP_LOGISTIC_SETTINGS_STOCK_NOT_LINKED"] = "Проверка наличия включена, но ни у одного склада не выбраны города покупателей - фильтр не работает.";
$MESS["ESHOP_LOGISTIC_SETTINGS_DIM_DEFAULT_EMPTY"] = "не задано";
