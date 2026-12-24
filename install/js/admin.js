// Условная видимость полей на форме выгрузки заказа - портировано из МойСклад
// (assets/js/script.js: displayForm/displayFormInitVisible). Контроллер (select/
// чекбокс) хранит значение, при совпадении с которым перечисленные поля показываются,
// иначе скрываются. Поля адресуются по name (как в остальном модуле).
// Копия правил (и eslUnloadingApplyPecomDocuments/ApplyBaikalReceiver) для автовыгрузки -
// ExportDataBuilder::VISIBILITY_RULES / applyVisibility() (lib/helpers/exportdatabuilder.php),
// правьте оба места. Проверка полей (eslUnlCheckField) повторена в Helpers\ExportValidator.
var ESL_UNLOADING_VISIBILITY_RULES = [
    // "Курьер" (door) - доставка по адресу, код/адрес ПВЗ не нужны;
    // "Пункт выдачи" (terminal) - нужен код и адрес терминала/ПВЗ.
    { controller: 'delivery_type', values: ['terminal'], targets: ['terminal-code', 'terminal-address'] },
    // Улица/дом/квартира получателя имеют смысл только при доставке курьером до двери.
    // "delivery[location_to][comment]" рендерится только для Байкал Сервиса (см.
    // exportfileds.php) - на других ТК этого поля в форме просто нет, скрывать нечего.
    { controller: 'delivery_type', values: ['door'], targets: ['receiver-street', 'receiver-house', 'receiver-room', 'delivery[location_to][comment]', 'receiver-district'] },
    // Габариты/вес итогового места имеют смысл только если места объединяются в одно.
    { controller: 'order[combine_places][apply]', values: ['1'], targets: ['order[combine_places][dimensions]', 'order[combine_places][weight]'] },
    // "Сами привезём на терминал" (0) - нужен код терминала отгрузки (см. unloading.php:
    // pick_up==0 -> delivery.location_from.terminal, обязательно по контракту API);
    // "Груз заберёт ТК" (1) - нужен адрес отправителя (pick_up==1 -> ...location_from.address).
    { controller: 'pick_up', values: ['0'], targets: ['sender-terminal'] },
    { controller: 'pick_up', values: ['1'], targets: ['sender-region', 'sender-city', 'sender-street', 'sender-house', 'sender-room'] },
    // ПЭК: отправитель-физлицо (3) - документ и собственные ФИО, юрлицо/ИП (1/2) -
    // наименование и ИНН организации (WP 3.2.10). disable - скрытое поле не отправляется.
    { controller: 'sender[identity][type]', values: ['3'], targets: ['sender[identity][document_type]', 'sender[identity][series]', 'sender[identity][number]', 'sender[identity][date]', 'sender[name]', 'sender[last_name]', 'sender[patronymic]'], carrier: 'pecom', disable: true },
    { controller: 'sender[identity][type]', values: ['1', '2'], targets: ['sender[requisites][name]', 'sender[requisites][inn]'], carrier: 'pecom', disable: true },
    // ПЭК: получатель-физлицо (3) - фамилия и выдача по СМС (документ - только без
    // выдачи по СМС, см. eslUnloadingApplyPecomDocuments), юрлицо/ИП (1/2) - наименование
    // компании и ИНН (как в WP 3.2.06). Поле "receiver[identity][type]" под тем же именем
    // есть и у Байкал Сервиса, но с другим словарём значений - поэтому правила привязаны
    // к carrier. disable - скрытое поле не отправляется с формой.
    { controller: 'receiver[identity][type]', values: ['3'], targets: ['receiver[last_name]', 'delivery[simplified_issuance]'], carrier: 'pecom', disable: true },
    { controller: 'receiver[identity][type]', values: ['1', '2'], targets: ['receiver[company]', 'receiver[requisites][inn]'], carrier: 'pecom', disable: true },
    // Байкал Сервис, получатель - см. eslUnloadingApplyBaikalReceiver(): коды ОПФ приходят
    // из справочника API, поэтому фиксированный список values здесь не подходит.
    // disable - скрытые поля не уходят в запрос (как в МС и WP 3.2.15: физлицу не нужны
    // ОПФ/наименование/реквизиты, юрлицу - серия и номер документа).
    { controller: 'sender[legal]', values: ['1'], targets: ['sender[company]', 'sender[identity][type]', 'sender[requisites][inn]', 'sender[requisites][kpp]'], carrier: 'baikal', disable: true },
    { controller: 'sender[legal]', values: ['2'], targets: ['sender[identity][series]', 'sender[identity][number]'], carrier: 'baikal', disable: true },
    // "Взять за доставку" (сумма к получению) имеет смысл только если включена
    // "Взять оплату с получателя за доставку" - оба поля рендерятся в группе "delivery"
    // с одинаковыми именами у всех ТК, использующих этот блок (см. exportfileds.php).
    // Деловые линии (WP 3.2.08): физлицо (1) - документ получателя, ИП/юрлицо (2/3) - ИНН,
    // юрлицо - ещё и ОПФ получателя.
    { controller: 'receiver[legal]', values: ['1'], targets: ['receiver[identity][document_type]', 'receiver[identity][passport_series]', 'receiver[identity][passport_number]'], carrier: 'delline', disable: true },
    { controller: 'receiver[legal]', values: ['2', '3'], targets: ['receiver[requisites][inn]'], carrier: 'delline', disable: true },
    { controller: 'receiver[legal]', values: ['3'], targets: ['receiver[identity][type]'], carrier: 'delline', disable: true },
    { controller: 'payment_type', values: ['already_paid'], targets: ['delivery[take_payment]'] }
];

