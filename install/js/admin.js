// Условная видимость полей на форме выгрузки заказа — портировано из МойСклад
// (assets/js/script.js: displayForm/displayFormInitVisible). Контроллер (select/
// чекбокс) хранит значение, при совпадении с которым перечисленные поля показываются,
// иначе скрываются. Поля адресуются по name (как в остальном модуле).
var ESL_UNLOADING_VISIBILITY_RULES = [
    // "Курьер" (door) — доставка по адресу, код/адрес ПВЗ не нужны;
    // "Пункт выдачи" (terminal) — нужен код и адрес терминала/ПВЗ.
    { controller: 'delivery_type', values: ['terminal'], targets: ['terminal-code', 'terminal-address'] },
    // Улица/дом/квартира получателя имеют смысл только при доставке курьером до двери.
    // "delivery[location_to][comment]" рендерится только для Байкал Сервиса (см.
    // exportfileds.php) — на других ТК этого поля в форме просто нет, скрывать нечего.
    { controller: 'delivery_type', values: ['door'], targets: ['receiver-street', 'receiver-house', 'receiver-room', 'delivery[location_to][comment]', 'receiver-district'] },
    // Габариты/вес итогового места имеют смысл только если места объединяются в одно.
    { controller: 'order[combine_places][apply]', values: ['1'], targets: ['order[combine_places][dimensions]', 'order[combine_places][weight]'] },
    // "Сами привезём на терминал" (0) — нужен код терминала отгрузки (см. unloading.php:
    // pick_up==0 -> delivery.location_from.terminal, обязательно по контракту API);
    // "Груз заберёт ТК" (1) — нужен адрес отправителя (pick_up==1 -> ...location_from.address).
    { controller: 'pick_up', values: ['0'], targets: ['sender-terminal'] },
    { controller: 'pick_up', values: ['1'], targets: ['sender-region', 'sender-city', 'sender-street', 'sender-house', 'sender-room'] },
    // ПЭК: отправитель-физлицо (3) — документ и собственные ФИО, юрлицо/ИП (1/2) —
    // наименование и ИНН организации (WP 3.2.10). disable — скрытое поле не отправляется.
    { controller: 'sender[identity][type]', values: ['3'], targets: ['sender[identity][document_type]', 'sender[identity][series]', 'sender[identity][number]', 'sender[identity][date]', 'sender[name]', 'sender[last_name]', 'sender[patronymic]'], carrier: 'pecom', disable: true },
    { controller: 'sender[identity][type]', values: ['1', '2'], targets: ['sender[requisites][name]', 'sender[requisites][inn]'], carrier: 'pecom', disable: true },
    // ПЭК: получатель-физлицо (3) — фамилия и выдача по СМС (документ — только без
    // выдачи по СМС, см. eslUnloadingApplyPecomDocuments), юрлицо/ИП (1/2) — наименование
    // компании и ИНН (как в WP 3.2.06). Поле "receiver[identity][type]" под тем же именем
    // есть и у Байкал Сервиса, но с другим словарём значений — поэтому правила привязаны
    // к carrier. disable — скрытое поле не отправляется с формой.
    { controller: 'receiver[identity][type]', values: ['3'], targets: ['receiver[last_name]', 'delivery[simplified_issuance]'], carrier: 'pecom', disable: true },
    { controller: 'receiver[identity][type]', values: ['1', '2'], targets: ['receiver[company]', 'receiver[requisites][inn]'], carrier: 'pecom', disable: true },
    // Байкал Сервис, получатель — см. eslUnloadingApplyBaikalReceiver(): коды ОПФ приходят
    // из справочника API, поэтому фиксированный список values здесь не подходит.
    // disable — скрытые поля не уходят в запрос (как в МС и WP 3.2.15: физлицу не нужны
    // ОПФ/наименование/реквизиты, юрлицу — серия и номер документа).
    { controller: 'sender[legal]', values: ['1'], targets: ['sender[company]', 'sender[identity][type]', 'sender[requisites][inn]', 'sender[requisites][kpp]'], carrier: 'baikal', disable: true },
    { controller: 'sender[legal]', values: ['2'], targets: ['sender[identity][series]', 'sender[identity][number]'], carrier: 'baikal', disable: true },
    // "Взять за доставку" (сумма к получению) имеет смысл только если включена
    // "Взять оплату с получателя за доставку" — оба поля рендерятся в группе "delivery"
    // с одинаковыми именами у всех ТК, использующих этот блок (см. exportfileds.php).
    // Деловые линии (WP 3.2.08): физлицо (1) — документ получателя, ИП/юрлицо (2/3) — ИНН,
    // юрлицо — ещё и ОПФ получателя.
    { controller: 'receiver[legal]', values: ['1'], targets: ['receiver[identity][document_type]', 'receiver[identity][passport_series]', 'receiver[identity][passport_number]'], carrier: 'delline', disable: true },
    { controller: 'receiver[legal]', values: ['2', '3'], targets: ['receiver[requisites][inn]'], carrier: 'delline', disable: true },
    { controller: 'receiver[legal]', values: ['3'], targets: ['receiver[identity][type]'], carrier: 'delline', disable: true },
    { controller: 'payment_type', values: ['already_paid'], targets: ['delivery[take_payment]'] }
];

