<?php

namespace Eshoplogistic\Delivery\Agent;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Event;
use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\DateTime;
use Bitrix\Sale;
use Bitrix\Sale\Delivery\Services\Manager;
use Bitrix\Sale\Internals\OrderTable;
use Eshoplogistic\Delivery\Config;
use Eshoplogistic\Delivery\Event\Unloading;
use Eshoplogistic\Delivery\Helpers\ExportDataBuilder;
use Eshoplogistic\Delivery\Helpers\ExportValidator;
use Eshoplogistic\Delivery\Helpers\ShippingHelper;
use Eshoplogistic\Delivery\Internals\AutoExportTable;
use Eshoplogistic\Delivery\Logger\Logger;

Loc::loadMessages(__FILE__);

/** Автовыгрузка заказов в ТК (настройки модуля, вкладка "Выгрузка", "Автовыгрузка заказов").
 *
 * - onOrderSaved() (sale:OnSaleOrderSaved) только ставит заказ в очередь
 *   (Internals\AutoExportTable), когда он перешёл в статус из настроек или оплачен. В API
 *   оттуда не обращаемся: выгрузка ждёт ответа ТК до 30 с плюс опрос статуса, а сохранение
 *   заказа (оформление покупателем, правка менеджером) ждать этого не должно.
 * - run() - агент: раз в INTERVAL секунд выгружает заказы из очереди через тот же
 *   Unloading::params_delivery_init(), что и форма, с данными по умолчанию
 *   (Helpers\ExportDataBuilder) после той же проверки полей (Helpers\ExportValidator).
 *   Ещё он подбирает заказы в нужных статусах, которые событие пропустило (импорт,
 *   прямая запись в БД), - только изменившие статус после включения автовыгрузки, чтобы
 *   включение настройки не выгрузило разом старые заказы.
 *
 * Часть ТК (СДЭК) принимает заказ сразу ("accepted"), а проверяет позже и может отклонить
 * его через несколько минут. Такой заказ получает состояние "checking": run() спрашивает
 * статус у ТК через CHECK_DELAYS и по ответу ставит done или error (см. check()).
 *
 * Повтор без менеджера - только если заказ был занят другой выгрузкой. Нет ответа API или
 * запуск оборвался посреди запроса - заказ у ТК мог создаться, повтор создал бы дубль:
 * такой заказ получает ошибку "проверьте личный кабинет ТК".
 */
class AutoExportHandler
{
    const AGENT_NAME = "Eshoplogistic\\Delivery\\Agent\\AutoExportHandler::run();";
    const INTERVAL = 300;

    const OPTION_ENABLED = 'auto-export-enabled';
    const OPTION_ENABLED_AT = 'auto-export-enabled-at';
    const OPTION_STATUSES = 'auto-export-statuses';
    const OPTION_CARRIERS = 'auto-export-carriers';
    const OPTION_ONLY_PAID = 'auto-export-only-paid';
    const OPTION_ERROR_STATUS = 'auto-export-error-status';
    /** Задержка перед выгрузкой, минут после перехода в статус (0 - сразу): менеджер успевает
     * вернуть статус, выгрузить вручную или поправить заказ - агент проверяет всё заново. */
    const OPTION_DELAY = 'auto-export-delay';
    const DELAY_VALUES = array(0, 5, 10, 15, 30, 60, 120);

    /** Сколько дней назад искать заказы, пропущенные событием */
    const SWEEP_DAYS = 3;
    const SWEEP_LIMIT = 200;
    /** Заказ занят другой выгрузкой: повтор через LOCK_RETRY_DELAY секунд, не больше раз */
    const LOCK_RETRY_DELAY = 300;
    const MAX_LOCK_RETRIES = 3;
    /** Через сколько секунд "processing" считается оборвавшимся запуском */
    const PROCESSING_TIMEOUT = 600;
    /** Сколько дней журнал хранит выгруженные и пропущенные заказы (ошибки - пока их не
     * разберут). Обход (sweep) смотрит только SWEEP_DAYS назад, так что удаление старых
     * строк не поставит заказ в очередь заново. */
    const RETENTION_DAYS = 90;
    /** Проверка подтверждения ТК после выгрузки: через сколько секунд после выгрузки (первая)
     * и после предыдущей проверки (следующие). Итого 10, 30 и 70 минут. */
    const CHECK_DELAYS = array(600, 1200, 2400);
    /** Статус API "заказ принят, ТК его ещё не проверила" */
    const STATUS_ACCEPTED = 'accepted';