// Значение скрытого поля "delivery_id" (см. lib/view/unloading/form.php) - код текущей
// ТК формы. Правило с rule.carrier применяется только на форме этой ТК: несколько служб
// используют одинаковые имена полей ("receiver[identity][type]" и у ПЭК, и у Байкал
// Сервиса) с разными словарями значений - без этой проверки правило одной ТК может
// перезаписать видимость одноимённого, но не связанного с ним поля другой.
function eslUnloadingCurrentCarrier() {
    var el = document.getElementsByName('delivery_id')[0];
    return el ? el.value : null;
}

function eslUnloadingControllerValue(el) {
    if (!el) {
        return null;
    }
    return el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value;
}

function eslUnloadingToggleField(name, visible, disable) {
    var target = document.getElementsByName(name)[0];
    // "Габариты"/"Вес итогового места" рендерятся вне table.edit-table (см.
    // .esl-combine-places в lib/view/unloading/form.php), поэтому ищем ближайший
    // подходящий контейнер - <tr> для обычных полей формы или .esl-combine-places__field.
    var row = target && target.closest('tr, .esl-combine-places__field');
    if (row) {
        row.style.display = visible ? '' : 'none';
    }
    if (target && disable) {
        target.disabled = !visible;
    }
}

// ПЭК: документ получателя нужен только физлицу и только без выдачи по СМС (WP 3.2.06).
function eslUnloadingApplyPecomDocuments() {
    var type = document.getElementsByName('receiver[identity][type]')[0];
    var sms = document.getElementsByName('delivery[simplified_issuance]')[0];
    var visible = !!type && type.value === '3' && !(sms && sms.checked);
    ['receiver[identity][document_type]', 'receiver[identity][passport_series]', 'receiver[identity][passport_number]',
        'receiver[identity][passport_date_of_issue]', 'receiver[identity][passport_date_of_birth]',
        'receiver[identity][passport_organization]'].forEach(function (name) {
        eslUnloadingToggleField(name, visible, true);
    });
}

// Байкал Сервис: физлицо (код 1) указывает паспорт, организация/ИП - ИНН, КПП - все,
// кроме ИП (9); пока тип не выбран, реквизиты не показываются (WP 3.2.15, МС).
function eslUnloadingApplyBaikalReceiver() {
    var type = document.getElementsByName('receiver[identity][type]')[0];
    var value = type ? type.value : '';
    var individual = value === '1';
    var org = value !== '' && value !== '1';
    eslUnloadingToggleField('receiver[identity][passport_series]', individual, true);
    eslUnloadingToggleField('receiver[identity][passport_number]', individual, true);
    eslUnloadingToggleField('receiver[requisites][inn]', org, true);
    eslUnloadingToggleField('receiver[requisites][kpp]', org && value !== '9', true);
}

function eslUnloadingApplyVisibilityRules() {
    var currentCarrier = eslUnloadingCurrentCarrier();
    ESL_UNLOADING_VISIBILITY_RULES.forEach(function (rule) {
        if (rule.carrier && rule.carrier !== currentCarrier) {
            return;
        }
        var controller = document.getElementsByName(rule.controller)[0];
        if (!controller) {
            return;
        }
        var match = rule.values.indexOf(eslUnloadingControllerValue(controller)) !== -1;
        rule.targets.forEach(function (targetName) {
            eslUnloadingToggleField(targetName, match, rule.disable);
        });
    });
    if (currentCarrier === 'pecom') {
        eslUnloadingApplyPecomDocuments();
    }
    if (currentCarrier === 'baikal') {
        eslUnloadingApplyBaikalReceiver();
    }
    var takePayment = document.getElementsByName('delivery[take_payment]')[0];
    var customCost = document.getElementsByName('delivery[delivery-custom-cost]')[0];
    var payment = document.getElementsByName('payment_type')[0];
    if (takePayment && customCost && payment) {
        var visible = payment.value === 'already_paid' && takePayment.checked;
        customCost.closest('tr').style.display = visible ? '' : 'none';
    }
    eslUnloadingSyncCards();
}