// Значение скрытого поля "delivery_id" (см. lib/view/unloading/form.php) — код текущей
// ТК формы. Правило с rule.carrier применяется только на форме этой ТК: несколько служб
// используют одинаковые имена полей ("receiver[identity][type]" и у ПЭК, и у Байкал
// Сервиса) с разными словарями значений — без этой проверки правило одной ТК может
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
    // подходящий контейнер — <tr> для обычных полей формы или .esl-combine-places__field.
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

// Байкал Сервис: физлицо (код 1) указывает паспорт, организация/ИП — ИНН, КПП — все,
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

// Карточки формы выгрузки — тот же вид, что у страницы настроек модуля (settings.js:
// buildSettingsCards). В разметке (lib/view/unloading/form.php) карточку открывает строка
// tr.esl-card-heading; она и все строки до следующего заголовка переносятся в карточку.
// Переносятся сами <tr> с исходными полями — имена, значения и обработчики сохраняются,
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

// Строка "подпись | поле" -> подпись над полем (как на странице настроек), чекбокс —
// строка-переключатель, textarea и строки в одну ячейку — на всю ширину карточки.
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
    // Звёздочку обязательного поля — после подписи, а не перед ней.
    var required = label.querySelector('.required');
    if (required) {
        label.appendChild(required);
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

// Таблица мест (вкладка "Места") — портировано из wp-content/plugins/eshoplogisticru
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
    // (её предок — tbody внешней table.adm-detail-content-table), из-за чего нумерация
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

// Колонки новой строки и их значения по умолчанию — держим в соответствии с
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

function ajaxFormEsl(obForm, link) {
    BX.bind(obForm, 'submit', BX.proxy(function(e) {
        BX.PreventDefault(e);
        obForm.getElementsByClassName('error-msg')[0].innerHTML = '';

        let xhr = new XMLHttpRequest();
        xhr.open('POST', link);

        xhr.onload = function() {
            if (xhr.status !== 200) {
                alert(BX.message('ESHOP_LOGISTIC_UNLOADING_JS_HTTP_ERROR').replace('#STATUS#', xhr.status).replace('#TEXT#', xhr.statusText));
            } else {
                const json = JSON.parse(xhr.responseText);
                // Bitrix оборачивает ЛЮБОЙ return экшна в {status:"success", data:<результат>},
                // если сам контроллер не вызвал addError() — а unloadingFormAction() для бизнес-
                // ошибок (отказ API в выгрузке) просто возвращает ['success'=>false,'errors'=>...],
                // не вызывая addError(). Поэтому json.status тут ВСЕГДА "success", даже когда
                // выгрузка реально не удалась — проверять нужно вложенный json.data.success.
                // json.status !== 'success' остаётся для framework-уровня (нет доступа, неверный
                // csrf-токен и т.п. — там ошибки лежат в json.errors, а не в json.data).
                const payload = json.data || {};
                const isSuccess = json.status === 'success' && payload.success === true;

                if (!isSuccess) {
                    let errorList = getPropVal(json.status === 'success' ? payload.errors : json.errors);

                    // Общее текстовое описание сбоя запроса от API (например "Данные не
                    // получены") — отдельно от errors (поле-специфичных ошибок), показываем
                    // заголовком блока, если оно есть и не дублирует уже показанный текст.
                    let title = (json.status === 'success' && payload.http_status_message && errorList.indexOf(payload.http_status_message) === -1)
                        ? payload.http_status_message
                        : '';

                    // Один блок вместо стопки отдельных карточек на каждую ошибку — при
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
    ajaxFormEsl(form, actionUrl);

    BX.ready(function () {
        // "Сохранить" на этой форме отправляет заказ в ТК — подпись должна это говорить
        // (.adm-btn-save — сама кнопка, а не одноимённый hidden save=Y публичного режима)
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