    /** Идёт обработка агентом: сохранения заказа изнутри (статус после выгрузки или при
     * ошибке) не должны снова ставить заказ в очередь.
     * @var bool
     */
    private static $running = false;
    /** @var int|null время (timestamp), на которое агент уже передвинут в этом запуске */
    private static $agentKickedAt = null;

    public static function isEnabled()
    {
        return Option::get(Config::MODULE_ID, self::OPTION_ENABLED) === 'Y';
    }

    /** @return string[] статусы заказа, при переходе в которые заказ выгружается */
    public static function getTriggerStatuses()
    {
        return self::optionList(self::OPTION_STATUSES);
    }

    /** @return int задержка перед выгрузкой, секунд */
    public static function getDelaySeconds()
    {
        $minutes = (int)Option::get(Config::MODULE_ID, self::OPTION_DELAY, '0');

        return in_array($minutes, self::DELAY_VALUES, true) ? $minutes * 60 : 0;
    }

    /** @return string[] коды ТК; пусто - все ТК, у которых есть выгрузка */
    public static function getAllowedCarriers()
    {
        return self::optionList(self::OPTION_CARRIERS);
    }

    /** Агент */
    public static function run()
    {
        $enabled = self::isEnabled();
        // Проверки подтверждения доводятся до конца и после выключения автовыгрузки -
        // иначе уже выгруженные заказы остались бы "ждёт подтверждения" навсегда
        if ((!$enabled && !self::hasChecks()) || !Loader::includeModule('sale')) {
            return self::AGENT_NAME;
        }

        // Выгрузка на хите: обрыв соединения посетителем не должен прерывать запрос к ТК
        ignore_user_abort(true);
        self::$running = true;
        try {
            $deadline = time() + self::getTimeBudget();
            if ($enabled) {
                self::failStaleProcessing();
                self::purgeOld();
                self::sweep();

                $rows = self::dueRows(AutoExportTable::STATE_QUEUED);
                foreach ($rows as $i => $row) {
                    // Хотя бы один заказ за запуск, дальше - пока есть время
                    if ($i > 0 && time() >= $deadline) {
                        break;
                    }
                    self::process((int)$row['ORDER_ID']);
                }
            }

            foreach (self::dueRows(AutoExportTable::STATE_CHECKING) as $row) {
                if (time() >= $deadline) {
                    break;
                }
                self::check((int)$row['ORDER_ID']);
            }
        } catch (\Throwable $e) {
            Logger::error('AUTO_EXPORT', $e->getMessage());
        } finally {
            self::$running = false;
        }

        return self::AGENT_NAME;
    }

    /** @return array строки в состоянии $state, срок которых наступил */
    private static function dueRows($state)
    {
        return AutoExportTable::getList(array(
            'filter' => array('=STATE' => $state, '<=NEXT_TRY_AT' => new DateTime()),
            'select' => array('ORDER_ID'),
            'order' => array('ORDER_ID' => 'ASC'),
            'limit' => 50,
        ))->fetchAll();
    }

    /** Есть ли заказы, ждущие подтверждения ТК */
    private static function hasChecks()
    {
        if (!Application::getConnection()->isTableExists(AutoExportTable::getTableName())) {
            return false;
        }

        return (bool)AutoExportTable::getList(array(
            'filter' => array('=STATE' => AutoExportTable::STATE_CHECKING),
            'select' => array('ORDER_ID'),
            'limit' => 1,
        ))->fetch();
    }

    /** sale:OnSaleOrderSaved - ставит заказ в очередь, если он перешёл в статус из настроек
     * (или оплачен в таком статусе). Ничего не бросает: сохранение заказа важнее.
     * @param Event $event
     */
    public static function onOrderSaved(Event $event)
    {
        if (self::$running || !self::isEnabled()) {
            return;
        }
        try {
            $order = $event->getParameter('ENTITY');
            if (!$order instanceof Sale\Order || !$order->getId()) {
                return;
            }
            $values = (array)$event->getParameter('VALUES');
            if (!$event->getParameter('IS_NEW') && !array_key_exists('STATUS_ID', $values) && !array_key_exists('PAYED', $values)) {
                return;
            }
            if (!in_array((string)$order->getField('STATUS_ID'), self::getTriggerStatuses(), true) || !self::hasEslDelivery($order)) {
                return;
            }
            self::enqueue($order->getId());
        } catch (\Throwable $e) {
            Logger::error('AUTO_EXPORT', $e->getMessage());
        }
    }