// Карточки формы выгрузки - тот же вид, что у страницы настроек модуля (settings.js:
// buildSettingsCards). В разметке (lib/view/unloading/form.php) карточку открывает строка
// tr.esl-card-heading; она и все строки до следующего заголовка переносятся в карточку.
// Переносятся сами <tr> с исходными полями - имена, значения и обработчики сохраняются,
// а правила видимости выше по-прежнему скрывают строку через closest('tr').
function eslUnloadingBuildCards(form) {
    form.querySelectorAll('table.edit-table').forEach(function (table) {
        if (!table.querySelector('tr.esl-card-heading')) {
            return;
        }
        var fields = null;
        Array.from(table.rows).forEach(function (row) {
            if (row.classList.contains('esl-card-heading')) {
                var card = document.createElement('section');
                card.className = 'esl-unl-card';
                var header = document.createElement('div');
                header.className = 'esl-unl-card__header';
                header.textContent = row.cells[0].textContent.trim();
                var fieldsTable = document.createElement('table');
                fieldsTable.className = 'esl-unl-fields';
                fields = fieldsTable.createTBody();
                card.append(header, fieldsTable);
                row.className = 'esl-unl-card-row';
                row.cells[0].replaceChildren(card);
            } else if (fields) {
                eslUnloadingPrepareRow(row);
                fields.appendChild(row);
            }
        });
        table.classList.add('esl-unl-layout');
    });
    eslUnloadingSyncCards();
}

// Строка "подпись | поле" -> подпись над полем (как на странице настроек), чекбокс -
// строка-переключатель, textarea и строки в одну ячейку - на всю ширину карточки.
function eslUnloadingPrepareRow(row) {
    if (row.hidden) {
        return;
    }
    if (row.cells.length !== 2) {
        row.classList.add('esl-unl-field--wide');
        return;
    }
    var cell = row.cells[0];
    var input = row.cells[1].querySelector('input:not([type="hidden"]), select, textarea');
    if (input && input.type === 'checkbox') {
        row.classList.add('esl-unl-field', 'esl-unl-field--toggle');
    } else {
        row.classList.add('esl-unl-field', 'esl-unl-field--control');
        if (input && input.tagName === 'TEXTAREA') {
            row.classList.add('esl-unl-field--wide');
        }
    }

    var label = document.createElement('label');
    label.className = 'esl-unl-field__label';
    while (cell.firstChild) {
        label.appendChild(cell.firstChild);
    }
    cell.appendChild(label);
    if (input) {
        input.id = input.id || 'esl-unl-' + input.name.replace(/[^\w-]+/g, '-');
        label.htmlFor = input.id;
    }
}

// Карточка, в которой не осталось видимых полей (все скрыты правилами видимости или
// служебные hidden), скрывается целиком, чтобы не висел пустой заголовок.
function eslUnloadingSyncCards() {
    document.querySelectorAll('.esl-unl-card').forEach(function (card) {
        var rows = Array.from(card.querySelector('.esl-unl-fields').tBodies[0].rows);
        var visible = rows.some(function (row) {
            return !row.hidden && row.style.display !== 'none';
        });
        var cardRow = card.closest('tr');
        if (cardRow) {
            cardRow.style.display = visible ? '' : 'none';
        }
    });
}

function eslUnloadingWireVisibilityRules() {
    var controllers = ESL_UNLOADING_VISIBILITY_RULES.map(function (rule) { return rule.controller; });
    controllers.push('delivery[take_payment]', 'delivery[simplified_issuance]', 'receiver[identity][type]');
    new Set(controllers).forEach(function (name) {
        var controller = document.getElementsByName(name)[0];
        if (controller) {
            controller.addEventListener('change', eslUnloadingApplyVisibilityRules);
        }
    });
    eslUnloadingApplyVisibilityRules();
}

// Таблица мест (вкладка "Места") - портировано из wp-content/plugins/eshoplogisticru
// (assets/js/settings_unloading.js: eslAddPlaceRow/eslDeletePlaceRow/eslPlacesRenumber).
// После удаления строки остальные строки переиндексируются, иначе имена полей
// products[N][...] у следующей добавленной строки могли совпасть с уже существующей
// (счётчик считал только количество оставшихся строк, не фактический максимальный индекс).
function eslPlacesRenumber(table) {
    if (!table) {
        return;
    }

    // Только строки собственного tbody: селектор 'tbody tr' в table.querySelectorAll
    // сопоставляется со всем документом, и строка заголовка из <thead> тоже подходит под него
    // (её предок - tbody внешней table.adm-detail-content-table), из-за чего нумерация
    // мест после добавления строки съезжала на +1.
    let tbody = table.tBodies[0];
    if (!tbody) {
        return;
    }

    Array.prototype.forEach.call(tbody.rows, function (tr, index) {
        tr.setAttribute('data-number', index);
        tr.querySelectorAll('td input[data-field]').forEach(function (input) {
            input.name = 'products[' + index + '][' + input.getAttribute('data-field') + ']';
        });
        let numberCell = tr.querySelector('.esl-place-number');
        if (numberCell) {
            numberCell.textContent = index + 1;
        }
    });
}

