<?php

namespace Eshoplogistic\Delivery\Profile;

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class IntegralDoor extends CustomDoor
{
    protected static $service = 'integral';
    protected static $profileCode = 'eslogistic:integral_door';

    public static function getClassTitle()
    {
        return Loc::getMessage('ESHOP_LOGISTIC_INTEGRAL_DOOR_TITLE');
    }

    public static function getClassDescription()
    {
        return static::getClassTitle();
    }
}
