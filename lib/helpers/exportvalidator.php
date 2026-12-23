<?php

namespace Eshoplogistic\Delivery\Helpers;

/** Проверка полей выгрузки заказа в ТК на сервере - порт eslUnlCheckField()/
 * eslUnloadingValidate() из install/js/admin.js, правьте оба места.
 *
 * Нужна автовыгрузке: формы и менеджера там нет, а запрос с пустым адресом или неверным
 * телефоном ТК всё равно отклонит - без проверки на это уходил бы запрос к API на каждую
 * попытку. Правила консервативные, как у формы: обязательны только поля, без которых сервер
 * собирает неполный запрос, формат проверяется только у заполненного поля и только там, где
 * он однозначен. Скрытые правилами видимости, выключенные, служебные и readonly поля не
 * проверяются.
 */
class ExportValidator
{
    /** Обязательны всегда, когда поле есть на форме и видно (ESL_UNL_REQUIRED) */
    private const REQUIRED = array(
        'terminal-code',
        'receiver-region', 'receiver-city', 'receiver-street', 'receiver-house',
        'receiver-name', 'receiver-phone',
        'sender-name', 'sender-phone', 'sender-email',
        'sender-terminal',
        'delivery[location_to][address][index]',
    );

    /** Обязательны только при заборе груза ТК, pick_up == 1 (ESL_UNL_REQUIRED_ON_PICKUP) */
    private const REQUIRED_ON_PICKUP = array('sender-region', 'sender-city', 'sender-street', 'sender-house');

    /** Типы документа "паспорт гражданина РФ" (ESL_UNL_RF_PASSPORT_TYPES) */
    private const RF_PASSPORT_TYPES = array('passport', '10');

    /** Ошибки полей в порядке формы
     * @param array $fields ExportDataBuilder::getFormFields() (после правил видимости)
     * @return array список ['name', 'code', 'message', 'card', 'label']
     */
    public static function validate(array $fields)
    {
        $byName = array();
        foreach ($fields as $field) {
            if (!isset($byName[$field['name']])) {
                $byName[$field['name']] = $field;
            }
        }

        $errors = array();
        foreach ($fields as $field) {
            if ($field['name'] === '' || !self::isActive($field)) {
                continue;
            }
            $error = self::checkField($field, $byName);
            // Наименование места пустым быть не может - без него ТК не примет место
            if ($error === null && preg_match('/^products\[\d+\]\[name\]$/', $field['name'])
                && self::jsTrim(ExportDataBuilder::fieldValue($field)) === '') {
                $error = array('REQUIRED');
            }
            if ($error !== null) {
                $errors[] = array(
                    'name' => $field['name'],
                    'code' => $error[0],
                    'message' => self::message($error[0], $error[1] ?? array()),
                    'card' => (string)($field['card'] ?? ''),
                    'label' => (string)($field['label'] ?? ''),
                );
            }
        }

        return $errors;
    }

    /** Дополнительные проверки только для автовыгрузки (в форме менеджер видит ответ ТК
     * и исправит сам, а агенту без них остаётся отправлять заведомо отклоняемый запрос):
     * - ПЭК: фамилия получателя-физлица ("Не указано имя или фамилия получателя");
     * - Деловые Линии: у отправителя-контрагента наименование или ИНН ("Требуется указать
     *   отправителя").
     * @param array $fields ExportDataBuilder::getFormFields()
     * @param string $carrier
     * @return array как validate()
     */
    public static function validateAuto(array $fields, $carrier)
    {
        $active = array();
        foreach ($fields as $field) {
            if ($field['name'] !== '' && !isset($active[$field['name']]) && self::isActive($field)) {
                $active[$field['name']] = $field;
            }
        }
        $empty = function ($name) use ($active) {
            return !isset($active[$name]) || self::jsTrim(ExportDataBuilder::fieldValue($active[$name])) === '';
        };
        $error = function ($name, $code) use ($active) {
            $field = $active[$name] ?? array();
            return array(
                'name' => $name,
                'code' => $code,
                'message' => self::message($code, array()),
                'card' => (string)($field['card'] ?? ''),
                'label' => (string)($field['label'] ?? ''),
            );
        };

        $errors = array();
        if ($carrier === 'pecom' && isset($active['receiver[last_name]']) && $empty('receiver[last_name]')) {
            $errors[] = $error('receiver[last_name]', 'REQUIRED');
        }
        if ($carrier === 'delline' && $empty('sender[counteragent][name]') && $empty('sender[counteragent][inn]')) {
            $errors[] = $error('sender[counteragent][name]', 'COUNTERAGENT');
        }

        return $errors;
    }

