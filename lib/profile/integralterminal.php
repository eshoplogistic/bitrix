<?php

namespace Eshoplogistic\Delivery\Profile;

use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

class IntegralTerminal extends CustomTerminal
{
    protected static $service = 'integral';
    protected static $profileCode = 'eslogistic:integral_term';

    public static function getClassTitle()
    {
        return Loc::getMessage('ESHOP_LOGISTIC_INTEGRAL_TERM_TITLE');
    }

    public static function getClassDescription()
    {
        return static::getClassTitle();
    }
}
