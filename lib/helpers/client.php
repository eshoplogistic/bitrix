<?php

namespace Eshoplogistic\Delivery\Helpers;

use \Bitrix\Main\Config\Option,
    \Bitrix\Main\Web\HttpClient,
    \Eshoplogistic\Delivery\Config,
    \Eshoplogistic\Delivery\Logger\Logger;

/** eShopLogistic
 * Class Client
 * @package Eshoplogistic\Delivery\Helpers
 * @author negen
 */

class Client
{
    private $httpClient;
    private $url;
    private $apiKey;
    private $log;
    private $partnerKey = Config::PARTNER_KEY;

    /** Сколько запросов подряд (кроме заказов у ТК) не дождались ответа по таймауту,
     * без единого ответа между ними. Живёт в пределах одного PHP-процесса (хит, обновление
     * чекаута, запуск агента). См. request().
     */
    private static $timeoutStreak = 0;
    /** null - в этом процессе ещё не проверяли; true - запасной curl после таймаута
     * HttpClient получил ответ (на хостинге плохо работает именно HttpClient, curl нужен
     * всегда); false - не получил (не отвечает сам API/ТК, повторять запрос бессмысленно).
     */
    private static $curlHelpsAfterTimeout = null;
    private static $unavailableLogged = false;
    /** После стольких таймаутов подряд API считается недоступным до конца процесса */
    const UNAVAILABLE_AFTER_TIMEOUTS = 3;

    function __construct($apiObject)
    {

        $this->httpClient = new HttpClient();
        // setTimeout() задаёт только TCP-коннект (Bitrix\Main\Web\HttpClient::$socketTimeout).
        // Чтение самого ответа (streamTimeout) без явной настройки живёт по умолчанию 60 секунд
        // (HttpClient::DEFAULT_STREAM_TIMEOUT) - если api.esplc.ru принял соединение, но медленно
        // отдаёт/подвешивает ответ, calculate() у профиля доставки может блокировать рендер
        // чекаута (или само оформление заказа) почти на минуту, прежде чем сработает fallback
        // на raw curl ниже. Ограничиваем и чтение ответа тем же бюджетом, что и коннект.
        $this->httpClient->setTimeout(5);
        $this->httpClient->setStreamTimeout(5);
        // Адрес API - из Config::API_UNLOADIG (как у прокси виджета корзины), а не строкой:
        // QA-скилл на время теста подменяет константу адресом локального мок-сервера.
        $this->url = Config::API_UNLOADIG . $apiObject;
        $this->apiKey = Option::get(Config::MODULE_ID, 'api_key');

        $this->log = Option::get(Config::MODULE_ID, 'api_log');
    }

    /** Http - eSputnik
     *
     * @param string $httpMethod
     * @param array $apiParams
     *
     * @return array
     */

    public function request($httpMethod, $apiParams = array())
    {
        global $APPLICATION;
        $apiParams['key'] = $this->apiKey;
        $apiParams['partner_key'] = $this->partnerKey;

        if (strtolower(SITE_CHARSET) != 'utf-8') {
            $apiParams = $APPLICATION->ConvertCharsetArray($apiParams, SITE_CHARSET, 'utf-8');
        }

        // Заказы у ТК (delivery/order: create/get/print/delete) - как раньше, без пропусков:
        // здесь надёжность важнее скорости страницы. Ниже - только справочные запросы.
        $isOrderRequest = self::isOrderEndpoint($this->url);

        // Проверка - до записи запроса в журнал: пропущенный запрос в сеть не уходит.
        // API не ответил несколько раз подряд - до конца процесса считаем его недоступным:
        // при SHOW_NOT_CALCULATED_DELIVERIES чекаут считает все службы по очереди, и каждая
        // ждала бы свой таймаут (24 службы - минуты белого экрана, а итог всё равно "не
        // рассчитано"). Одна-две медленные ТК сюда не приводят: любой ответ обнуляет счётчик.
        if (!$isOrderRequest && self::$timeoutStreak >= self::UNAVAILABLE_AFTER_TIMEOUTS) {
            if (!self::$unavailableLogged) {
                self::$unavailableLogged = true;
                Logger::error('API_UNAVAILABLE', $this->url . '<br>' . Logger::msg('API_UNAVAILABLE', ['#COUNT#' => self::$timeoutStreak]));
            }
            return null;
        }

        // Пишем сам запрос ОТДЕЛЬНОЙ записью ДО обращения к api.esplc.ru - то есть до
        // сетевого таймаута/обрыва/любой другой причины, по которой строка с ответом
        // может не записаться целиком или вообще потеряться (на проде наблюдали случаи,
        // когда DESCRIPTION обрывался сразу после URL - причину со стороны кода не
        // подтвердили, но именно запрос - то, что нужнее всего для диагностики: что
        // реально ушло в API, - не должен зависеть от судьбы записи с ответом).
        $this->eslWriteRequestLog($apiParams);

        // Создание заказа у ТК (delivery/order, action=create) синхронно ждёт ответа
        // перевозчика и может занимать больше 5 секунд - даём ему 30 (WP 3.2.14).
        $timeout = self::isOrderCreate($this->url, $apiParams) ? 30 : 5;
        $this->httpClient->setStreamTimeout($timeout);

        $startedAt = microtime(true);
        $querySuccess = $this->httpClient->query($httpMethod, $this->url, $apiParams);
        $httpResult = $this->httpClient->getResult();
        // Тип сетевой ошибки HttpClient в разных версиях ядра сообщает по-разному, поэтому
        // смотрим на время: упал, проработав почти весь таймаут, - ответа не дождались
        // (не подключились или ТК не ответила). Быстрый сбой (отказ соединения, DNS, SSL) -
        // не таймаут.
        $httpClientTimedOut = !$querySuccess && (microtime(true) - $startedAt) >= $timeout - 0.5;
        $timedOut = $httpClientTimedOut;

        if (!$querySuccess) {
            // Повторяем запрос только при настоящем сетевом сбое (query() вернул false).
            // Раньше проверялось !$httpResult, из-за чего валидный, но пустой/"0" ответ
            // сервера трактовался как ошибка и запрос (в т.ч. создание отправления у ТК) дублировался.
            // После таймаута справочного запроса повтор через curl ждал бы ещё столько же,
            // поэтому его делаем, только если в этом процессе он после таймаута помогал
            // (или ещё не проверяли - первый таймаут).
            if ($isOrderRequest || !$httpClientTimedOut || self::$curlHelpsAfterTimeout !== false) {
                $curlStartedAt = microtime(true);
                $httpResult = $this->alternativeCurlPost($this->url, $apiParams, $timeout);
                if ($httpResult === false && (microtime(true) - $curlStartedAt) >= $timeout - 0.5) {
                    $timedOut = true;   // HttpClient упал быстро, а curl не дождался ответа
                }
                if (!$isOrderRequest && $httpClientTimedOut && self::$curlHelpsAfterTimeout === null) {
                    self::$curlHelpsAfterTimeout = ($httpResult !== false && $httpResult !== '');
                }
            } else {
                $httpResult = false;
            }
        }

        if (!$isOrderRequest) {
            if ($querySuccess || ($httpResult !== false && $httpResult !== '' && $httpResult !== null)) {
                self::$timeoutStreak = 0;
            } elseif ($timedOut) {
                self::$timeoutStreak++;
            }
        }

        if($this->log == 'Y')
            $this->eslWriteLog($httpResult, $this->url, $apiParams, $querySuccess);

        // json_decode() валидного, но "falsy" тела ("[]", "false", "0", "") ранее считался
        // ошибкой из-за проверки "if ($result)" - валидный ответ API молча терялся.
        // Ошибкой должен считаться только настоящий сбой разбора JSON.
        json_decode($httpResult);
        if (json_last_error() === JSON_ERROR_NONE)
            return \Bitrix\Main\Web\Json::decode($httpResult);
    }