// Колонки новой строки и их значения по умолчанию - держим в соответствии с
// Table::get_columns()/get_columns() ключами (lib/helpers/table.php). Строка собирается
// в JS через createElement, а не клонированием серверного <template>/скрытой table: на
// инсталляциях с AJAX-подгрузкой вкладок браузер терял инертность такой вложенной
// разметки, и лишняя строка просачивалась в живой DOM, сбивая нумерацию мест на +1.
var ESL_PLACE_ROW_COLUMNS = [
    { key: 'number' },
    { key: 'product_id', value: '' },
    { key: 'name', value: '' },
    { key: 'quantity', value: '1' },
    { key: 'price', value: '0' },
    { key: 'weight', value: '0' },
    { key: 'width', value: '0' },
    { key: 'length', value: '0' },
    { key: 'height', value: '0' },
    { key: 'delete' }
];

function eslBuildPlaceRow() {
    let tr = document.createElement('tr');

    ESL_PLACE_ROW_COLUMNS.forEach(function (column) {
        let td = document.createElement('td');
        td.className = 'column-' + column.key;

        if (column.key === 'delete') {
            let button = document.createElement('button');
            button.type = 'button';
            button.className = 'esl-delete_table_elem';
            // Подпись кнопки берём с уже существующей строки (если она есть), а не хардкодим -
            // так работает, даже если словарь ESHOP_LOGISTIC_HELPERS_TABLE_DELETE когда-нибудь
            // изменится.
            let existingButton = document.querySelector('.esl-delete_table_elem');
            button.title = existingButton ? existingButton.title : BX.message('ESHOP_LOGISTIC_UNLOADING_JS_DELETE');
            button.innerHTML = '&times;';
            td.appendChild(button);
        } else if (column.key === 'number') {
            let span = document.createElement('span');
            span.className = 'esl-place-number';
            td.appendChild(span);
        } else {
            let input = document.createElement('input');
            input.type = 'text';
            input.setAttribute('data-field', column.key);
            input.value = column.value;
            td.appendChild(input);
        }

        tr.appendChild(td);
    });

    return tr;
}

function eslAddPlaceRow(button) {
    let wrapper = button.closest('.esl-places__main');
    if (!wrapper) {
        return;
    }

    let table = wrapper.querySelector('.esl-places-table');
    let tbody = table && table.querySelector('tbody');
    if (!tbody) {
        return;
    }

    tbody.appendChild(eslBuildPlaceRow());
    eslPlacesRenumber(table);
}

function eslDeletePlaceRow(button) {
    let table = button.closest('.esl-places-table');
    let row = button.closest('tr');
    if (!table || !row) {
        return;
    }

    row.remove();
    eslPlacesRenumber(table);
}

BX.ready(function() {
    eslUnloadingWireVisibilityRules();

    document.addEventListener('click', function (e) {
        if (e.target.id === 'buttonModalUnloadAdd') {
            e.preventDefault();
            eslAddPlaceRow(e.target);
            return;
        }

        let deleteBtn = e.target.closest('.esl-delete_table_elem');
        if (deleteBtn) {
            e.preventDefault();
            eslDeletePlaceRow(deleteBtn);
        }
    });
});

// =============================================================================
// Проверка полей формы выгрузки перед отправкой.
// Валидатор только проверяет значения и ничего в них не меняет: запрос в API
// собирается из тех же данных, что и раньше (Unloading::defaultFieldApiCreate).
// Публичной спецификации форматов API нет, поэтому правила консервативные:
// - обязательны только поля, без которых сервер собирает неполный запрос (терминал
//   ПВЗ/отгрузки, адрес, контакты), а не всё, что помечено в форме;
// - формат проверяется только у заполненного поля и только там, где он однозначен
//   (e-mail, ИНН, КПП, индекс, ФИАС, паспорт РФ, габариты "Д*Ш*В", даты);
// - скрытые правилами видимости и отключённые поля не проверяются: они либо не
//   отправляются, либо берутся из настроек модуля.
// =============================================================================

// Обязательны всегда, когда поле есть на форме и видно. Код ПВЗ виден только для
// "Пункта самовывоза", улица/дом - только для "Курьера", код терминала отгрузки -
// только при "Сами привезём на терминал" (см. ESL_UNLOADING_VISIBILITY_RULES).
// "Адрес ПВЗ" в API не уходит (передаётся только код), квартира/офис - у частного дома
// их нет, поэтому оба поля не обязательны.
var ESL_UNL_REQUIRED = [
    'terminal-code',
    'receiver-region', 'receiver-city', 'receiver-street', 'receiver-house',
    'receiver-name', 'receiver-phone',
    'sender-name', 'sender-phone', 'sender-email',
    'sender-terminal',
    // Почта России: индекс обязателен (как в МойСклад, unloading.html.php).
    'delivery[location_to][address][index]'
];

// Адрес отправителя нужен API только при заборе груза ТК (pick_up == 1). У служб без
// выбора способа отгрузки (5POST, Почта России) поле "pick_up" на форме нет - адрес
// там не требуем, чтобы не заблокировать выгрузку, которая проходит сейчас.
var ESL_UNL_REQUIRED_ON_PICKUP = ['sender-region', 'sender-city', 'sender-street', 'sender-house'];

