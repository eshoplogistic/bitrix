<?php

namespace Eshoplogistic\Delivery\Helpers;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Bitrix\Sale;
use Eshoplogistic\Delivery\Config;

/** Наличие товаров на складе, который обслуживает город покупателя ("Наличие на складах"
 * в настройках модуля).
 *
 * Каждому складу каталога Битрикса в настройках выбираются местоположения покупателей,
 * которых он обслуживает: города или регионы (опция stock_store_locations, JSON
 * {ID склада: [коды местоположений]}; регион включает все свои города). При включённой
 * опции stock_check, если местоположение доставки заказа попадает в зону склада, а корзину
 * эти склады отгрузить не могут, - ни один профиль eShopLogistic не выводится и не
 * рассчитывается (запроса в API нет).
 *
 * Модуль универсальный, поэтому:
 * - покупатель вне зон всех складов не проверяется (доставка как раньше);
 * - несколько складов одной зоны (или город и его регион) - остатки суммируются;
 * - что считать наличием, решает stock_check_mode: any - хотя бы 1 шт., full - не меньше,
 *   чем в корзине; резерв вычитается только при stock_check_reserve;
 * - услуги и позиции не из каталога всегда считаются доступными;
 * - админка и уже оформленные заказы не проверяются: остатки к этому моменту списаны или
 *   зарезервированы, а заказ должен пересчитываться как раньше.
 * @author negen
 */
class StoreStock
{
    public const OPTION_ENABLED = 'stock_check';
    public const OPTION_MODE = 'stock_check_mode';
    public const OPTION_RESERVE = 'stock_check_reserve';
    public const OPTION_STORE_LOCATIONS = 'stock_store_locations';

    public const MODE_ANY = 'any';
    public const MODE_FULL = 'full';

    /** Типы местоположений, которые можно выбрать зоной склада */
    private const ZONE_TYPES = ['REGION', 'SUBREGION', 'CITY', 'VILLAGE'];

    /** Результаты проверки за запрос: профилей много, а корзина и город одни */
    private static $resultCache = [];

    /** Склады зоны по коду местоположения за запрос */
    private static $zoneCache = [];

    public static function isEnabled(): bool
    {
        return Option::get(Config::MODULE_ID, self::OPTION_ENABLED) === 'Y';
    }

    public static function getMode(): string
    {
        return Option::get(Config::MODULE_ID, self::OPTION_MODE, self::MODE_FULL) === self::MODE_ANY
            ? self::MODE_ANY
            : self::MODE_FULL;
    }

    /** Активные склады каталога для настроек
     * @return array<int, array{id:int, title:string, address:string}>
     */
    public static function getStoreList(): array
    {
        if (!Loader::includeModule('catalog')) {
            return [];
        }

        $result = [];
        $rs = \Bitrix\Catalog\StoreTable::getList([
            'filter' => ['=ACTIVE' => 'Y'],
            'select' => ['ID', 'TITLE', 'ADDRESS'],
            'order' => ['SORT' => 'ASC', 'ID' => 'ASC'],
        ]);
        while ($store = $rs->fetch()) {
            $title = trim((string)$store['TITLE']);
            $address = trim((string)$store['ADDRESS']);
            $result[] = [
                'id' => (int)$store['ID'],
                'title' => $title !== '' ? $title : ($address !== '' ? $address : '#' . $store['ID']),
                'address' => $address,
            ];
        }

        return $result;
    }

    /** Зоны складов из опции: [ID склада => [коды местоположений]]. Склад, сохранённый
     * без зон, есть в массиве с пустым списком (так настройки отличают его от нового склада).
     * @return array<int, string[]>
     */
    public static function getStoreLocations(): array
    {
        $decoded = json_decode((string)Option::get(Config::MODULE_ID, self::OPTION_STORE_LOCATIONS, ''), true);
        if (!is_array($decoded)) {
            return [];
        }

        $result = [];
        foreach ($decoded as $storeId => $codes) {
            if ((int)$storeId > 0 && is_array($codes)) {
                $result[(int)$storeId] = array_values(array_filter($codes, 'is_string'));
            }
        }

        return $result;
    }

