<?php

namespace Eshoplogistic\Delivery\Internals;

use Bitrix\Main\Application;
use Bitrix\Main\Entity;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\Type\DateTime;

/** Очередь и состояние автовыгрузки заказов в ТК (Agent\AutoExportHandler).
 *
 * Своя таблица, а не опция или свойство заказа: в b_option на старых установках VALUE -
 * TEXT (64 КБ), а значение свойства заказа ядро обрезает до 500 символов.
 *
 * STATE:
 * - queued - ждёт агента (NEXT_TRY_AT - не раньше этого времени);
 * - processing - агент отправил запрос в ТК; если запуск оборвался, заказ у ТК мог
 *   создаться, поэтому такой заказ сам не повторяется (см. AutoExportHandler);
 * - checking - выгружен, но ТК ещё не подтвердила заказ (нет номера, статус "accepted"):
 *   агент спрашивает статус у ТК позже (NEXT_TRY_AT, ATTEMPTS - сделано проверок);
 * - done - выгружен (автоматически или вручную);
 * - error - не выгружен, нужен менеджер (ERROR - причина);
 * - skipped - не подходит под условия (ERROR - причина), снова встанет в очередь при
 *   смене статуса или оплате заказа.
 */
class AutoExportTable extends DataManager
{
    const STATE_QUEUED = 'queued';
    const STATE_PROCESSING = 'processing';
    const STATE_CHECKING = 'checking';
    const STATE_DONE = 'done';
    const STATE_ERROR = 'error';
    const STATE_SKIPPED = 'skipped';

    public static function getTableName()
    {
        return 'b_esl_auto_export';
    }

    public static function getMap()
    {
        return array(
            new Entity\IntegerField('ORDER_ID', array('primary' => true)),
            new Entity\StringField('STATE', array('required' => true)),
            new Entity\IntegerField('ATTEMPTS', array('default_value' => 0)),
            // Код ТК заказа (sdek, pecom...) - для журнала автовыгрузки; '' - не определена
            new Entity\StringField('CARRIER', array('default_value' => '')),
            // Колонки создаёт createDbTable() - NOT NULL, поэтому "нет ошибки" - пустая строка
            new Entity\TextField('ERROR', array('default_value' => '')),
            new Entity\DatetimeField('NEXT_TRY_AT'),
            new Entity\DatetimeField('UPDATED_AT', array(
                'default_value' => static function () {
                    return new DateTime();
                },
            )),
        );
    }

    /** Создаёт таблицу, если её нет (установка и обновление модуля) */
    public static function createTableIfMissing()
    {
        $connection = Application::getConnection();
        if (!$connection->isTableExists(static::getTableName())) {
            static::getEntity()->createDbTable();
            $connection->createIndex(static::getTableName(), 'ix_esl_auto_export_state', array('STATE', 'NEXT_TRY_AT'));
        } elseif (!$connection->getTableField(static::getTableName(), 'CARRIER')) {
            // Таблица из сборки до журнала автовыгрузки
            $connection->queryExecute('ALTER TABLE ' . $connection->getSqlHelper()->quote(static::getTableName())
                . " ADD COLUMN CARRIER VARCHAR(255) NOT NULL DEFAULT ''");
            // Список колонок соединение кэширует - иначе повторный вызов в этом же запуске
            // снова не увидел бы CARRIER
            $connection->clearCaches();
        }
    }

    public static function dropTableIfExists()
    {
        $connection = Application::getConnection();
        if ($connection->isTableExists(static::getTableName())) {
            $connection->dropTable(static::getTableName());
        }
    }
}