// Коды типа документа "паспорт гражданина РФ" (ПЭК/Деловые линии; '10' - старый код
// из настроек ПЭК, ESHOP_LOGISTIC_HELPERS_EXPORT_PECOM_1).
var ESL_UNL_RF_PASSPORT_TYPES = ['passport', '10'];

function eslUnlMsg(code, replace) {
    var text = BX.message('ESHOP_LOGISTIC_UNLOADING_VALIDATE_' + code) || code;
    Object.keys(replace || {}).forEach(function (key) {
        text = text.replace('#' + key + '#', replace[key]);
    });
    return text;
}

function eslUnlByName(form, name) {
    return form.querySelector('[name="' + name.replace(/"/g, '\\"') + '"]');
}

// Поле участвует в проверке, только если оно отправится с формой и видно в своей
// вкладке (неактивные вкладки Bitrix скрыты целиком, поэтому offsetParent не подходит).
function eslUnlIsActive(form, el) {
    if (!el || el.disabled || el.type === 'hidden' || el.readOnly) {
        return false;
    }
    var node = el;
    while (node && node !== form) {
        if (node.classList && node.classList.contains('adm-detail-content')) {
            return true;
        }
        if (node.hidden || (node.style && node.style.display === 'none')) {
            return false;
        }
        node = node.parentElement;
    }
    return true;
}

function eslUnlDigits(value) {
    return String(value).replace(/\D+/g, '');
}

function eslUnlIsNumber(value) {
    return /^\d+([.,]\d+)?$/.test(String(value).trim());
}

function eslUnlToday() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}

// Та же проверка, что у сервера (Unloading::normalizePlaceDimensions): три положительных
// числа через "*", "x", "х" или знак умножения (\u00d7).
function eslUnlIsDimensions(value) {
    var parts = String(value).trim().split(/\s*[*xхXХ\u00d7]\s*/);
    return parts.length === 3 && parts.every(function (part) {
        part = part.replace(',', '.');
        return /^\d+(\.\d+)?$/.test(part) && parseFloat(part) > 0;
    });
}

// Ошибка поля или null. name - имя поля формы, value - уже обрезанное значение.
function eslUnlCheckField(form, el) {
    var name = el.name;
    var value = String(el.value || '').trim();

    var required = ESL_UNL_REQUIRED.indexOf(name) !== -1;
    if (ESL_UNL_REQUIRED_ON_PICKUP.indexOf(name) !== -1) {
        var pickUp = eslUnlByName(form, 'pick_up');
        required = !!pickUp && pickUp.value === '1';
    }
    if (value === '') {
        return required ? eslUnlMsg('REQUIRED') : null;
    }

    // Места: products[N][поле]
    var place = name.match(/^products\[\d+\]\[(\w+)\]$/);
    if (place) {
        var field = place[1];
        if (field === 'quantity') {
            return /^\d+$/.test(value) && parseInt(value, 10) >= 1 ? null : eslUnlMsg('QUANTITY');
        }
        if (['price', 'weight', 'width', 'length', 'height'].indexOf(field) !== -1) {
            return eslUnlIsNumber(value) ? null : eslUnlMsg('NUMBER');
        }
        return null;
    }

    // Пустое наименование места выше не ловится (value === '' уже вернул null для
    // необязательных) - проверяется отдельно в eslUnloadingValidate.

    if (/(^|[-\[])phone\]?$/.test(name)) {
        var digits = eslUnlDigits(value);
        return /^[\d\s()+\-]+$/.test(value) && digits.length >= 10 && digits.length <= 15 ? null : eslUnlMsg('PHONE');
    }
    if (/(^|[-\[])email\]?$/.test(name)) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value) ? null : eslUnlMsg('EMAIL');
    }
    if (/\[inn\]$/.test(name)) {
        return /^(\d{10}|\d{12})$/.test(value) ? null : eslUnlMsg('INN');
    }
    if (/\[kpp\]$/.test(name)) {
        return /^\d{4}[\dA-Z]{2}\d{3}$/.test(value) ? null : eslUnlMsg('KPP');
    }
    if (/\[unp\]$/.test(name)) {
        return /^\d{9}$/.test(value) ? null : eslUnlMsg('UNP');
    }
    if (/\[bin\]$/.test(name)) {
        return /^\d{12}$/.test(value) ? null : eslUnlMsg('BIN');
    }
    if (name === 'delivery[location_to][address][index]') {
        return /^\d{6}$/.test(value) ? null : eslUnlMsg('INDEX');
    }
    if (name === 'delivery-location_to-city_fias') {
        return /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(value) ? null : eslUnlMsg('FIAS');
    }

    // Паспорт РФ: серия - 4 цифры, номер - 6 (пробелы допускаются, как в настройках:
    // "23 11", "126 177"). Для других документов формат не проверяем.
    var passport = name.match(/^(.+)\[(passport_series|series|passport_number|number)\]$/);
    if (passport) {
        var docType = eslUnlByName(form, passport[1] + '[document_type]');
        if (!docType || ESL_UNL_RF_PASSPORT_TYPES.indexOf(docType.value) === -1) {
            return null;
        }
        var isSeries = passport[2] === 'passport_series' || passport[2] === 'series';
        var need = isSeries ? 4 : 6;
        return /^[\d\s]+$/.test(value) && eslUnlDigits(value).length === need
            ? null : eslUnlMsg(isSeries ? 'PASSPORT_SERIES' : 'PASSPORT_NUMBER');
    }

    // Дата передачи/забора груза не может быть в прошлом; даты выдачи документа и
    // рождения - в будущем. Значение type=date всегда в формате ГГГГ-ММ-ДД.
    if (el.type === 'date') {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
            return eslUnlMsg('DATE');
        }
        if (/\[produce_date\]$|\[pick_up_data\]\[date\]$/.test(name) && value < eslUnlToday()) {
            return eslUnlMsg('DATE_PAST');
        }
        if (/\[(passport_date_of_issue|passport_date_of_birth)\]$|^sender\[identity\]\[date\]$/.test(name) && value > eslUnlToday()) {
            return eslUnlMsg('DATE_FUTURE');
        }
        return null;
    }

    // Интервал забора: "до" позже "с".
    if (el.type === 'time' && /\[time_to\]$/.test(name)) {
        var from = eslUnlByName(form, name.replace(/\[time_to\]$/, '[time_from]'));
        if (from && from.value && value <= from.value) {
            return eslUnlMsg('TIME_RANGE');
        }
        return null;
    }

    if (name === 'order[combine_places][dimensions]') {
        return eslUnlIsDimensions(value) ? null : eslUnlMsg('DIMENSIONS');
    }
    if (name === 'order[combine_places][weight]') {
        return eslUnlIsNumber(value) && parseFloat(value.replace(',', '.')) > 0 ? null : eslUnlMsg('WEIGHT');
    }
    if (name === 'delivery[delivery-custom-cost]') {
        return eslUnlIsNumber(value) ? null : eslUnlMsg('NUMBER');
    }

    // Количество доп. услуги (вкладка "Дополнительные услуги").
    if (/^complement\[/.test(name) && el.type === 'number') {
        var max = el.getAttribute('max');
        if (!/^\d+$/.test(value)) {
            return eslUnlMsg('INTEGER');
        }
        if (max !== null && max !== '' && parseInt(value, 10) > parseInt(max, 10)) {
            return eslUnlMsg('MAX', {MAX: max});
        }
        return null;
    }

    return null;
}