    /** Приводит присланное из настроек к [ID склада => [коды]]: ID - целые > 0, коды -
     * только существующие местоположения допустимых типов, без повторов.
     * @param array $raw
     * @return array<int, string[]>
     */
    public static function sanitizeStoreLocations(array $raw): array
    {
        $result = [];
        $allCodes = [];
        foreach ($raw as $storeId => $codes) {
            if (!is_int($storeId) && !(is_string($storeId) && ctype_digit($storeId))) {
                continue;
            }
            if ((int)$storeId <= 0) {
                continue;
            }
            $list = [];
            foreach (is_array($codes) ? $codes : [] as $code) {
                if (is_string($code) && ($code = trim($code)) !== '' && strlen($code) <= 100) {
                    $list[$code] = $code;
                }
            }
            $result[(int)$storeId] = array_values($list);
            $allCodes += $list;
        }

        $known = $allCodes ? array_keys(self::getLocationLabels(array_values($allCodes))) : [];
        foreach ($result as $storeId => $codes) {
            $result[$storeId] = array_values(array_intersect($codes, $known));
        }

        return $result;
    }

    /** @param array $raw [ID склада => [коды]] из формы настроек */
    public static function saveStoreLocations(array $raw): void
    {
        Option::set(
            Config::MODULE_ID,
            self::OPTION_STORE_LOCATIONS,
            \Bitrix\Main\Web\Json::encode((object)self::sanitizeStoreLocations($raw))
        );
    }

    /** Подписи местоположений для настроек: [код => "Тверь, Тверская область"]
     * (без страны и федерального округа). Неизвестных и неподходящих по типу кодов в ответе нет.
     * @param string[] $codes
     * @return array<string, string>
     */
    public static function getLocationLabels(array $codes): array
    {
        $codes = array_values(array_unique(array_filter($codes, 'is_string')));
        if (!$codes || !Loader::includeModule('sale')) {
            return [];
        }

        $nodes = [];
        $rs = Sale\Location\LocationTable::getList([
            'filter' => ['@CODE' => $codes, '@TYPE.CODE' => self::ZONE_TYPES],
            'select' => ['CODE', 'LEFT_MARGIN', 'RIGHT_MARGIN'],
        ]);
        while ($row = $rs->fetch()) {
            $nodes[$row['CODE']] = $row;
        }

        $result = [];
        foreach ($nodes as $code => $node) {
            $result[$code] = self::buildLabel((int)$node['LEFT_MARGIN'], (int)$node['RIGHT_MARGIN']);
        }

        return $result;
    }