    /** Ставит заказ в очередь. Без $force - только новый, с ошибкой или пропущенный заказ
     * (смена статуса - сигнал попробовать снова); выгруженный и выгружаемый не трогаем.
     * @param int $orderId
     * @param bool $force повтор вручную ("Повторить" в заказе или журнале) - без задержки
     * @param int|null $statusChangedAt когда заказ перешёл в статус (timestamp); задержка
     *  считается от него. null - сейчас
     * @return bool поставлен ли
     */
    public static function enqueue($orderId, $force = false, $statusChangedAt = null)
    {
        $orderId = (int)$orderId;
        $row = AutoExportTable::getByPrimary($orderId)->fetch();
        $notBefore = $force ? time() : (int)($statusChangedAt ?? time()) + self::getDelaySeconds();
        $queued = array(
            'STATE' => AutoExportTable::STATE_QUEUED,
            'CARRIER' => self::orderCarrier($orderId),
            'ATTEMPTS' => 0,
            'ERROR' => '',
            'NEXT_TRY_AT' => DateTime::createFromTimestamp($notBefore),
            'UPDATED_AT' => new DateTime(),
        );

        if (!$row) {
            $result = AutoExportTable::add(array('ORDER_ID' => $orderId) + $queued);
        } elseif (in_array($row['STATE'], array(AutoExportTable::STATE_ERROR, AutoExportTable::STATE_SKIPPED), true)
            || ($force && $row['STATE'] === AutoExportTable::STATE_DONE)) {
            $result = AutoExportTable::update($orderId, $queued);
        } else {
            return false;
        }

        if ($result->isSuccess()) {
            self::kickAgent($notBefore);
        }

        return $result->isSuccess();
    }

    /** Состояние автовыгрузки заказа (для блока "Выгрузка в ТК" в заказе)
     * @param int $orderId
     * @return array|null строка AutoExportTable
     */
    public static function getState($orderId)
    {
        if (!Application::getConnection()->isTableExists(AutoExportTable::getTableName())) {
            return null;
        }

        return AutoExportTable::getByPrimary((int)$orderId)->fetch() ?: null;
    }

    /** Выгружает один заказ из очереди
     * @param int $orderId
     */
    private static function process($orderId)
    {
        if (!self::claim($orderId)) {
            return;
        }

        try {
            list($state, $error) = self::export($orderId);
        } catch (\Throwable $e) {
            list($state, $error) = array(AutoExportTable::STATE_ERROR, $e->getMessage());
        }

        $row = AutoExportTable::getByPrimary($orderId)->fetch();
        if ($state === AutoExportTable::STATE_QUEUED && (int)($row['ATTEMPTS'] ?? 0) >= self::MAX_LOCK_RETRIES) {
            $state = AutoExportTable::STATE_ERROR;
        }

        $fields = array(
            'STATE' => $state,
            'ERROR' => (string)$error,
            'UPDATED_AT' => new DateTime(),
        );
        if ($state === AutoExportTable::STATE_QUEUED) {
            $fields['NEXT_TRY_AT'] = (new DateTime())->add('+' . self::LOCK_RETRY_DELAY . ' seconds');
        } elseif ($state === AutoExportTable::STATE_CHECKING) {
            $fields['ATTEMPTS'] = 0;
            $fields['NEXT_TRY_AT'] = (new DateTime())->add('+' . self::CHECK_DELAYS[0] . ' seconds');
        }
        AutoExportTable::update($orderId, $fields);

        self::logState($orderId, $state, $error);

        if ($state === AutoExportTable::STATE_ERROR) {
            self::setErrorStatus($orderId);
        }
    }