// Подпись поля для сводки ошибок.
function eslUnlFieldLabel(el) {
    var placeRow = el.closest('.esl-places-table tbody tr');
    if (placeRow) {
        var cell = el.closest('td');
        var th = el.closest('table').querySelectorAll('thead th')[cell.cellIndex];
        var column = th ? th.firstChild.textContent.trim() : el.getAttribute('data-field');
        return eslUnlMsg('PLACE', {N: placeRow.sectionRowIndex + 1}) + ': ' + column.toLowerCase();
    }
    var label = el.closest('tr, .esl-combine-places__field, .form-field_add');
    label = label && label.querySelector('.esl-unl-field__label, .esl-combine-places__label, .label');
    if (!label) {
        return el.name;
    }
    return label.textContent.trim();
}

function eslUnlClearError(el) {
    el.classList.remove('esl-unl-invalid');
    el.removeAttribute('aria-invalid');
    var box = el.closest('td, .esl-combine-places__field, .form-field_add');
    var note = box && box.querySelector(':scope > .esl-unl-field__error');
    if (note) {
        note.remove();
    }
}

function eslUnlShowError(el, message) {
    el.classList.add('esl-unl-invalid');
    el.setAttribute('aria-invalid', 'true');
    // В таблице мест подсказку под ячейкой не выводим (узкие колонки) - только рамка,
    // title и пункт в сводке над формой.
    if (el.closest('.esl-places-table')) {
        el.title = message;
        return;
    }
    var box = el.closest('td, .esl-combine-places__field, .form-field_add');
    if (box) {
        var note = document.createElement('div');
        note.className = 'esl-unl-field__error';
        note.textContent = message;
        box.appendChild(note);
    }
}