    /** Поиск города или региона для зоны склада (настройки модуля, AjaxHandler)
     * @param string $query
     * @return array<int, array{code:string, label:string}>
     */
    public static function searchLocations(string $query): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2 || !Loader::includeModule('sale')) {
            return [];
        }

        $rs = Sale\Location\LocationTable::getList([
            'filter' => [
                '=NAME.LANGUAGE_ID' => LANGUAGE_ID,
                '=%NAME.NAME_UPPER' => mb_strtoupper($query) . '%',
                '@TYPE.CODE' => self::ZONE_TYPES,
            ],
            'select' => ['CODE', 'LEFT_MARGIN', 'RIGHT_MARGIN', 'TYPE_CODE' => 'TYPE.CODE'],
            'order' => ['TYPE.SORT' => 'ASC', 'NAME.NAME' => 'ASC'],
            'limit' => 20,
        ]);

        $result = [];
        while ($row = $rs->fetch()) {
            $result[] = [
                'code' => $row['CODE'],
                'label' => self::buildLabel((int)$row['LEFT_MARGIN'], (int)$row['RIGHT_MARGIN']),
            ];
        }

        return $result;
    }

    /** Город, чьё название есть в названии склада ("Склад Тверь" -> Тверь) - подсказка для
     * складов, которые ещё ни разу не настраивали. Только однозначное совпадение.
     * @param string $title
     * @return array{code:string, label:string}|null
     */
    public static function guessLocation(string $title): ?array
    {
        if (!Loader::includeModule('sale') || !preg_match_all('/[\p{Lu}][\p{L}-]{2,}/u', $title, $m)) {
            return null;
        }

        $rows = Sale\Location\LocationTable::getList([
            'filter' => [
                '=NAME.LANGUAGE_ID' => LANGUAGE_ID,
                '@NAME.NAME_UPPER' => array_map('mb_strtoupper', array_unique($m[0])),
                '=TYPE.CODE' => 'CITY',
            ],
            'select' => ['CODE', 'LEFT_MARGIN', 'RIGHT_MARGIN'],
            'limit' => 2,
        ])->fetchAll();

        if (count($rows) !== 1) {
            return null;
        }

        return [
            'code' => $rows[0]['CODE'],
            'label' => self::buildLabel((int)$rows[0]['LEFT_MARGIN'], (int)$rows[0]['RIGHT_MARGIN']),
        ];
    }

    /** "Тверь, Тверская область": узел и его предки, кроме страны и федерального округа */
    private static function buildLabel(int $left, int $right): string
    {
        $rs = Sale\Location\LocationTable::getList([
            'filter' => [
                '<=LEFT_MARGIN' => $left,
                '>=RIGHT_MARGIN' => $right,
                '=NAME.LANGUAGE_ID' => LANGUAGE_ID,
                '@TYPE.CODE' => self::ZONE_TYPES,
            ],
            'select' => ['LOC_NAME' => 'NAME.NAME'],
            'order' => ['LEFT_MARGIN' => 'DESC'],
        ]);
        $names = [];
        while ($row = $rs->fetch()) {
            $names[] = $row['LOC_NAME'];
        }

        return implode(', ', $names);
    }

    /** Склады, в зону которых попадает местоположение (само или любой его предок)
     * @param string $locationCode
     * @return int[]
     */
    public static function getStoreIdsForLocation(string $locationCode): array
    {
        if (isset(self::$zoneCache[$locationCode])) {
            return self::$zoneCache[$locationCode];
        }

        $zones = array_filter(self::getStoreLocations());
        if (!$zones || $locationCode === '' || !Loader::includeModule('sale')) {
            return self::$zoneCache[$locationCode] = [];
        }

        $path = [];
        $node = Sale\Location\LocationTable::getList([
            'filter' => ['=CODE' => $locationCode],
            'select' => ['LEFT_MARGIN', 'RIGHT_MARGIN'],
        ])->fetch();
        if ($node) {
            $rs = Sale\Location\LocationTable::getList([
                'filter' => ['<=LEFT_MARGIN' => $node['LEFT_MARGIN'], '>=RIGHT_MARGIN' => $node['RIGHT_MARGIN']],
                'select' => ['CODE'],
            ]);
            while ($row = $rs->fetch()) {
                $path[] = $row['CODE'];
            }
        }

        $ids = [];
        foreach ($zones as $storeId => $codes) {
            if (array_intersect($codes, $path)) {
                $ids[] = $storeId;
            }
        }

        return self::$zoneCache[$locationCode] = $ids;
    }

    /** Проверку пропускаем в админке: там заказы уже оформлены */
    private static function isAdmin(): bool
    {
        return defined('ADMIN_SECTION') && ADMIN_SECTION === true;
    }

    /** isCompatible() профиля доставки: склады зоны покупателя отгрузят всю корзину
     * @param Sale\Shipment $shipment
     * @return bool
     */
    public static function isShipmentAvailable(Sale\Shipment $shipment): bool
    {
        if (!self::isEnabled() || self::isAdmin()) {
            return true;
        }

        $order = self::getOrder($shipment);

        return !$order || self::isOrderAvailable($order);
    }

    /** Проверка перед расчётом (страховка для путей, где isCompatible не вызывается)
     * @param Sale\Order $order
     * @return bool
     */
    public static function isOrderAvailable(Sale\Order $order): bool
    {
        if (!self::isEnabled() || self::isAdmin() || !$order->isNew()) {
            return true;
        }

        $location = $order->getPropertyCollection()->getDeliveryLocation();
        $locationCode = $location ? (string)$location->getValue() : '';

        return self::isBasketAvailable($order->getBasket(), $locationCode);
    }

    /** Могут ли склады, обслуживающие местоположение, отгрузить корзину целиком.
     * Местоположение вне зон всех складов не проверяется.
     * @param Sale\BasketBase|null $basket
     * @param string $locationCode код местоположения доставки
     * @return bool
     */
    public static function isBasketAvailable($basket, string $locationCode): bool
    {
        if (!self::isEnabled() || !$basket) {
            return true;
        }

        $storeIds = self::getStoreIdsForLocation($locationCode);
        if (!$storeIds || !Loader::includeModule('catalog')) {
            return true;
        }

        $required = self::getRequiredQuantities($basket);
        if (!$required) {
            return true;
        }

        $mode = self::getMode();
        $useReserve = Option::get(Config::MODULE_ID, self::OPTION_RESERVE) === 'Y';
        $cacheKey = md5(serialize([$storeIds, $required, $mode, $useReserve]));
        if (isset(self::$resultCache[$cacheKey])) {
            return self::$resultCache[$cacheKey];
        }

        $amounts = self::getStoreAmounts(array_keys($required), $storeIds, $useReserve);

        $result = true;
        foreach ($required as $productId => $quantity) {
            $amount = $amounts[$productId] ?? 0.0;
            $isEnough = $mode === self::MODE_ANY
                ? $amount > 0
                : $amount + 1e-6 >= $quantity;
            if (!$isEnough) {
                $result = false;
                break;
            }
        }

        return self::$resultCache[$cacheKey] = $result;
    }

    /** Сколько каждого товара нужно отгрузить: [PRODUCT_ID => количество].
     * Одинаковый товар в нескольких строках корзины суммируется; у комплекта проверяются
     * его составляющие; услуги и позиции не из каталога пропускаются.
     * @param Sale\BasketBase $basket
     * @return array<int, float>
     */
    private static function getRequiredQuantities($basket): array
    {
        $quantities = [];
        $collect = static function ($item) use (&$quantities) {
            if (!$item instanceof Sale\BasketItemBase || $item->getField('MODULE') !== 'catalog') {
                return;
            }
            if ($item->isDelay()) {
                return;
            }
            $productId = (int)$item->getProductId();
            if ($productId > 0) {
                $quantities[$productId] = ($quantities[$productId] ?? 0.0) + (float)$item->getQuantity();
            }
        };

        foreach ($basket as $item) {
            if ($item instanceof Sale\BasketItem && $item->isBundleParent() && $item->getBundleCollection()) {
                foreach ($item->getBundleCollection() as $bundleItem) {
                    $collect($bundleItem);
                }
                continue;
            }
            $collect($item);
        }

        if (!$quantities) {
            return [];
        }

        // Услуги не лежат на складах
        $rs = \Bitrix\Catalog\ProductTable::getList([
            'filter' => ['@ID' => array_keys($quantities), '=TYPE' => \Bitrix\Catalog\ProductTable::TYPE_SERVICE],
            'select' => ['ID'],
        ]);
        while ($service = $rs->fetch()) {
            unset($quantities[(int)$service['ID']]);
        }

        return $quantities;
    }

    /** Суммарный остаток товаров на складах: [PRODUCT_ID => количество]
     * @param int[] $productIds
     * @param int[] $storeIds
     * @param bool $useReserve вычитать резерв (поле есть не во всех версиях каталога)
     * @return array<int, float>
     */
    private static function getStoreAmounts(array $productIds, array $storeIds, bool $useReserve): array
    {
        $select = ['PRODUCT_ID', 'AMOUNT'];
        if ($useReserve && \Bitrix\Catalog\StoreProductTable::getEntity()->hasField('QUANTITY_RESERVED')) {
            $select[] = 'QUANTITY_RESERVED';
        }

        $amounts = [];
        $rs = \Bitrix\Catalog\StoreProductTable::getList([
            'filter' => ['@PRODUCT_ID' => $productIds, '@STORE_ID' => $storeIds],
            'select' => $select,
        ]);
        while ($row = $rs->fetch()) {
            $amount = (float)$row['AMOUNT'] - (float)($row['QUANTITY_RESERVED'] ?? 0);
            $productId = (int)$row['PRODUCT_ID'];
            $amounts[$productId] = ($amounts[$productId] ?? 0.0) + max(0.0, $amount);
        }

        return $amounts;
    }

    private static function getOrder(Sale\Shipment $shipment): ?Sale\Order
    {
        $collection = $shipment->getCollection();
        $order = $collection ? $collection->getOrder() : null;

        return $order instanceof Sale\Order ? $order : null;
    }
}