    /** Проверка подтверждения ТК выгруженного заказа (состояние checking): спрашивает статус
     * у ТК (action=get) и по ответу
     * - подтвердила (номер или статус, отличный от "accepted") - done, номер сохраняется в заказ;
     * - отклонила с текстом ошибки - error, данные выгрузки в заказе сбрасываются: у ТК заказа
     *   нет, после исправления его можно выгрузить снова;
     * - ответ неясен (нет ответа, пустой 422, ошибка авторизации службы) - следующая проверка,
     *   после последней - error "проверьте в ЛК ТК" без сброса данных: заказ у ТК может быть.
     * @param int $orderId
     */
    private static function check($orderId)
    {
        $row = AutoExportTable::getByPrimary($orderId)->fetch();
        if (!$row || $row['STATE'] !== AutoExportTable::STATE_CHECKING) {
            return;
        }
        $attempt = (int)$row['ATTEMPTS'] + 1;

        try {
            list($state, $error) = self::checkAtCarrier($orderId);
        } catch (\Throwable $e) {
            list($state, $error) = array(null, $e->getMessage());
        }

        if ($state === null) {
            if ($attempt < count(self::CHECK_DELAYS)) {
                AutoExportTable::update($orderId, array(
                    'ATTEMPTS' => $attempt,
                    'NEXT_TRY_AT' => (new DateTime())->add('+' . self::CHECK_DELAYS[$attempt] . ' seconds'),
                ));
                return;
            }
            $state = AutoExportTable::STATE_ERROR;
            $error = self::msg('CHECK_UNCONFIRMED', array('#COUNT#' => count(self::CHECK_DELAYS)))
                . ($error !== '' ? ' ' . self::msg('CHECK_LAST_ANSWER', array('#ERROR#' => $error)) : '');
        }

        AutoExportTable::update($orderId, array(
            'STATE' => $state,
            'ATTEMPTS' => $attempt,
            'ERROR' => (string)$error,
            'UPDATED_AT' => new DateTime(),
        ));
        self::logState($orderId, $state, $error);

        if ($state === AutoExportTable::STATE_ERROR) {
            self::setErrorStatus($orderId);
        }
    }

    /** @return array [состояние или null - ответ неясен, текст] */
    private static function checkAtCarrier($orderId)
    {
        $unloading = new Unloading();
        if ($unloading->getUnloadedCarrierOrderId($orderId) === '') {
            // Менеджер удалил или сбросил выгрузку - проверять нечего
            return array(AutoExportTable::STATE_SKIPPED, self::msg('CHECK_CLEARED'));
        }

        $response = $unloading->infoOrder($orderId);
        $data = is_array($response['data'] ?? null) ? $response['data'] : array();

        if (!self::needsCheckAnswer($data) && Unloading::isExportConfirmed($data)) {
            $unloading->saveStatusAnswer($orderId, $data);
            if ($unloading->getPendingConfirmation($orderId)) {
                $unloading->clearPendingConfirmation($orderId);
            }
            return array(AutoExportTable::STATE_DONE, '');
        }

        $rootErrors = is_array($response) ? ($response['errors'] ?? null) : null;
        $rejected = !empty($data['state']['errors'])
            || ((int)($response['http_status'] ?? 0) === 422 && !empty($rootErrors)
                && !(is_array($rootErrors) && isset($rootErrors['credentials'])));
        $message = self::flattenErrors(!empty($data['state']['errors']) ? $data['state']['errors'] : ($rootErrors ?? ($data['errors'] ?? '')));
        if ($message === '' && is_array($response)) {
            $message = (string)($response['http_status_message'] ?? '');
        }

        if ($rejected) {
            $unloading->clearUnloading($orderId);
            return array(AutoExportTable::STATE_ERROR, self::msg('CHECK_REJECTED', array('#ERROR#' => $message)));
        }

        return array(null, $message);
    }

    /** Нужна ли проверка подтверждения после выгрузки: ТК не прислала номер, а статус пустой
     * или "accepted" (принят, но ТК его ещё не проверила), либо заказ ждёт подтверждения ПЭК.
     * Если служба не отдаёт статус через API - проверять нечем, заказ считается выгруженным.
     * @param Unloading $unloading
     * @param int $orderId
     * @return bool
     */
    private static function needsCheck(Unloading $unloading, $orderId)
    {
        if (!$unloading->isGetSupportedAtCarrier($orderId)) {
            return false;
        }
        if ($unloading->getPendingConfirmation($orderId)) {
            return true;
        }

        return self::needsCheckAnswer((array)Unloading::loadShippingMethodsAnswer($orderId));
    }