// Проверяет всю форму: подсвечивает поля, пишет сводку в .error-msg и открывает
// вкладку с первой ошибкой. Возвращает true, если ошибок нет.
function eslUnloadingValidate(form, silent) {
    var errors = [];
    form.querySelectorAll('input, select, textarea').forEach(function (el) {
        if (!el.name) {
            return;
        }
        eslUnlClearError(el);
        if (!eslUnlIsActive(form, el)) {
            return;
        }
        var message = eslUnlCheckField(form, el);
        // Наименование места пустым быть не может - без него ТК не примет место.
        if (!message && /^products\[\d+\]\[name\]$/.test(el.name) && String(el.value).trim() === '') {
            message = eslUnlMsg('REQUIRED');
        }
        if (message) {
            errors.push({el: el, message: message});
            // Подсветка "на лету": ошибку формата заполненного поля показываем сразу
            // (в том числе у значений, подставленных из заказа/настроек), а "заполните
            // поле" - только после того, как менеджер побывал в поле или нажал
            // "Выгрузить в ТК", чтобы не краснела вся форма при открытии.
            var state = form.eslValidation || {submitted: true, touched: {}};
            if (state.submitted || state.touched[el.name] || String(el.value).trim() !== '') {
                eslUnlShowError(el, message);
            }
        }
    });

    var box = form.getElementsByClassName('error-msg')[0];
    // При перепроверке "на лету" сводку обновляем, только если в ней сейчас наша
    // сводка проверки, а не ответ API об ошибке выгрузки.
    if (silent && !box.querySelector('.esl-error-box--validation')) {
        return errors.length === 0;
    }
    if (!errors.length) {
        box.innerHTML = '';
        return true;
    }

    box.innerHTML = '<div class="esl-error-box esl-error-box--validation"><div class="esl-error-box__title">'
        + BX.util.htmlspecialchars(eslUnlMsg('TITLE')) + '</div><ul class="esl-error-box__list">'
        + errors.map(function (error) {
            return '<li>' + BX.util.htmlspecialchars(eslUnlFieldLabel(error.el) + ': ' + error.message) + '</li>';
        }).join('') + '</ul></div>';

    if (silent) {
        return false;
    }

    var first = errors[0].el;
    var tab = first.closest('.adm-detail-content');
    if (tab && window.tabControl && typeof window.tabControl.SelectTab === 'function') {
        window.tabControl.SelectTab(tab.id);
    }
    setTimeout(function () {
        first.focus();
    }, 0);
    box.scrollIntoView({block: 'nearest'});
    return false;
}

// Проверка в реальном времени: поле проверяется при уходе из него и при изменении,
// а пока у поля висит ошибка - на каждом вводе, чтобы подсветка снималась сразу после
// исправления. Перепроверяется вся форма - так зависимые поля (время "с"/"до", адрес при
// смене способа отгрузки) обновляются вместе, а скрывшиеся поля теряют подсветку.
// Обработчики правил видимости висят на самих полях и срабатывают раньше этого
// (всплытие до формы), поэтому проверка видит уже актуальную видимость.
function eslUnloadingWireValidation(form) {
    form.eslValidation = {submitted: false, touched: {}};

    function touch(event) {
        var el = event.target;
        if (el && el.name) {
            form.eslValidation.touched[el.name] = true;
        }
        eslUnloadingValidate(form, true);
    }

    form.addEventListener('focusout', touch);
    form.addEventListener('change', touch);
    form.addEventListener('input', function (event) {
        var el = event.target;
        if (form.eslValidation.submitted || (el && el.classList.contains('esl-unl-invalid'))) {
            eslUnloadingValidate(form, true);
        }
    });

    // Значения, подставленные из заказа и настроек, проверяются сразу при открытии
    // формы (видны только ошибки формата, пустые обязательные поля не подсвечиваются).
    BX.ready(function () {
        eslUnloadingValidate(form, true);
    });
}

/** Снять блокировку кнопки "Сохранить", которую ставит ядро (BX.adminPanel.showWait) при
 * клике. Ядро блокирует кнопку отложенно (BX.defer - setTimeout 10 мс), поэтому при отмене
 * отправки в обработчике submit (ошибка проверки полей) прямой вызов closeWait() срабатывает
 * раньше блокировки и кнопка остаётся заблокированной. Снимаем позже блокировки ядра.
 */
function eslReleaseSaveButton() {
    if (!window.BX || !BX.adminPanel || !BX.adminPanel.closeWait) {
        return;
    }
    setTimeout(function() {
        BX.adminPanel.closeWait();
    }, 50);
}