    /** Ошибки одной строкой - для журнала и сообщения в заказе
     * @param array $errors validate()
     * @return string
     */
    public static function formatErrors(array $errors)
    {
        $lines = array();
        foreach ($errors as $error) {
            $label = $error['label'] !== '' ? $error['label'] : $error['name'];
            if ($error['card'] !== '' && $error['card'] !== $label) {
                $label = $error['card'] . ' / ' . $label;
            }
            $lines[] = $label . ': ' . $error['message'];
        }

        return implode('; ', $lines);
    }

    /** Поле отправится с формой и видно (eslUnlIsActive) */
    private static function isActive(array $field)
    {
        return empty($field['disabled']) && empty($field['hidden']) && empty($field['readonly'])
            && $field['type'] !== 'hidden';
    }

    /** Ошибка поля - [код, замены] или null (eslUnlCheckField)
     * @param array $field
     * @param array $byName первое поле с таким именем (как form.querySelector)
     * @return array|null
     */
    private static function checkField(array $field, array $byName)
    {
        $name = $field['name'];
        $type = $field['type'];
        $value = self::jsTrim(ExportDataBuilder::fieldValue($field));

        $required = in_array($name, self::REQUIRED, true);
        if (in_array($name, self::REQUIRED_ON_PICKUP, true)) {
            $pickUp = $byName['pick_up'] ?? null;
            $required = $pickUp !== null && ExportDataBuilder::fieldValue($pickUp) === '1';
        }
        if ($value === '') {
            return $required ? array('REQUIRED') : null;
        }

        // Места: products[N][поле]
        if (preg_match('/^products\[\d+\]\[(\w+)\]$/', $name, $place)) {
            if ($place[1] === 'quantity') {
                return preg_match('/^\d+$/', $value) && (int)$value >= 1 ? null : array('QUANTITY');
            }
            if (in_array($place[1], array('price', 'weight', 'width', 'length', 'height'), true)) {
                return self::isNumber($value) ? null : array('NUMBER');
            }
            return null;
        }

        if (preg_match('/(^|[-\[])phone\]?$/', $name)) {
            $digits = strlen(preg_replace('/\D+/', '', $value));
            return preg_match('/^[\d\s()+\-]+$/u', $value) && $digits >= 10 && $digits <= 15 ? null : array('PHONE');
        }
        if (preg_match('/(^|[-\[])email\]?$/', $name)) {
            return preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/u', $value) ? null : array('EMAIL');
        }
        if (preg_match('/\[inn\]$/', $name)) {
            return preg_match('/^(\d{10}|\d{12})$/', $value) ? null : array('INN');
        }
        if (preg_match('/\[kpp\]$/', $name)) {
            return preg_match('/^\d{4}[\dA-Z]{2}\d{3}$/', $value) ? null : array('KPP');
        }
        if (preg_match('/\[unp\]$/', $name)) {
            return preg_match('/^\d{9}$/', $value) ? null : array('UNP');
        }
        if (preg_match('/\[bin\]$/', $name)) {
            return preg_match('/^\d{12}$/', $value) ? null : array('BIN');
        }
        if ($name === 'delivery[location_to][address][index]') {
            return preg_match('/^\d{6}$/', $value) ? null : array('INDEX');
        }
        if ($name === 'delivery-location_to-city_fias') {
            return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) ? null : array('FIAS');
        }

