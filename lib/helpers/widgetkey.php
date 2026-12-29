<?php

namespace Eshoplogistic\Delivery\Helpers;

use Bitrix\Main\Config\Option;
use Bitrix\Sale;
use Eshoplogistic\Delivery\Config;

/** Ключ корзинного виджета (widget_key): пустой или отклонённый API.
 *
 * При включённом виджете (frame_lib) без рабочего ключа покупатель видел пункт «Калькулятор
 * доставки eShopLogistic», который вечно грузился и через 30 с показывал «Ошибка при расчёте
 * стоимости доставки». Оформить заказ с ним было нельзя. Поэтому в таком случае профили
 * модуля на чекауте недоступны (isCompatible), остальные доставки сайта остаются.
 *
 * Отклонённый ключ узнаём по ответу widget/client, который виджет запрашивает через прокси
 * модуля (AjaxHandler::widgetDataAction), см. isRejectResponse(). Другие ошибки (город,
 * адрес, недоступность API) ключ не помечают. Такой ответ только запускает проверку сервером
 * (confirmRejected): параметры запроса задаёт посетитель, и без проверки любой мог бы
 * скрыть доставку у всех покупателей запросом без ключа.
 * Отказ хранится в опции widget_key_rejected: {md5(ключ): время последнего отказа}.
 * - Доставка скрыта REJECT_TTL секунд с последнего отказа. Потом пункт снова выводится,
 *   виджет ещё раз проверит ключ (1 запрос widget/client) - так модуль сам заметит, что ключ
 *   снова рабочий (например, после оплаты аккаунта). Удачный ответ снимает отметку сразу.
 * - Новый ключ в настройках - другой md5, отметка к нему не относится.
 * - Админка (перерасчёт доставки в заказе) не проверяется.
 */
class WidgetKey
{
    public const OPTION_REJECTED = 'widget_key_rejected';
    public const REJECT_TTL = 600;
    /** Проверка ключа сервером (confirmRejected) - не чаще раза в столько секунд */
    public const VERIFY_INTERVAL = 60;
    /** Старые отметки (ключ давно сменили) удаляются при следующей записи */
    private const KEEP_TTL = 2592000;

    private static $rejected = null;

    /** Ключ виджета для сайта (с общим ключом модуля по умолчанию)
     * @param string|null $siteId
     * @return string
     */
    public static function getKey($siteId = null): string
    {
        return trim((string)Option::get(Config::MODULE_ID, 'widget_key', '', $siteId ?: false));
    }

    /** Ключ для запроса сервером - в том же виде, что шлёт виджет: "<ключ>:md5(<ключ><хост>)"
     * (SDK виджета: createHash([key, location.host])). Голый ключ API отклоняет (422 errors.key)
     * и для рабочего ключа; с суффиксом неверный ключ получает 403 «Доступ запрещён» (проверено
     * 2026-12-28), поэтому отказом считается isRejectResponse().
     * @param string $key
     * @return string
     */
    public static function signed(string $key): string
    {
        $key = trim($key);
        if ($key === '') {
            return '';
        }
        $host = (string)\Bitrix\Main\Context::getCurrent()->getServer()->getHttpHost();
        if ($host === '') {
            $host = (string)Option::get('main', 'server_name', '');
        }
        return $key . ':' . md5($key . $host);
    }

    /** Ключ из запроса виджета: для widget/calculation он приходит как "<ключ>:<суффикс>"
     * @param mixed $key
     * @return string
     */
    public static function normalize($key): string
    {
        return is_string($key) ? trim(explode(':', $key)[0]) : '';
    }

    /** Ответ API означает «ключ не принят»:
     * - 422 и errors.key («Ключ отсутствует или указан не верно») - ключ без суффикса;
     * - 403 «Доступ запрещён» без данных - так API отвечает виджету, который шлёт ключ
     *   как "<ключ>:<суффикс>" (проверено на сайте 2026-12-24).
     * Другие 403 (например «Агент идентифицирован как бот») ключ не помечают.
     * @param mixed $response ответ ApiQuery
     * @return bool
     */
    public static function isRejectResponse($response): bool
    {
        if (!is_array($response)) {
            return false;
        }
        $status = (int)($response['http_status'] ?? 0);
        if ($status === 422) {
            return self::isKeyErrorResponse($response);
        }
        return $status === 403 && empty($response['data'])
            && mb_stripos((string)($response['http_status_message'] ?? ''), 'Доступ запрещ') !== false;
    }

    /** Проверка ключа сервером после отказа API на запрос виджета. Сервер сам отправляет
     * widget/client только с ключом из настроек (с суффиксом, как виджет - signed(), без
     * параметров посетителя), и отметка ставится, только если API отклонил ключ
     * (isRejectResponse) - такой ответ на настоящий ключ посетитель вызвать не может.
     * Не чаще раза в VERIFY_INTERVAL секунд на ключ и не во время действующей отметки.
     * @param string $key ключ из настроек (или выданный модулем на странице)
     * @param callable $query function(string $key): ответ API widget/client
     * @return bool true - ключ отклонён (отметка действует)
     */
    public static function confirmRejected(string $key, callable $query): bool
    {
        if ($key === '') {
            return false;
        }
        if (self::isBlocked($key)) {
            return true;
        }
        $cache = \Bitrix\Main\Data\Cache::createInstance();
        $cacheId = 'widget_key_verify_' . md5($key);
        if ($cache->initCache(self::VERIFY_INTERVAL, $cacheId, Config::CACHE_DIR)) {
            return false;
        }
        if ($cache->startDataCache(self::VERIFY_INTERVAL, $cacheId, Config::CACHE_DIR)) {
            $cache->endDataCache(time());
        }

        try {
            $response = $query(self::signed($key));
        } catch (\Throwable $e) {
            $response = null;
        }
        if (!self::isRejectResponse($response)) {
            return false;
        }
        self::markRejected($key, 'server');
        return true;
    }