function ajaxFormEsl(obForm, link) {
    BX.bind(obForm, 'submit', BX.proxy(function(e) {
        BX.PreventDefault(e);
        obForm.getElementsByClassName('error-msg')[0].innerHTML = '';

        if (obForm.eslValidation) {
            obForm.eslValidation.submitted = true;
        }
        if (!eslUnloadingValidate(obForm)) {
            eslReleaseSaveButton();
            return;
        }

        let xhr = new XMLHttpRequest();
        xhr.open('POST', link);

        xhr.onload = function() {
            if (xhr.status !== 200) {
                alert(BX.message('ESHOP_LOGISTIC_UNLOADING_JS_HTTP_ERROR').replace('#STATUS#', xhr.status).replace('#TEXT#', xhr.statusText));
            } else {
                const json = JSON.parse(xhr.responseText);
                // Bitrix оборачивает ЛЮБОЙ return экшна в {status:"success", data:<результат>},
                // если сам контроллер не вызвал addError() - а unloadingFormAction() для бизнес-
                // ошибок (отказ API в выгрузке) просто возвращает ['success'=>false,'errors'=>...],
                // не вызывая addError(). Поэтому json.status тут ВСЕГДА "success", даже когда
                // выгрузка реально не удалась - проверять нужно вложенный json.data.success.
                // json.status !== 'success' остаётся для framework-уровня (нет доступа, неверный
                // csrf-токен и т.п. - там ошибки лежат в json.errors, а не в json.data).
                const payload = json.data || {};
                const isSuccess = json.status === 'success' && payload.success === true;

                if (!isSuccess) {
                    let errorList = getPropVal(json.status === 'success' ? payload.errors : json.errors);

                    // Общее текстовое описание сбоя запроса от API (например "Данные не
                    // получены") - отдельно от errors (поле-специфичных ошибок), показываем
                    // заголовком блока, если оно есть и не дублирует уже показанный текст.
                    let title = (json.status === 'success' && payload.http_status_message && errorList.indexOf(payload.http_status_message) === -1)
                        ? payload.http_status_message
                        : '';

                    // Один блок вместо стопки отдельных карточек на каждую ошибку - при
                    // нескольких поле-специфичных ошибках (например по всем незаполненным
                    // адресным полям) список читается компактнее, чем N одинаковых плашек.
                    let html = '<div class="esl-error-box">';
                    if (title) {
                        html += '<div class="esl-error-box__title">' + BX.util.htmlspecialchars(String(title)) + '</div>';
                    }
                    if (errorList.length) {
                        html += '<ul class="esl-error-box__list">' + errorList.map(function (message) {
                            return '<li>' + BX.util.htmlspecialchars(String(message)) + '</li>';
                        }).join('') + '</ul>';
                    } else if (!title) {
                        html += '<div class="esl-error-box__title">' + BX.util.htmlspecialchars(BX.message('ESHOP_LOGISTIC_UNLOADING_JS_EXPORT_ERROR')) + '</div>';
                    }
                    html += '</div>';

                    obForm.getElementsByClassName('error-msg')[0].innerHTML = html;
                } else {
                    window.location = window.location.href+'&UNLOADING_SAVED=true';
                }
            }
            BX.adminPanel.closeWait();
        };

        xhr.onerror = function() {
            alert(BX.message('ESHOP_LOGISTIC_UNLOADING_JS_REQUEST_FAILED'));
            eslReleaseSaveButton();
        };

        xhr.send(new FormData(obForm));
    }, obForm, link));
}

// Инициализация формы выгрузки (lib/view/unloading/form.php): подключает ajax-сохранение
// и переименовывает стандартные кнопки Bitrix: "Сохранить" -> "Выгрузить в ТК" (по ней заказ
// уходит в ТК), "Отмена" - её подпись не отражает, что
// кнопка всегда уводит к заказу (back_url) без сохранения, поэтому подпись переопределяем,
// не трогая поведение самой кнопки.
// Скрывает служебное свойство заказа "EShopLogistic данные для выгрузки" (сырой JSON
// ESHOPLOGISTIC_SHIPPING_METHODS) из таблицы свойств на странице заказа Bitrix -
// вызывается на sale_order_view.php/sale_order_edit.php (см. AddHeadString в
// OrderDetailAdminContextMenuShow, unloading.php). На других страницах, где подключён
// этот файл (например, форма выгрузки), совпадающих <td> нет - вызов безопасен.
BX.ready(function () {
    var propName = BX.message('ESHOP_LOGISTIC_UNLOADING_JS_METHODS_PROP_NAME');
    if (!propName) {
        return;
    }
    document.querySelectorAll('td').forEach(function (td) {
        if (td.childElementCount === 0 && td.textContent.trim().indexOf(propName) === 0) {
            var row = td.closest('tr');
            if (row) {
                row.style.display = 'none';
            }
        }
    });
});

function eslUnloadingFormInit(formId, actionUrl) {
    var form = document.getElementById(formId);
    eslUnloadingBuildCards(form);
    eslUnloadingWireValidation(form);
    ajaxFormEsl(form, actionUrl);

    BX.ready(function () {
        // "Сохранить" на этой форме отправляет заказ в ТК - подпись должна это говорить
        // (.adm-btn-save - сама кнопка, а не одноимённый hidden save=Y публичного режима)
        var saveBtn = form.querySelector('input[name="save"].adm-btn-save');
        if (saveBtn) {
            saveBtn.value = BX.message('ESHOP_LOGISTIC_UNLOADING_SUBMIT_BTN');
            saveBtn.title = BX.message('ESHOP_LOGISTIC_UNLOADING_SUBMIT_BTN');
            saveBtn.classList.add('esl-unl-btn-primary');
        }
        var cancelBtn = form.querySelector('input[name="cancel"]');
        if (cancelBtn) {
            cancelBtn.value = BX.message('ESHOP_LOGISTIC_UNLOADING_BACK_BTN');
            cancelBtn.classList.add('esl-unl-btn-secondary');
        }
    });
}

function getPropVal(o, result = []) {
    for (let k in o) {
        if (o.hasOwnProperty(k)) {
            if (typeof o[k] === 'object') {
                getPropVal(o[k], result)
            } else {
                result.push(o[k])
            }
        }
    }

    return result
}