    /** @param array $answer ответ ТК (answer в заказе или data ответа get) */
    private static function needsCheckAnswer(array $answer)
    {
        if ((string)($answer['state']['number'] ?? '') !== '') {
            return false;
        }
        $code = (string)($answer['state']['status']['code'] ?? '');

        return $code === '' || $code === self::STATUS_ACCEPTED;
    }

    private static function logState($orderId, $state, $error)
    {
        $severity = $state === AutoExportTable::STATE_ERROR ? \CEventLog::SEVERITY_ERROR : \CEventLog::SEVERITY_INFO;
        Logger::log('AUTO_EXPORT', Loc::getMessage('ESHOP_LOGISTIC_AUTO_EXPORT_LOG', array(
            '#ORDER_ID#' => $orderId,
            '#STATE#' => $state,
            '#ERROR#' => htmlspecialcharsbx($error),
        )), $severity, $orderId);
    }

    /** @return array [состояние, причина] */
    private static function export($orderId)
    {
        $order = Sale\Order::load($orderId);
        if (!$order) {
            return array(AutoExportTable::STATE_SKIPPED, self::msg('NOT_FOUND'));
        }
        if (!in_array((string)$order->getField('STATUS_ID'), self::getTriggerStatuses(), true)) {
            return array(AutoExportTable::STATE_SKIPPED, self::msg('STATUS'));
        }

        $unloading = new Unloading();
        if ($unloading->getUnloadedCarrierOrderId($orderId) !== '') {
            return array(AutoExportTable::STATE_DONE, '');
        }
        if (Option::get(Config::MODULE_ID, self::OPTION_ONLY_PAID) === 'Y' && !$order->isPaid()) {
            return array(AutoExportTable::STATE_SKIPPED, self::msg('NOT_PAID'));
        }

        $builder = ExportDataBuilder::create($orderId);
        if (!$builder) {
            return array(AutoExportTable::STATE_SKIPPED, self::msg('NOT_ESL'));
        }
        $carrier = $builder->getCarrier();
        AutoExportTable::update($orderId, array('CARRIER' => (string)$carrier));
        $allowed = self::getAllowedCarriers();
        if (!(new ShippingHelper())->checkUnloadingDelivery($carrier) || ($allowed && !in_array($carrier, $allowed, true))) {
            return array(AutoExportTable::STATE_SKIPPED, self::msg('CARRIER', array('#CARRIER#' => $carrier)));
        }

        $errors = $builder->validateForAuto();
        if ($errors) {
            return array(AutoExportTable::STATE_ERROR, self::msg('INVALID', array('#ERRORS#' => ExportValidator::formatErrors($errors))));
        }

        $result = $unloading->params_delivery_init($builder->toRequest());
        if (is_array($result) && !isset($result['errors'])) {
            // Успех без order.id: API ответил, но номера заказа у ТК нет и в заказ ничего
            // не записано - заказ не выгружен, "done" скрыл бы это от менеджера
            if ($unloading->getUnloadedCarrierOrderId($orderId) === '') {
                return array(AutoExportTable::STATE_ERROR, self::msg('NO_ORDER_ID'));
            }
            return array(self::needsCheck($unloading, $orderId) ? AutoExportTable::STATE_CHECKING : AutoExportTable::STATE_DONE, '');
        }

        $code = is_array($result) ? (string)($result['error_code'] ?? '') : '';
        if ($code === 'already_unloaded') {
            return array(AutoExportTable::STATE_DONE, '');
        }
        if ($code === 'locked') {
            return array(AutoExportTable::STATE_QUEUED, self::msg('LOCKED'));
        }

        $message = self::flattenErrors(is_array($result) ? ($result['errors'] ?? array()) : array());
        if ($message === '' || $message === 'Empty or invalid API response') {
            // Ответа нет - заказ у ТК мог создаться, повтор без проверки создал бы дубль
            $message = self::msg('NO_RESPONSE');
        }

        return array(AutoExportTable::STATE_ERROR, self::msg('API', array('#ERROR#' => $message)));
    }