        // Паспорт РФ: серия - 4 цифры, номер - 6 (пробелы допускаются). Для других
        // документов формат не проверяем.
        if (preg_match('/^(.+)\[(passport_series|series|passport_number|number)\]$/', $name, $passport)) {
            $docType = $byName[$passport[1] . '[document_type]'] ?? null;
            if ($docType === null || !in_array(ExportDataBuilder::fieldValue($docType), self::RF_PASSPORT_TYPES, true)) {
                return null;
            }
            $isSeries = $passport[2] === 'passport_series' || $passport[2] === 'series';
            $digits = strlen(preg_replace('/\D+/', '', $value));
            return preg_match('/^[\d\s]+$/u', $value) && $digits === ($isSeries ? 4 : 6)
                ? null : array($isSeries ? 'PASSPORT_SERIES' : 'PASSPORT_NUMBER');
        }

        // Дата передачи/забора груза не в прошлом; даты выдачи документа и рождения - не в будущем
        if ($type === 'date') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return array('DATE');
            }
            $today = date('Y-m-d');
            if (preg_match('/\[produce_date\]$|\[pick_up_data\]\[date\]$/', $name) && $value < $today) {
                return array('DATE_PAST');
            }
            if (preg_match('/\[(passport_date_of_issue|passport_date_of_birth)\]$|^sender\[identity\]\[date\]$/', $name) && $value > $today) {
                return array('DATE_FUTURE');
            }
            return null;
        }

        // Интервал забора: "до" позже "с"
        if ($type === 'time' && preg_match('/\[time_to\]$/', $name)) {
            $from = $byName[preg_replace('/\[time_to\]$/', '[time_from]', $name)] ?? null;
            $fromValue = $from !== null ? ExportDataBuilder::fieldValue($from) : '';
            return $fromValue !== '' && strcmp($value, $fromValue) <= 0 ? array('TIME_RANGE') : null;
        }

        if ($name === 'order[combine_places][dimensions]') {
            return self::isDimensions($value) ? null : array('DIMENSIONS');
        }
        if ($name === 'order[combine_places][weight]') {
            return self::isNumber($value) && (float)str_replace(',', '.', $value) > 0 ? null : array('WEIGHT');
        }
        if ($name === 'delivery[delivery-custom-cost]') {
            return self::isNumber($value) ? null : array('NUMBER');
        }

        // Количество доп. услуги
        if (strpos($name, 'complement[') === 0 && $type === 'number') {
            $max = (string)($field['max'] ?? '');
            if (!preg_match('/^\d+$/', $value)) {
                return array('INTEGER');
            }
            if ($max !== '' && (int)$value > (int)$max) {
                return array('MAX', array('#MAX#' => $max));
            }
            return null;
        }

        return null;
    }

    private static function isNumber($value)
    {
        return (bool)preg_match('/^\d+([.,]\d+)?$/', $value);
    }

    /** Три положительных числа через "*", "x", "х" или знак умножения (U+00D7) (как Unloading::normalizePlaceDimensions) */
    private static function isDimensions($value)
    {
        $parts = preg_split('/\s*[*xхXХ\x{00D7}]\s*/u', $value);
        if (count($parts) !== 3) {
            return false;
        }
        foreach ($parts as $part) {
            $part = preg_replace('/,/', '.', $part, 1);
            if (!preg_match('/^\d+(\.\d+)?$/', $part) || (float)$part <= 0) {
                return false;
            }
        }

        return true;
    }

    /** String.prototype.trim(): кроме ASCII-пробелов убирает и юникодные (неразрывный и т.п.) */
    private static function jsTrim($value)
    {
        return preg_replace('/^[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+|[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+$/u', '', (string)$value);
    }

    private static function message($code, array $replace)
    {
        $text = (string)ExportDataBuilder::formMessage('ESHOP_LOGISTIC_UNLOADING_VALIDATE_' . $code);
        if ($text === '') {
            $text = $code;
        }

        return strtr($text, $replace);
    }
}
