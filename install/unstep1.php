<?php
/** Удаление модуля, шаг 1: "Сохранить данные" (eshoplogistic_delivery::DoUninstall). */
use Bitrix\Main\Localization\Loc;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
	die();
}
Loc::loadMessages(__FILE__);
?>
<form action="<?= $APPLICATION->GetCurPage() ?>" method="post">
	<?= bitrix_sessid_post() ?>
	<input type="hidden" name="lang" value="<?= LANGUAGE_ID ?>">
	<input type="hidden" name="id" value="eshoplogistic.delivery">
	<input type="hidden" name="uninstall" value="Y">
	<input type="hidden" name="step" value="2">
	<?php CAdminMessage::ShowMessage(array('TYPE' => 'ERROR', 'MESSAGE' => Loc::getMessage('ESHOP_LOGISTIC_UNINSTALL_WARN'), 'HTML' => false)); ?>
	<p>
		<input type="checkbox" name="savedata" id="esl_savedata" value="Y" checked>
		<label for="esl_savedata"><?= Loc::getMessage('ESHOP_LOGISTIC_UNINSTALL_SAVE') ?></label>
	</p>
	<p><?= Loc::getMessage('ESHOP_LOGISTIC_UNINSTALL_SAVE_NOTE') ?></p>
	<p><?= Loc::getMessage('ESHOP_LOGISTIC_UNINSTALL_NOSAVE_NOTE') ?></p>
	<input type="submit" name="" value="<?= Loc::getMessage('ESHOP_LOGISTIC_UNINSTALL_DEL') ?>">
</form>