    /** Захват заказа запуском: queued -> processing одной операцией, чтобы два запуска
     * (cron и хит) не выгрузили один заказ дважды.
     * @param int $orderId
     * @return bool
     */
    private static function claim($orderId)
    {
        $connection = Application::getConnection();
        $helper = $connection->getSqlHelper();
        $connection->queryExecute(
            'UPDATE ' . $helper->quote(AutoExportTable::getTableName())
            . ' SET STATE = \'' . AutoExportTable::STATE_PROCESSING . '\', ATTEMPTS = ATTEMPTS + 1, UPDATED_AT = ' . $helper->getCurrentDateTimeFunction()
            . ' WHERE ORDER_ID = ' . (int)$orderId . ' AND STATE = \'' . AutoExportTable::STATE_QUEUED . '\''
        );

        return $connection->getAffectedRowsCount() > 0;
    }

    /** Запуск оборвался посреди выгрузки (таймаут PHP, перезапуск сервера): заказ у ТК
     * мог создаться, поэтому сам не повторяем - нужна проверка менеджером.
     */
    private static function failStaleProcessing()
    {
        $rows = AutoExportTable::getList(array(
            'filter' => array(
                '=STATE' => AutoExportTable::STATE_PROCESSING,
                '<UPDATED_AT' => (new DateTime())->add('-' . self::PROCESSING_TIMEOUT . ' seconds'),
            ),
            'select' => array('ORDER_ID'),
        ));
        $unloading = new Unloading();
        while ($row = $rows->fetch()) {
            $orderId = (int)$row['ORDER_ID'];
            $done = $unloading->getUnloadedCarrierOrderId($orderId) !== '';
            AutoExportTable::update($orderId, array(
                'STATE' => $done ? AutoExportTable::STATE_DONE : AutoExportTable::STATE_ERROR,
                'ERROR' => $done ? '' : self::msg('INTERRUPTED'),
                'UPDATED_AT' => new DateTime(),
            ));
            if (!$done) {
                Logger::error('AUTO_EXPORT', Loc::getMessage('ESHOP_LOGISTIC_AUTO_EXPORT_LOG', array(
                    '#ORDER_ID#' => $orderId,
                    '#STATE#' => AutoExportTable::STATE_ERROR,
                    '#ERROR#' => self::msg('INTERRUPTED'),
                )), $orderId);
                self::setErrorStatus($orderId);
            }
        }
    }

    /** Удаляет из журнала старые выгруженные и пропущенные заказы */
    private static function purgeOld()
    {
        $connection = Application::getConnection();
        $helper = $connection->getSqlHelper();
        $connection->queryExecute(
            'DELETE FROM ' . $helper->quote(AutoExportTable::getTableName())
            . " WHERE STATE IN ('" . AutoExportTable::STATE_DONE . "', '" . AutoExportTable::STATE_SKIPPED . "')"
            . " AND UPDATED_AT < '" . $helper->forSql((new DateTime())->add('-' . self::RETENTION_DAYS . ' days')->format('Y-m-d H:i:s')) . "'"
        );
    }

    /** Код ТК заказа по службе доставки - без запросов к API
     * @param int $orderId
     * @return string '' - не служба eShopLogistic
     */
    public static function orderCarrier($orderId)
    {
        $order = \CSaleOrder::GetByID((int)$orderId);
        if (!$order || (string)$order['DELIVERY_ID'] === '') {
            return '';
        }

        return (string)(new ShippingHelper())->getSlugMethod($order['DELIVERY_ID']);
    }

    /** Заказы в статусах автовыгрузки, которых нет в очереди (событие не сработало) */
    private static function sweep()
    {
        $statuses = self::getTriggerStatuses();
        if (!$statuses) {
            return;
        }
        $enabledAt = (int)Option::get(Config::MODULE_ID, self::OPTION_ENABLED_AT);
        if ($enabledAt <= 0) {
            $enabledAt = time();
            Option::set(Config::MODULE_ID, self::OPTION_ENABLED_AT, (string)$enabledAt);
        }
        $since = max($enabledAt, time() - self::SWEEP_DAYS * 86400);

        $statusChangedAt = array();
        $orderRows = OrderTable::getList(array(
            'filter' => array('@STATUS_ID' => $statuses, '>=DATE_STATUS' => DateTime::createFromTimestamp($since)),
            'select' => array('ID', 'DATE_STATUS'),
            'order' => array('ID' => 'DESC'),
            'limit' => self::SWEEP_LIMIT,
        ));
        while ($orderRow = $orderRows->fetch()) {
            $statusChangedAt[(int)$orderRow['ID']] = $orderRow['DATE_STATUS'] instanceof DateTime
                ? $orderRow['DATE_STATUS']->getTimestamp() : time();
        }
        $ids = array_keys($statusChangedAt);
        if (!$ids) {
            return;
        }
        $known = array_map('intval', array_column(AutoExportTable::getList(array(
            'filter' => array('@ORDER_ID' => $ids),
            'select' => array('ORDER_ID'),
        ))->fetchAll(), 'ORDER_ID'));

        foreach (array_diff($ids, $known) as $orderId) {
            $order = Sale\Order::load($orderId);
            if ($order && self::hasEslDelivery($order)) {
                // Задержка - от смены статуса, а не от момента, когда агент нашёл заказ
                self::enqueue($orderId, false, $statusChangedAt[$orderId]);
            }
        }
    }