    private static function isOrderEndpoint(string $url): bool
    {
        return substr($url, -strlen('/delivery/order')) === '/delivery/order';
    }

    private static function isOrderCreate(string $url, array $params): bool
    {
        return ($params['action'] ?? '') === 'create'
            && substr($url, -strlen('/delivery/order')) === '/delivery/order';
    }

    public function alternativeCurlPost($url, $body = null, $timeout = 5)
    {
        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $url);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        // Это уже fallback после сбоя основного клиента - держим его в том же бюджете (5с
        // на весь запрос, CURLOPT_TIMEOUT ограничивает коннект+чтение вместе), а не даём ему
        // отдельные 10 секунд поверх уже потраченных на первую попытку.
        curl_setopt($curl, CURLOPT_TIMEOUT, (int)$timeout);
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($curl, CURLOPT_POST, 1);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        $result = curl_exec($curl);
        curl_close($curl);

        return $result;
    }

    /** Пишет исходящий запрос отдельной, самодостаточной записью - до сетевого вызова
     * (см. вызов из request()). Специально не зависит от ответа сервера: именно это
     * содержимое нужнее всего при разборе "что реально ушло в API" (например, ушёл ли
     * address для Dostavista), и оно не должно теряться вместе с записью про ответ.
     * @param array $params
     */
    private function eslWriteRequestLog(array $params): void
    {
        if (!Logger::isEnabled() || isset($params['target'])) {
            return;
        }

        $sanitizedParams = $params;
        unset($sanitizedParams['key'], $sanitizedParams['partner_key']);

        Logger::log('API_REQUEST', $this->url . '<br>' . Logger::msg('REQUEST') . '<br>' . Logger::pretty($sanitizedParams));
    }

    /** Пишет ответ сервера отдельной записью (см. eslWriteRequestLog() для запроса).
     */
    public function eslWriteLog($log, $url, $params, $querySuccess = true)
    {
        if(isset($params['target']))
            return false;

        if (is_array($log) || is_object($log)) {
            $response = $log;
        } else {
            $decoded = json_decode($log, true);
            $response = $decoded !== null ? $decoded : $log;
        }

        $description = $url . '<br>' . Logger::msg('RESPONSE') . '<br>' . Logger::pretty(self::trimBulkyFields($response));

        if ($querySuccess) {
            Logger::log('API_RESPONSE', $description);
        } else {
            Logger::error('API_ERROR', $description);
        }
    }

    /** Список ПВЗ ("terminals") в ответе delivery/calculation - тот же массив, который
     * CalculateHandler всё равно выбрасывает сразу после получения (unset перед расчётом,
     * см. calculatehandler.php) и не использует для цены/срока. При этом это САМАЯ
     * объёмная часть ответа (десятки точек с полным адресом/телефонами/координатами
     * каждая) - в лог кладём только количество, а не все точки целиком.
     * @param mixed $response
     * @return mixed
     */
    private static function trimBulkyFields($response)
    {
        if (is_array($response) && isset($response['data']['terminals']) && is_array($response['data']['terminals'])) {
            $response['data']['terminals'] = Logger::msg('TERMINALS_HIDDEN', ['#COUNT#' => count($response['data']['terminals'])]);
        }

        return $response;
    }

}