    /** 422 и errors.key - API не знает такой ключ
     * @param mixed $response
     * @return bool
     */
    public static function isKeyErrorResponse($response): bool
    {
        return is_array($response) && (int)($response['http_status'] ?? 0) === 422
            && isset($response['errors']) && is_array($response['errors'])
            && array_key_exists('key', $response['errors']);
    }

    /** Ответ API подтверждает, что ключ рабочий
     * @param mixed $response
     * @return bool
     */
    public static function isAcceptResponse($response): bool
    {
        return is_array($response) && (int)($response['http_status'] ?? 0) === 200 && !empty($response['data']);
    }

    /** Проверка ключа при сохранении настроек: сервер отправляет widget/client с этим ключом.
     * отказ API (isRejectResponse) - ключ отклонён (отметка, как при отказе на оформлении заказа),
     * 200 с данными - принят (отметка снимается). Другой ответ (нет связи, другая ошибка)
     * ключ не помечает.
     * @param string $key сохранённый ключ
     * @param callable $query function(string $key): ответ API widget/client
     * @return string accepted | rejected | unknown | empty
     */
    public static function checkOnSave(string $key, callable $query): string
    {
        $key = trim($key);
        if ($key === '') {
            return 'empty';
        }
        // Пустой или не-JSON ответ (API недоступен): ApiQuery бросает исключение Json::decode -
        // сохранение настроек из-за проверки ключа прерываться не должно.
        try {
            $response = $query(self::signed($key));
        } catch (\Throwable $e) {
            $response = null;
        }
        if (self::isRejectResponse($response)) {
            self::markRejected($key, 'settings');
            return 'rejected';
        }
        if (self::isAcceptResponse($response)) {
            self::markAccepted($key);
            return 'accepted';
        }
        return 'unknown';
    }

    /** Время последнего отказа API по ключу (0 - отказа не было)
     * @param string $key
     * @return int
     */
    public static function rejectedAt(string $key): int
    {
        if ($key === '') {
            return 0;
        }
        $map = self::load();
        return (int)($map[md5($key)] ?? 0);
    }

    /** Доставка модуля сейчас скрыта из-за ключа
     * @param string $key
     * @return bool
     */
    public static function isBlocked(string $key): bool
    {
        if ($key === '') {
            return true;
        }
        $at = self::rejectedAt($key);
        return $at > 0 && time() - $at < self::REJECT_TTL;
    }

    /** Отметить отказ. Запись в БД и журнал - только при переходе «рабочий -> отклонён»
     * (или когда прошлая отметка уже истекла), а не на каждый запрос.
     * @param string $key
     * @param string $source кто определил отказ (server - проверка confirmRejected)
     * @return bool true - отметка записана сейчас
     */
    public static function markRejected(string $key, string $source = 'request'): bool
    {
        if ($key === '' || self::isBlocked($key)) {
            return false;
        }
        $map = self::load();
        $map[md5($key)] = time();
        self::save($map);

        \CEventLog::Add([
            'SEVERITY' => 'WARNING',
            'AUDIT_TYPE_ID' => 'ESHOPLOGISTIC_WIDGET_KEY_REJECTED',
            'MODULE_ID' => Config::MODULE_ID,
            'ITEM_ID' => '***' . mb_substr($key, -4),
            'DESCRIPTION' => 'widget/client: key rejected by API, eShopLogistic delivery is hidden at checkout for '
                . self::REJECT_TTL . ' s (checked by ' . (in_array($source, ['server', 'settings'], true) ? $source : 'request') . ')',
        ]);
        return true;
    }

    /** Снять отметку (API принял ключ)
     * @param string $key
     */
    public static function markAccepted(string $key): void
    {
        $map = self::load();
        if ($key === '' || !isset($map[md5($key)])) {
            return;
        }
        unset($map[md5($key)]);
        self::save($map);
    }

    /** isCompatible() профиля доставки: при включённом виджете нужен рабочий ключ сайта заказа
     * @param Sale\Shipment $shipment
     * @return bool
     */
    public static function isShipmentAvailable(Sale\Shipment $shipment): bool
    {
        if (!Option::get(Config::MODULE_ID, 'frame_lib') || (defined('ADMIN_SECTION') && ADMIN_SECTION === true)) {
            return true;
        }
        $collection = $shipment->getCollection();
        $order = $collection ? $collection->getOrder() : null;
        if ($order && !$order->isNew()) {
            return true;
        }
        $siteId = $order ? $order->getSiteId() : null;

        return !self::isBlocked(self::getKey($siteId));
    }

    private static function load(): array
    {
        if (self::$rejected === null) {
            $map = json_decode((string)Option::get(Config::MODULE_ID, self::OPTION_REJECTED, ''), true);
            self::$rejected = is_array($map) ? $map : [];
        }
        return self::$rejected;
    }

    private static function save(array $map): void
    {
        $now = time();
        $map = array_filter($map, function ($at) use ($now) {
            return is_numeric($at) && $now - (int)$at < self::KEEP_TTL;
        });
        self::$rejected = $map;
        if ($map) {
            Option::set(Config::MODULE_ID, self::OPTION_REJECTED, json_encode($map));
        } else {
            Option::delete(Config::MODULE_ID, ['name' => self::OPTION_REJECTED]);
        }
    }
}