    /** Статус заказа при ошибке автовыгрузки (если задан) - чтобы такие заказы было видно в списке */
    private static function setErrorStatus($orderId)
    {
        $status = (string)Option::get(Config::MODULE_ID, self::OPTION_ERROR_STATUS);
        if ($status === '') {
            return;
        }
        $order = Sale\Order::load($orderId);
        if (!$order || $order->getField('STATUS_ID') === $status) {
            return;
        }

        $wasRunning = self::$running;
        self::$running = true;
        try {
            $result = $order->setField('STATUS_ID', $status);
            if ($result->isSuccess()) {
                $result = $order->save();
            }
            if (!$result->isSuccess()) {
                Logger::error('AUTO_EXPORT', implode(' ', $result->getErrorMessages()), $orderId);
            }
        } finally {
            self::$running = $wasRunning;
        }
    }

    /** Есть ли у заказа отгрузка службой eShopLogistic - без запросов к API */
    private static function hasEslDelivery(Sale\Order $order)
    {
        foreach ($order->getShipmentCollection()->getNotSystemItems() as $shipment) {
            $service = Manager::getObjectById($shipment->getDeliveryId());
            if ($service && stripos((string)$service->getCode(), Config::DELIVERY_CODE) !== false) {
                return true;
            }
        }

        return false;
    }

    /** Запускает агента на ближайшем хите/cron, не дожидаясь INTERVAL */
    /** Передвигает запуск агента на момент, когда заказ можно выгружать, если агент
     * запланирован позже (без задержки - сейчас)
     * @param int $at timestamp
     */
    private static function kickAgent($at)
    {
        if (self::$running || (self::$agentKickedAt !== null && self::$agentKickedAt <= $at)) {
            return;
        }
        $agent = \CAgent::GetList(array(), array('NAME' => self::AGENT_NAME, 'MODULE_ID' => Config::MODULE_ID))->Fetch();
        if (!$agent) {
            return;
        }
        $nextExec = (int)MakeTimeStamp((string)$agent['NEXT_EXEC']);
        if ($nextExec > $at) {
            \CAgent::Update($agent['ID'], array('NEXT_EXEC' => ConvertTimeStamp($at, 'FULL')));
            self::$agentKickedAt = $at;
        } else {
            self::$agentKickedAt = $nextExec;
        }
    }

    /** Бюджет времени на запуск: из cron (CLI) - больше, на хите - с запасом от max_execution_time */
    private static function getTimeBudget()
    {
        if (PHP_SAPI === 'cli') {
            return 50;
        }
        $budget = 20;
        $maxExecutionTime = (int)ini_get('max_execution_time');
        if ($maxExecutionTime > 0) {
            $budget = min($budget, max(5, (int)floor($maxExecutionTime / 2)));
        }

        return $budget;
    }

    private static function optionList($name)
    {
        return array_values(array_filter(array_map('trim', explode(',', (string)Option::get(Config::MODULE_ID, $name))), 'strlen'));
    }

    private static function flattenErrors($errors)
    {
        $flat = array();
        if (is_array($errors)) {
            array_walk_recursive($errors, function ($value) use (&$flat) {
                $flat[] = (string)$value;
            });
        } else {
            $flat[] = (string)$errors;
        }

        return mb_substr(implode('; ', array_filter($flat, 'strlen')), 0, 1000);
    }

    private static function msg($code, array $replace = array())
    {
        return (string)Loc::getMessage('ESHOP_LOGISTIC_AUTO_EXPORT_' . $code, $replace);
    }
}
