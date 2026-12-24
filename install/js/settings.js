function saveStatusForm() {
    var inputSave = document.getElementsByName("status-form")[0];

    if (!inputSave)
        return false;

    var form = sortable('.sortable', 'serialize');
    var length = form.length - 1,
        element = null,
        elementParent,
        elementParentName,
        elementLength,
        elementItems,
        result = {};

    for (var i = 0; i <= length; i++) {
        var item, itemName, itemDesc;

        element = form[i];
        elementParent = element.container.node;
        elementParentName = elementParent.getAttribute("name");
        elementItems = element.items;
        elementLength = elementItems.length;
        result[elementParentName] = [];

        for (var j = 0; j < elementLength; j++) {
            item = elementItems[j].node;
            itemName = item.getAttribute("name");
            itemDesc = item.getAttribute("data-desc");
            result[elementParentName][j] = {'name': itemName, 'desc': itemDesc};
        }
    }

    inputSave.value = JSON.stringify(result);
}

function getStatusContainers() {
    return Array.prototype.slice.call(document.querySelectorAll('.sortable'));
}

function getManagedContainers() {
    return Array.prototype.slice.call(document.querySelectorAll('.sortable, .sortable-copy'));
}

function getFixedSourceContainers() {
    return Array.prototype.slice.call(document.querySelectorAll('.sortable-copy'));
}

function getStatusItems(container) {
    return Array.prototype.slice.call(container.children).filter(function (item) {
        return item.tagName === 'LI';
    });
}

var draggedStatusName = '';
var draggedSourceContainer = null;
var draggedItem = null;

function setDropZonesState(isActive) {
    var containers = getStatusContainers();

    for (var i = 0; i < containers.length; i++) {
        containers[i].classList.toggle('esl-drop-zone-ready', isActive);
    }
}

function clearActiveDropZones() {
    var containers = getStatusContainers();

    for (var i = 0; i < containers.length; i++) {
        containers[i].classList.remove('esl-drop-zone-hover');
    }
}

function updateDropZoneHover(container) {
    clearActiveDropZones();

    if (!container || isDropBlocked(container)) {
        return;
    }

    if (container.classList.contains('sortable')) {
        container.classList.add('esl-drop-zone-hover');
    }
}

function resetDragState() {
    draggedStatusName = '';
    draggedSourceContainer = null;
    draggedItem = null;
    document.body.classList.remove('esl-status-dragging');
    setDropZonesState(false);
    clearActiveDropZones();
}

function rememberDraggedItem(event) {
    var target = event.target.closest('li');

    if (!target) {
        return;
    }

    draggedItem = target;
    draggedStatusName = target.getAttribute('name') || '';
    draggedSourceContainer = target.parentElement;
    document.body.classList.add('esl-status-dragging');
    setDropZonesState(true);
}

function hasDuplicateInContainer(container, statusName) {
    var items;

    if (!container || !statusName) {
        return false;
    }

    items = getStatusItems(container).filter(function (item) {
        return item.getAttribute('name') === statusName && item !== draggedItem;
    });

    return items.length > 0;
}

function isDropBlocked(container) {
    if (!container) {
        return false;
    }

    if (container.classList.contains('sortable-copy')) {
        return true;
    }

    if (!container.classList.contains('sortable')) {
        return false;
    }

    if (!draggedStatusName) {
        return false;
    }

    if (container === draggedSourceContainer) {
        return false;
    }

    return hasDuplicateInContainer(container, draggedStatusName);
}

function blockInvalidDrop(event) {
    var container = event.currentTarget;

    updateDropZoneHover(container);

    if (!isDropBlocked(container)) {
        return;
    }

    if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'none';
    }

    event.stopImmediatePropagation();
}

function preventInvalidDrop(event) {
    var container = event.currentTarget;

    if (!isDropBlocked(container)) {
        return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();
}

function handleDropZoneLeave(event) {
    var relatedTarget = event.relatedTarget;
    var container = event.currentTarget;

    if (relatedTarget && container.contains(relatedTarget)) {
        return;
    }

    container.classList.remove('esl-drop-zone-hover');
}

function createDeleteButton() {
    var button = document.createElement('button');

    button.type = 'button';
    button.className = 'sortable-delete';
    button.title = BX.message('ESHOP_LOGISTIC_SETTINGS_STATUS_REMOVE');
    button.setAttribute('aria-label', button.title);
    button.textContent = '\u00d7';
    button.addEventListener('click', function () {
        sortableDelete(button);
    });

    return button;
}

function syncItemControls(container) {
    var items = getStatusItems(container);
    var isTargetContainer = container.classList.contains('sortable');

    for (var i = 0; i < items.length; i++) {
        var item = items[i];
        var deleteButton = item.querySelector('.sortable-delete');

        if (isTargetContainer) {
            if (!deleteButton) {
                item.appendChild(createDeleteButton());
            }
        } else if (deleteButton) {
            deleteButton.remove();
        }
    }
}

function syncAllItemControls() {
    var containers = getManagedContainers();

    for (var i = 0; i < containers.length; i++) {
        syncItemControls(containers[i]);
    }
}

function removeDuplicateStatuses(preferredItem) {
    var containers = getStatusContainers();

    for (var i = 0; i < containers.length; i++) {
        var items = getStatusItems(containers[i]);
        var usedNames = {};
        var preferredName = '';
        var preferredContainer = null;

        if (preferredItem) {
            preferredName = preferredItem.getAttribute('name') || '';
            preferredContainer = preferredItem.parentElement;
        }

        for (var j = 0; j < items.length; j++) {
            var item = items[j];
            var statusName = item.getAttribute('name');

            if (!statusName) {
                continue;
            }

            if (preferredItem && containers[i] === preferredContainer && statusName === preferredName) {
                if (item !== preferredItem) {
                    item.remove();
                }
                usedNames[statusName] = preferredItem;
                continue;
            }

            if (usedNames[statusName]) {
                item.remove();
                continue;
            }

            usedNames[statusName] = item;
        }
    }
}

function syncStatusForm(preferredItem) {
    removeDuplicateStatuses(preferredItem || null);
    syncAllItemControls();
    saveStatusForm();
}

function sortableDelete(el) {
    var li = el.closest('li');

    if (li) {
        li.remove();
        syncStatusForm();
    }
}

function handleSortUpdate(event) {
    var currentItem = event && event.detail ? event.detail.item : null;
    var preferredItem = null;

    if (currentItem && currentItem.parentElement && currentItem.parentElement.classList.contains('sortable')) {
        preferredItem = currentItem;
    }

    syncStatusForm(preferredItem);
}

// Подсказка "?" стоит внутри <label> поля: клик по ней (и по тексту подсказки со
// ссылкой) переключал бы галку. Гасим действие label, ссылку в подсказке не трогаем.
document.addEventListener('click', function (event) {
    var target = event.target;
    if (target && target.closest && target.closest('.esl-hint') && !target.closest('a')) {
        event.preventDefault();
    }
}, true);

BX.ready(function () {
    var managedContainers;
    var fixedSourceContainers;

    sortable('.sortable', {
        connectWith: 'js-connected',
        dropTargetContainerClass: 'esl-drop-target-active',
        placeholderClass: 'esl-sortable-placeholder'
    });
    sortable('.sortable-copy', {
        copy: true,
        connectWith: 'js-connected'
    });

    managedContainers = getManagedContainers();
    fixedSourceContainers = getFixedSourceContainers();

    for (var i = 0; i < managedContainers.length; i++) {
        managedContainers[i].addEventListener('dragstart', rememberDraggedItem, true);
        managedContainers[i].addEventListener('dragend', resetDragState, true);
        managedContainers[i].addEventListener('dragover', blockInvalidDrop, true);
        managedContainers[i].addEventListener('dragenter', blockInvalidDrop, true);
        managedContainers[i].addEventListener('dragleave', handleDropZoneLeave, true);
        managedContainers[i].addEventListener('drop', preventInvalidDrop, true);
        managedContainers[i].addEventListener('sortupdate', handleSortUpdate);
    }

    for (var j = 0; j < fixedSourceContainers.length; j++) {
        fixedSourceContainers[j].addEventListener('dragenter', blockInvalidDrop, true);
    }

    syncAllItemControls();
    syncStatusForm();
});

BX.ready(function () {
    document.querySelectorAll('#edit table.edit-table, #unloading table.edit-table').forEach(initSettingsTable);
});

function initSettingsTable(table) {
    relocateInlineButtons(table);
    convertTimeFields(table);
    convertDateFields(table);

    buildCarrierTabs(table);
    wireFreightSearch(table);
    var sections = buildSettingsCards(table);

    wireToolbar(table, sections);
    wireVisibilityRules(table);
}

// Настройки модуля рендерятся через __AdmSettingsDrawList (bitrix/modules/main/admin/settings.php),
// который умеет только text/checkbox/selectbox/... - нативного type=time там нет. Поля времени
// заявлены как обычный "text" (см. options.php), здесь донастраиваем их в реальный time-picker.
var ESL_TIME_FIELDS = ['sender-time-from-delline', 'sender-time-to-delline'];

function convertTimeFields(table) {
    ESL_TIME_FIELDS.forEach(function (name) {
        var input = table.querySelector('input[name="' + name + '"]');
        if (input && input.type !== 'time') {
            input.type = 'time';
        }
    });
}

var ESL_DATE_FIELDS = ['sender-identity-date-pecom'];

function convertDateFields(table) {
    ESL_DATE_FIELDS.forEach(function (name) {
        var input = table.querySelector('input[name="' + name + '"]');
        if (input && input.type !== 'date') {
            input.type = 'date';
        }
    });
}

// Условная видимость полей - портировано из МойСклад (Iframe.php:
// visible_by_params_parent). Контроллер (чекбокс/селект) хранит значение, при
// совпадении с которым перечисленные поля показываются, иначе скрываются. Поля
// адресуются по name, как и везде в этом файле (совпадает с ключом настройки).
var ESL_VISIBILITY_RULES = [
    // ПЭК: физлицо (3) - документ и ФИО, юрлицо/ИП (1/2) - реквизиты организации (WP 3.2.10).
    { controller: 'sender-org-type-pecom', values: ['3'], targets: [
        'sender-identity-type-pecom', 'sender-identity-series-pecom', 'sender-identity-number-pecom',
        'sender-identity-date-pecom', 'sender-identity-first-name-pecom', 'sender-identity-last-name-pecom',
        'sender-identity-patronymic-pecom'
    ] },
    { controller: 'sender-org-type-pecom', values: ['1', '2'], targets: ['sender-requisites-name-pecom', 'sender-requisites-inn-pecom'] },
    // Байкал Сервис: юрлицо -> реквизиты организации, физлицо -> серия/номер
    // документа (см. Iframe.php:1871-1945, группы sender-org-baikal / sender-identity-baikal).
    { controller: 'sender-type-baikal', values: ['1'], targets: ['sender-org-form-baikal', 'sender-company-baikal', 'sender-inn-baikal', 'sender-kpp-baikal'] },
    { controller: 'sender-type-baikal', values: ['2'], targets: ['sender-identity-series-baikal', 'sender-identity-number-baikal'] },
    // Ключ widget (и ключи для доп. сайтов) нужен только корзинному виджету.
    // Блок доп. сайтов - 'note' без единого name (widget_key_site[<SITE_ID>]),
    // поэтому адресуется классом обёртки (см. eslWidgetKeySitesField в options.php).
    { controller: 'frame_lib', values: ['1'], targets: ['widget_key', '.esl-sitekeys-wrap'] },
    // Наличие на складах (Helpers\StoreStock): параметры нужны только при включённой проверке.
    { controller: 'stock_check', values: ['1'], targets: ['stock_check_mode', 'stock_check_reserve', '.esl-stockstores-wrap'] }
];

function eslApplyCarrierVisibility(table) {
    table.querySelectorAll('[name^="combine-places-apply-"], [name^="payment_type-"]').forEach(function (field) {
        var targets = field.type === 'checkbox'
            ? ['dimensions', 'weight'].map(function (suffix) { return field.name.replace('-apply-', '-' + suffix + '-'); })
            : [field.name.replace('payment_type-', 'take-payment-default-')];
        targets.forEach(function (name) {
            var target = table.querySelector('[name="' + name + '"]');
            if (target) {
                target.closest('tr').hidden = field.type === 'checkbox' ? !field.checked : field.value !== 'already_paid';
            }
        });
    });
}

function eslControllerValue(el) {
    if (!el) {
        return null;
    }
    return el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value;
}

function eslApplyVisibilityRules(table) {
    ESL_VISIBILITY_RULES.forEach(function (rule) {
        var controller = table.querySelector('[name="' + rule.controller + '"]');
        if (!controller) {
            return;
        }
        var visible = rule.values.indexOf(eslControllerValue(controller)) !== -1;
        rule.targets.forEach(function (targetName) {
            var target = table.querySelector(targetName.charAt(0) === '.' ? targetName : '[name="' + targetName + '"]');
            var row = target && target.closest('tr');
            if (row) {
                row.hidden = !visible;
            }
        });
    });
}

function wireVisibilityRules(table) {
    table.addEventListener('change', function (event) {
        var name = event.target.name || '';
        if (ESL_VISIBILITY_RULES.some(function (rule) { return rule.controller === name; })) {
            eslApplyVisibilityRules(table);
        }
        if (name.indexOf('combine-places-apply-') === 0 || name.indexOf('payment_type-') === 0) {
            eslApplyCarrierVisibility(table);
        }
    });
    eslApplyVisibilityRules(table);
    eslApplyCarrierVisibility(table);
}

// Кнопки вида "Поиск терминала" рендерятся options.php отдельной строкой (см.
// __AdmSettingsDrawRow - у 'note'-элементов нет своей ячейки-лейбла, только
// colspan=2), но по смыслу относятся к полю в предыдущей строке - переносим их
// в ячейку с инпутом, чтобы они стояли рядом, а не отдельным блоком снизу.
function relocateInlineButtons(table) {
    Array.prototype.slice.call(table.querySelectorAll('.esl-inline-btn')).forEach(function (btn) {
        var noteRow = btn.closest('tr');
        var targetRow = noteRow && noteRow.previousElementSibling;
        var targetCell = targetRow && targetRow.cells && targetRow.cells[1];
        if (!noteRow || !targetCell) {
            return;
        }
        targetCell.appendChild(btn);
        noteRow.parentNode.removeChild(noteRow);
    });
}

function wireFreightSearch(table) {
    table.querySelectorAll('.esl-freight-search').forEach(function (button) {
        var target = table.querySelector('[name="' + button.dataset.target + '"]');
        if (!target) {
            return;
        }

        var picker = document.createElement('div');
        picker.className = 'esl-freight-picker';
        picker.hidden = true;
        var row = document.createElement('div');
        row.className = 'esl-freight-picker__row';
        var query = document.createElement('input');
        query.type = 'search';
        query.className = 'esl-freight-picker__query';
        query.setAttribute('aria-label', BX.message('ESHOP_LOGISTIC_SETTINGS_FREIGHT_QUERY'));
        query.placeholder = BX.message('ESHOP_LOGISTIC_SETTINGS_FREIGHT_QUERY');
        var submit = document.createElement('button');
        submit.type = 'button';
        submit.className = 'esl-freight-picker__submit';
        submit.textContent = button.textContent;
        var results = document.createElement('div');
        results.className = 'esl-freight-picker__results';
        results.setAttribute('aria-live', 'polite');
        row.append(query, submit);
        picker.append(row, results);
        button.parentNode.appendChild(picker);
        button.setAttribute('aria-expanded', 'false');

        button.addEventListener('click', function () {
            picker.hidden = !picker.hidden;
            button.setAttribute('aria-expanded', String(!picker.hidden));
            if (!picker.hidden) {
                query.focus();
            }
        });

        function search() {
            if (!query.value.trim() || submit.disabled) {
                return;
            }
            submit.disabled = true;
            results.textContent = BX.message('ESHOP_LOGISTIC_SETTINGS_SENDER_CITIES_SEARCHING');
            BX.ajax.runAction('eshoplogistic:delivery.api.AjaxHandler.searchFreight', {
                data: { service: button.dataset.service, query: query.value }
            }).then(function (response) {
                submit.disabled = false;
                results.textContent = response.data.length ? '' : BX.message('ESHOP_LOGISTIC_SETTINGS_FREIGHT_EMPTY');
                response.data.forEach(function (entry) {
                    var item = document.createElement('button');
                    item.type = 'button';
                    item.className = 'esl-freight-picker__item';
                    item.textContent = entry.name;
                    item.addEventListener('click', function () {
                        target.value = entry.code;
                        picker.hidden = true;
                        button.setAttribute('aria-expanded', 'false');
                        target.focus();
                    });
                    results.appendChild(item);
                });
            }, function () {
                submit.disabled = false;
                results.textContent = BX.message('ESHOP_LOGISTIC_SETTINGS_FREIGHT_ERROR');
            });
        }
        submit.addEventListener('click', search);
        query.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                search();
            }
        });
    });
}

function buildCarrierTabs(table) {
    var startMarker = table.querySelector('#esl-carriers-boundary-start');
    var endMarker = table.querySelector('#esl-carriers-boundary-end');
    if (!startMarker || !endMarker) {
        return;
    }
    var startRow = startMarker.closest('tr');
    var endRow = endMarker.closest('tr');
    var tabsRow = document.createElement('tr');
    var cell = tabsRow.insertCell();
    cell.colSpan = 2;
    var layout = document.createElement('div');
    layout.className = 'esl-carrier-layout';
    var navigation = document.createElement('div');
    navigation.className = 'esl-carrier-tabs';
    navigation.setAttribute('role', 'tablist');
    navigation.setAttribute('aria-orientation', 'vertical');
    navigation.setAttribute('aria-labelledby', 'esl-carriers-title');
    var panels = document.createElement('div');
    layout.append(navigation, panels);
    cell.appendChild(layout);

    var groups = [];
    var fields;
    var row = startRow.nextElementSibling;
    while (row && row !== endRow) {
        var next = row.nextElementSibling;
        var marker = row.querySelector('.esl-carrier-heading');
        if (marker) {
            var label = marker.textContent;
            var id = 'esl-carrier-' + marker.dataset.eslService;
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'esl-carrier-tab';
            button.id = id + '-tab';
            button.setAttribute('role', 'tab');
            button.setAttribute('aria-controls', id);
            button.textContent = label;
            navigation.appendChild(button);

            var panel = document.createElement('section');
            panel.id = id;
            panel.setAttribute('role', 'tabpanel');
            panel.setAttribute('aria-labelledby', button.id);
            var heading = document.createElement('h3');
            heading.textContent = label;
            var fieldTable = document.createElement('table');
            fieldTable.className = 'esl-fields esl-carrier-fields';
            fields = fieldTable.createTBody();
            panel.append(heading, fieldTable);
            panels.appendChild(panel);
            groups.push({ button: button, panel: panel });
            row.remove();
        } else if (fields) {
            prepareSettingRow(row);
            fields.appendChild(row);
        }
        row = next;
    }
    if (!groups.length) {
        return;
    }

    function activate(index) {
        groups.forEach(function (group, position) {
            var active = position === index;
            group.button.setAttribute('aria-selected', String(active));
            group.button.tabIndex = active ? 0 : -1;
            group.panel.hidden = !active;
        });
    }

    groups.forEach(function (group, index) {
        group.button.addEventListener('click', function () { activate(index); });
        group.button.addEventListener('keydown', function (event) {
            var offset = { ArrowUp: -1, ArrowDown: 1 }[event.key];
            var nextIndex = index;
            if (offset) {
                nextIndex = (index + offset + groups.length) % groups.length;
            } else if (event.key === 'Home') {
                nextIndex = 0;
            } else if (event.key === 'End') {
                nextIndex = groups.length - 1;
            } else {
                return;
            }
            event.preventDefault();
            activate(nextIndex);
            groups[nextIndex].button.focus();
        });
    });
    activate(0);

    startRow.replaceWith(tabsRow);
    endRow.remove();
}

function prepareSettingRow(row) {
    if (row.cells.length !== 2) {
        row.classList.add('esl-field-wide');
        return;
    }

    var input = row.cells[1].querySelector('input, select, textarea');
    if (!input || input.type === 'hidden') {
        return;
    }

    if (input.name === 'status-form') {
        row.hidden = true;
        return;
    }

    row.classList.add(input.type === 'checkbox' ? 'esl-field-toggle' : 'esl-field-control');
    var cell = row.cells[0];
    var label = cell.querySelector('label');
    if (!label) {
        label = document.createElement('label');
        while (cell.firstChild && cell.firstChild.nodeType === Node.TEXT_NODE) {
            label.appendChild(cell.firstChild);
        }
        cell.prepend(label);
    }
    input.id = input.id || 'esl-setting-' + input.name;
    label.htmlFor = input.id;
}

// Keep Bitrix's original controls in the form so values and widget handlers survive regrouping.
function buildSettingsCards(table) {
    var cards = [];
    var fields;
    Array.from(table.rows).forEach(function (row) {
        var heading = row.querySelector('.esl-section-heading');
        if (heading) {
            var card = document.createElement('details');
            card.className = 'esl-settings-card';
            card.open = true;
            var summary = document.createElement('summary');
            var tableFields = document.createElement('table');
            tableFields.className = 'esl-fields esl-card-fields';
            fields = tableFields.createTBody();

            summary.appendChild(heading);
            card.append(summary, tableFields);
            row.className = 'esl-settings-card-row';
            row.cells[0].replaceChildren(card);
            cards.push(card);
        } else if (fields) {
            prepareSettingRow(row);
            fields.appendChild(row);
        }
    });
    table.classList.add('esl-settings-layout');

    return cards;
}

function wireToolbar(table, sections) {
    var toolbar = table.querySelector('[data-esl-toolbar]');
    if (!toolbar) {
        return;
    }

    var expandBtn = toolbar.querySelector('[data-esl-action="expand-all"]');
    var collapseBtn = toolbar.querySelector('[data-esl-action="collapse-all"]');
    if (!expandBtn || !collapseBtn) {
        return;
    }

    function syncActions() {
        expandBtn.setAttribute('aria-disabled', String(sections.every(function (card) { return card.open; })));
        collapseBtn.setAttribute('aria-disabled', String(sections.every(function (card) { return !card.open; })));
    }

    function setAll(button, open) {
        button.addEventListener('click', function () {
            if (button.getAttribute('aria-disabled') === 'true') {
                return;
            }
            sections.forEach(function (card) { card.open = open; });
            syncActions();
        });
    }

    setAll(expandBtn, true);
    setAll(collapseBtn, false);
    sections.forEach(function (card) { card.addEventListener('toggle', syncActions); });
    syncActions();
}

// Панель приоритета источников габарита (options.php: eslDimensionPriorityField) -
// три скрытых поля dimension_priority_{width,height,length}, каждое хранит JSON-список
// {source,code,name,unit}. Состояние живёт только в этом JSON (не дублируется отдельным
// JS-объектом), поэтому каждое изменение - это "прочитать -> изменить -> записать ->
// перерисовать" в одном месте (eslDimSetList), исключая рассинхрон.
// Строки - в lang/ru/js/settings.js.php (см. 'lang' у settings_lib в include.php),
// читаем через BX.message(). Именно функциями, а не var-объектом на верхнем уровне
// файла: BX.message() на верхнем уровне settings.js уже один раз ловил гонку -
// в момент разбора этого файла браузером сообщения из lang-бандла ещё не факт что
// подгружены, а на верхнем уровне это выполняется немедленно. Внутри функций
// (вызываются позже, из BX.ready/по клику) это безопасно - так и делают все
// остальные BX.message() в этом файле.
var ESL_DIM_AXES = ['width', 'height', 'length'];

function eslDimUnitLabel(unit) {
    return unit === 'cm' ? BX.message('ESHOP_LOGISTIC_SETTINGS_DIM_UNIT_CM') : BX.message('ESHOP_LOGISTIC_SETTINGS_DIM_UNIT_MM');
}

function eslDimSourceLabel(source) {
    if (source === 'standard') return BX.message('ESHOP_LOGISTIC_SETTINGS_DIM_SOURCE_STANDARD');
    if (source === 'property') return BX.message('ESHOP_LOGISTIC_SETTINGS_DIM_SOURCE_PROPERTY');
    return source;
}

function eslDimInput(axis) {
    return document.getElementById('esl-dimpriority-input-' + axis);
}

function eslDimGetList(axis) {
    var input = eslDimInput(axis);
    if (!input) return [];
    try {
        var list = JSON.parse(input.value || '[]');
        return Array.isArray(list) ? list : [];
    } catch (e) {
        return [];
    }
}

function eslDimSetList(axis, list) {
    var input = eslDimInput(axis);
    if (!input) return;
    input.value = JSON.stringify(list);
    eslDimRenderAxis(axis);
}

function eslDimRenderAxis(axis) {
    var panel = document.querySelector('.esl-dimpriority__axis[data-axis="' + axis + '"]');
    var rows = panel && panel.querySelector('.esl-dimpriority__rows');
    if (!rows) return;

    var list = eslDimGetList(axis);
    rows.innerHTML = '';

    if (!list.length) {
        var empty = document.createElement('div');
        empty.className = 'esl-dimpriority__empty';
        empty.textContent = BX.message('ESHOP_LOGISTIC_SETTINGS_DIM_EMPTY_LIST');
        rows.appendChild(empty);
        return;
    }

    list.forEach(function (entry, index) {
        var row = document.createElement('div');
        row.className = 'esl-dimpriority__row';

        var order = document.createElement('span');
        order.className = 'esl-dimpriority__row-order';
        order.textContent = (index + 1) + '.';
        row.appendChild(order);

        var name = document.createElement('span');
        name.className = 'esl-dimpriority__row-name';
        name.textContent = entry.name || entry.code;
        name.title = entry.code;
        row.appendChild(name);

        var src = document.createElement('span');
        src.className = 'esl-dimpriority__row-src';
        src.textContent = eslDimSourceLabel(entry.source);
        row.appendChild(src);

        var unit = document.createElement('select');
        unit.className = 'esl-dimpriority__row-unit';
        unit.setAttribute('aria-label', BX.message('ESHOP_LOGISTIC_SETTINGS_DIM_UNIT_LABEL'));
        ['mm', 'cm'].forEach(function (u) {
            var opt = document.createElement('option');
            opt.value = u;
            opt.textContent = eslDimUnitLabel(u);
            if ((entry.unit || 'mm') === u) opt.selected = true;
            unit.appendChild(opt);
        });
        unit.addEventListener('change', function () {
            var current = eslDimGetList(axis);
            current[index].unit = unit.value;
            eslDimSetList(axis, current);
        });
        row.appendChild(unit);

        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'esl-dimpriority__row-remove';
        remove.title = BX.message('ESHOP_LOGISTIC_SETTINGS_DIM_REMOVE_TITLE');
        remove.textContent = '\u00d7';
        remove.addEventListener('click', function () {
            var current = eslDimGetList(axis);
            current.splice(index, 1);
            eslDimSetList(axis, current);
        });
        row.appendChild(remove);

        rows.appendChild(row);
    });
}

// Вызывается кликом по элементу диалога-пикера (dimensionfields.php). BX.CAdminDialog
// вставляет содержимое прямо в этот же документ (не iframe, см. terminalsearch.php),
// поэтому диалог может звать эту функцию напрямую, без window.opener/postMessage.
window.eslDimAdd = function (axis, source, code, name) {
    var list = eslDimGetList(axis);
    var exists = list.some(function (e) { return e.source === source && e.code === code; });
    if (!exists) {
        list.push({source: source, code: code, name: name, unit: 'mm'});
        eslDimSetList(axis, list);
    }
};

function eslDimInit() {
    // Габариты по умолчанию: 0 и пусто - одно и то же ("не задано"). Ранее сохранённый
    // ноль показываем пустым полем с подсказкой, при сохранении он и запишется пустым.
    ['width_default', 'height_default', 'length_default'].forEach(function (name) {
        var input = document.querySelector('input[name="' + name + '"]');
        if (!input) return;
        if (/^\s*0*\s*$/.test(input.value)) input.value = '';
        input.placeholder = BX.message('ESHOP_LOGISTIC_SETTINGS_DIM_DEFAULT_EMPTY');
    });
    if (!document.getElementById('esl-dimpriority-root')) return;
    ESL_DIM_AXES.forEach(function (axis) {
        eslDimRenderAxis(axis);
    });
}

BX.ready(eslDimInit);


// ---------- Поле для адреса доставки (options.php, api_address_requar) ----------
// Порядок выбранных полей - приоритет поиска адреса. Штатный multiselect остаётся
// в форме (скрытым) и сохраняется как обычно: он отправляет значения в порядке
// <option> в DOM, поэтому при каждом изменении выбранные <option> переставляются
// в начало в порядке списка. Состояние живёт только в самом <select>.

function eslAddressOrderSelected(select) {
    return Array.prototype.filter.call(select.options, function (o) { return o.selected; });
}

function eslAddressOrderApply(select, orderedOptions) {
    Array.prototype.forEach.call(select.options, function (o) { o.selected = false; });
    // insertBefore в обратном порядке - выбранные оказываются в начале по порядку
    for (var i = orderedOptions.length - 1; i >= 0; i--) {
        orderedOptions[i].selected = true;
        select.insertBefore(orderedOptions[i], select.firstChild);
    }
}

function eslAddressOrderRender(select, widget) {
    var rows = widget.querySelector('.esl-dimpriority__rows');
    var add = widget.querySelector('.esl-addrorder__add');
    var selected = eslAddressOrderSelected(select);
    rows.innerHTML = '';

    if (!selected.length) {
        var empty = document.createElement('div');
        empty.className = 'esl-dimpriority__empty';
        empty.textContent = BX.message('ESHOP_LOGISTIC_SETTINGS_ADDR_EMPTY');
        rows.appendChild(empty);
    }

    function move(index, delta) {
        var list = eslAddressOrderSelected(select);
        var target = index + delta;
        if (target < 0 || target >= list.length) return;
        var tmp = list[index];
        list[index] = list[target];
        list[target] = tmp;
        eslAddressOrderApply(select, list);
        eslAddressOrderRender(select, widget);
    }

    function button(cls, text, title, disabled, handler) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = cls;
        b.textContent = text;
        b.title = title;
        b.setAttribute('aria-label', title);
        b.disabled = disabled;
        b.addEventListener('click', handler);
        return b;
    }

    selected.forEach(function (option, index) {
        var row = document.createElement('div');
        row.className = 'esl-dimpriority__row';

        var order = document.createElement('span');
        order.className = 'esl-dimpriority__row-order';
        order.textContent = (index + 1) + '.';
        row.appendChild(order);

        var name = document.createElement('span');
        name.className = 'esl-dimpriority__row-name';
        name.textContent = option.textContent;
        name.title = option.textContent;
        row.appendChild(name);

        row.appendChild(button('esl-addrorder__move', '\u2191', BX.message('ESHOP_LOGISTIC_SETTINGS_ADDR_UP'), index === 0, function () { move(index, -1); }));
        row.appendChild(button('esl-addrorder__move', '\u2193', BX.message('ESHOP_LOGISTIC_SETTINGS_ADDR_DOWN'), index === selected.length - 1, function () { move(index, 1); }));
        row.appendChild(button('esl-dimpriority__row-remove', '\u00d7', BX.message('ESHOP_LOGISTIC_SETTINGS_DIM_REMOVE_TITLE'), false, function () {
            var list = eslAddressOrderSelected(select);
            list.splice(index, 1);
            eslAddressOrderApply(select, list);
            eslAddressOrderRender(select, widget);
        }));

        rows.appendChild(row);
    });

    // Выпадающий список "Добавить поле" - только невыбранные
    add.innerHTML = '';
    var placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = BX.message('ESHOP_LOGISTIC_SETTINGS_ADDR_ADD');
    add.appendChild(placeholder);
    Array.prototype.forEach.call(select.options, function (o) {
        if (o.selected) return;
        var opt = document.createElement('option');
        opt.value = o.value;
        opt.textContent = o.textContent;
        add.appendChild(opt);
    });
    add.disabled = add.options.length <= 1;
}

function eslAddressOrderInit() {
    var select = document.querySelector('select[name="api_address_requar[]"]');
    if (!select || select.dataset.eslAddrOrder) return;
    select.dataset.eslAddrOrder = '1';

    var widget = document.createElement('div');
    widget.className = 'esl-dimpriority__axis esl-addrorder';
    widget.innerHTML = '<div class="esl-dimpriority__rows"></div>'
        + '<div class="esl-addrorder__footer"><select class="esl-addrorder__add"></select></div>';
    select.parentNode.insertBefore(widget, select.nextSibling);
    select.style.display = 'none';

    widget.querySelector('.esl-addrorder__add').addEventListener('change', function () {
        var value = this.value;
        if (!value) return;
        var list = eslAddressOrderSelected(select);
        var option = Array.prototype.find.call(select.options, function (o) { return o.value === value; });
        if (option) list.push(option);
        eslAddressOrderApply(select, list);
        eslAddressOrderRender(select, widget);
    });

    // Привести DOM к порядку выбранных (на случай, если сервер вывел иначе)
    eslAddressOrderApply(select, eslAddressOrderSelected(select));
    eslAddressOrderRender(select, widget);
}

BX.ready(eslAddressOrderInit);


// ---------- Дополнительные города отправки (options.php, eslSenderCitiesField) ----------
// Список хранится JSON в скрытом поле sender_cities, сохраняется вместе с формой настроек.

function eslSenderCitiesGetList() {
    var input = document.getElementById('esl-sendercities-input');
    if (!input) return [];
    try {
        var list = JSON.parse(input.value || '[]');
        return Array.isArray(list) ? list : [];
    } catch (e) {
        return [];
    }
}

function eslSenderCitiesSetList(list) {
    var input = document.getElementById('esl-sendercities-input');
    if (!input) return;
    input.value = JSON.stringify(list);
    eslSenderCitiesRender();
}

function eslSenderCitiesLabel(city) {
    return city.region ? city.name + ' (' + city.region + ')' : city.name;
}

function eslSenderCitiesRender() {
    var rows = document.querySelector('#esl-sendercities-root .esl-sendercities__rows');
    if (!rows) return;

    var list = eslSenderCitiesGetList();
    rows.innerHTML = '';

    if (!list.length) {
        var empty = document.createElement('div');
        empty.className = 'esl-dimpriority__empty';
        empty.textContent = BX.message('ESHOP_LOGISTIC_SETTINGS_SENDER_CITIES_EMPTY');
        rows.appendChild(empty);
        return;
    }

    list.forEach(function (city, index) {
        var row = document.createElement('div');
        row.className = 'esl-dimpriority__row';

        var name = document.createElement('span');
        name.className = 'esl-dimpriority__row-name';
        name.textContent = eslSenderCitiesLabel(city);
        name.title = city.fias;
        row.appendChild(name);

        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'esl-dimpriority__row-remove';
        remove.title = BX.message('ESHOP_LOGISTIC_SETTINGS_DIM_REMOVE_TITLE');
        remove.textContent = '\u00d7';
        remove.addEventListener('click', function () {
            var current = eslSenderCitiesGetList();
            current.splice(index, 1);
            eslSenderCitiesSetList(current);
        });
        row.appendChild(remove);

        rows.appendChild(row);
    });
}

function eslSenderCitiesShowMessage(results, text) {
    results.innerHTML = '';
    var note = document.createElement('div');
    note.className = 'esl-dimpriority__empty';
    note.textContent = text;
    results.appendChild(note);
}

function eslSenderCitiesSearch(root) {
    var query = root.querySelector('.esl-sendercities__query');
    var results = root.querySelector('.esl-sendercities__results');
    var value = query.value.trim();
    if (!value) return;

    eslSenderCitiesShowMessage(results, BX.message('ESHOP_LOGISTIC_SETTINGS_SENDER_CITIES_SEARCHING'));

    BX.ajax.runAction('eshoplogistic:delivery.api.AjaxHandler.searchSenderCity', {
        data: {query: value}
    }).then(function (response) {
        var cities = Array.isArray(response.data) ? response.data : [];
        if (!cities.length) {
            eslSenderCitiesShowMessage(results, BX.message('ESHOP_LOGISTIC_SETTINGS_SENDER_CITIES_NOT_FOUND'));
            return;
        }

        results.innerHTML = '';
        cities.forEach(function (city) {
            var item = document.createElement('button');
            item.type = 'button';
            item.className = 'esl-sendercities__result';
            item.textContent = (city.type ? city.type + ' ' : '') + eslSenderCitiesLabel(city);
            item.addEventListener('click', function () {
                var list = eslSenderCitiesGetList();
                var exists = list.some(function (e) { return e.fias === city.fias; });
                if (!exists) {
                    list.push({fias: city.fias, name: city.name, region: city.region || ''});
                    eslSenderCitiesSetList(list);
                }
                results.innerHTML = '';
                query.value = '';
            });
            results.appendChild(item);
        });
    }, function (response) {
        var message = (response && response.errors && response.errors[0] && response.errors[0].message)
            ? response.errors[0].message
            : BX.message('ESHOP_LOGISTIC_SETTINGS_SENDER_CITIES_ERROR');
        eslSenderCitiesShowMessage(results, message);
    });
}

function eslSenderCitiesInit() {
    var root = document.getElementById('esl-sendercities-root');
    if (!root) return;

    eslSenderCitiesRender();

    root.querySelector('.esl-sendercities__find').addEventListener('click', function () {
        eslSenderCitiesSearch(root);
    });
    // Enter в поле поиска не должен отправлять всю форму настроек.
    root.querySelector('.esl-sendercities__query').addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            eslSenderCitiesSearch(root);
        }
    });
}

BX.ready(eslSenderCitiesInit);

// ---------- Наличие на складах: склад -> города покупателей (options.php, eslStockStoresField) ----------
// Выбор хранится JSON-объектом {ID склада: [коды местоположений]} в скрытом поле
// stock_store_locations. Подписи выбранных зон приходят в data-stores, найденные - из поиска.

var eslStockStoresLabels = {};

function eslStockStoresGetMap() {
    var input = document.getElementById('esl-stockstores-input');
    if (!input) return {};
    try {
        var map = JSON.parse(input.value || '{}');
        return map && typeof map === 'object' && !Array.isArray(map) ? map : {};
    } catch (e) {
        return {};
    }
}

function eslStockStoresSetMap(map) {
    var input = document.getElementById('esl-stockstores-input');
    if (input) input.value = JSON.stringify(map);
    eslStockWarningUpdate();
}

function eslStockStoresSetZones(storeId, codes) {
    var map = eslStockStoresGetMap();
    map[storeId] = codes;
    eslStockStoresSetMap(map);
}

function eslStockStoresRenderZones(box, storeId) {
    var codes = eslStockStoresGetMap()[storeId] || [];
    box.innerHTML = '';
    if (!codes.length) {
        var empty = document.createElement('span');
        empty.className = 'esl-stockstores__empty';
        empty.textContent = BX.message('ESHOP_LOGISTIC_SETTINGS_STOCK_ZONES_EMPTY');
        box.appendChild(empty);
        return;
    }
    codes.forEach(function (code) {
        var chip = document.createElement('span');
        chip.className = 'esl-stockstores__zone';
        chip.appendChild(document.createTextNode(eslStockStoresLabels[code] || code));
        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'esl-stockstores__zone-remove';
        remove.title = BX.message('ESHOP_LOGISTIC_SETTINGS_DIM_REMOVE_TITLE');
        remove.textContent = '\u00d7';
        remove.addEventListener('click', function () {
            var current = eslStockStoresGetMap()[storeId] || [];
            eslStockStoresSetZones(storeId, current.filter(function (c) { return c !== code; }));
            eslStockStoresRenderZones(box, storeId);
        });
        chip.appendChild(remove);
        box.appendChild(chip);
    });
}

function eslStockStoresSearchBox(zonesBox, storeId) {
    var wrap = document.createElement('div');
    wrap.className = 'esl-stockstores__search';
    var input = document.createElement('input');
    input.type = 'text';
    input.className = 'esl-stockstores__query';
    input.placeholder = BX.message('ESHOP_LOGISTIC_SETTINGS_STOCK_ZONE_PLACEHOLDER');
    var results = document.createElement('div');
    results.className = 'esl-stockstores__results';
    wrap.appendChild(input);
    wrap.appendChild(results);

    var timer = null;
    var requestId = 0;
    var showMessage = function (text) {
        results.innerHTML = '';
        var message = document.createElement('div');
        message.className = 'esl-stockstores__message';
        message.textContent = text;
        results.appendChild(message);
    };
    var search = function () {
        var query = input.value.trim();
        if (query.length < 2) {
            results.innerHTML = '';
            return;
        }
        var current = ++requestId;
        showMessage(BX.message('ESHOP_LOGISTIC_SETTINGS_STOCK_ZONE_SEARCHING'));
        BX.ajax.runAction('eshoplogistic:delivery.api.AjaxHandler.searchStockLocation', {
            data: { query: query }
        }).then(function (response) {
            if (current !== requestId) return;
            var found = Array.isArray(response.data) ? response.data : [];
            if (!found.length) {
                showMessage(BX.message('ESHOP_LOGISTIC_SETTINGS_STOCK_ZONE_NOT_FOUND'));
                return;
            }
            results.innerHTML = '';
            found.forEach(function (location) {
                var item = document.createElement('button');
                item.type = 'button';
                item.className = 'esl-stockstores__result';
                item.textContent = location.label;
                item.addEventListener('click', function () {
                    eslStockStoresLabels[location.code] = location.label;
                    var codes = eslStockStoresGetMap()[storeId] || [];
                    if (codes.indexOf(location.code) === -1) {
                        eslStockStoresSetZones(storeId, codes.concat([location.code]));
                        eslStockStoresRenderZones(zonesBox, storeId);
                    }
                    results.innerHTML = '';
                    input.value = '';
                });
                results.appendChild(item);
            });
        }, function (response) {
            if (current !== requestId) return;
            var message = (response && response.errors && response.errors[0] && response.errors[0].message)
                ? response.errors[0].message
                : BX.message('ESHOP_LOGISTIC_SETTINGS_STOCK_ZONE_ERROR');
            showMessage(message);
        });
    };
    input.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(search, 300);
    });
    // Enter в поле поиска не должен отправлять всю форму настроек.
    input.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            clearTimeout(timer);
            search();
        }
    });

    return wrap;
}

function eslStockStoresRender() {
    var root = document.getElementById('esl-stockstores-root');
    if (!root) return;

    var stores;
    try {
        stores = JSON.parse(root.dataset.stores || '[]');
    } catch (e) {
        stores = [];
    }
    root.innerHTML = '';

    var head = document.createElement('div');
    head.className = 'esl-stockstores__row esl-stockstores__row--head';
    [BX.message('ESHOP_LOGISTIC_SETTINGS_STOCK_STORE'), BX.message('ESHOP_LOGISTIC_SETTINGS_STOCK_ZONES')].forEach(function (text) {
        var cell = document.createElement('span');
        cell.textContent = text;
        head.appendChild(cell);
    });
    root.appendChild(head);

    stores.forEach(function (store) {
        var storeId = String(store.id);
        (store.zones || []).forEach(function (zone) { eslStockStoresLabels[zone.code] = zone.label; });

        var row = document.createElement('div');
        row.className = 'esl-stockstores__row';

        var name = document.createElement('span');
        name.className = 'esl-stockstores__name';
        name.textContent = store.title;
        if (store.address && store.address !== store.title) {
            var address = document.createElement('span');
            address.className = 'esl-stockstores__address';
            address.textContent = store.address;
            name.appendChild(address);
        }
        row.appendChild(name);

        var cell = document.createElement('div');
        cell.className = 'esl-stockstores__cell';
        var zones = document.createElement('div');
        zones.className = 'esl-stockstores__zones';
        cell.appendChild(zones);
        cell.appendChild(eslStockStoresSearchBox(zones, storeId));
        row.appendChild(cell);

        root.appendChild(row);
        eslStockStoresRenderZones(zones, storeId);
    });

    eslStockWarningUpdate();
}

// Предупреждение под таблицей складов: проверка включена, но ни у одного склада нет городов -
// StoreStock никого не проверит.
function eslStockWarningUpdate() {
    var warning = document.querySelector('.esl-stock-warning');
    var row = warning && warning.closest('tr');
    if (!row) return;

    var map = eslStockStoresGetMap();
    var linked = Object.keys(map).some(function (key) { return Array.isArray(map[key]) && map[key].length > 0; });
    var stockCheck = document.querySelector('[name="stock_check"][type="checkbox"]');
    warning.textContent = BX.message('ESHOP_LOGISTIC_SETTINGS_STOCK_NOT_LINKED');
    row.hidden = !(stockCheck && stockCheck.checked) || linked;
}

function eslStockStoresInit() {
    eslStockStoresRender();
    var stockCheck = document.querySelector('[name="stock_check"][type="checkbox"]');
    if (stockCheck) stockCheck.addEventListener('change', eslStockWarningUpdate);
    eslStockWarningUpdate();
}

BX.ready(eslStockStoresInit);

// =============================================================================
// Проверка полей страницы настроек в реальном времени (только на стороне браузера).
// Валидатор ничего не меняет в значениях - сохраняется ровно то, что введено. Правила
// взяты из того, как настройки используются в коде модуля:
// - вес/габариты по умолчанию читаются через (int) (Helpers\OrderHandler,
//   Event\ComponentOrder): дробная часть отбрасывается, пустой вес становится 0 -
//   поэтому вес целый от 1, габариты целые от 0;
// - реквизиты, контакты, паспорт, время забора и габариты объединённого места уходят
//   в запрос выгрузки как есть - проверяются те же форматы, что и на форме выгрузки;
// - коды терминалов, складов, характера груза и т.п. у ТК бывают любого вида -
//   их формат не проверяется;
// - поля, скрытые правилами видимости (ESL_VISIBILITY_RULES и др.), не используются
//   при выгрузке и не проверяются. Поля в неактивной вкладке ТК или в свёрнутой
//   карточке сохраняются вместе с формой - их проверяем.
// =============================================================================

var ESL_SET_RF_PASSPORT_TYPES = ['passport', '10'];

function eslSetMsg(code) {
    return BX.message('ESHOP_LOGISTIC_SETTINGS_VALIDATE_' + code) || code;
}

function eslSetDigits(value) {
    return String(value).replace(/\D+/g, '');
}

function eslSetToday() {
    var d = new Date();
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}

// Та же проверка, что при выгрузке (Unloading::normalizePlaceDimensions).
function eslSetIsDimensions(value) {
    var parts = String(value).trim().split(/\s*[*xхXХ\u00d7]\s*/);
    return parts.length === 3 && parts.every(function (part) {
        part = part.replace(',', '.');
        return /^\d+(\.\d+)?$/.test(part) && parseFloat(part) > 0;
    });
}

function eslSetByName(form, name) {
    return form.querySelector('[name="' + name + '"]');
}

// Группы способов оплаты в порядке, в котором их перебирает расчёт
// (CalculateHandler::getCurrentPaymentTypes): платёжная система относится к первой
// группе, где она выбрана, в остальных её выбор ни на что не влияет.
var ESL_SET_PAYMENT_GROUPS = ['api_payment_card[]', 'api_payment_cache[]', 'api_payment_cashless[]', 'api_payment_prepay[]', 'api_payment_upon_receipt[]'];

function eslSetSelectedValues(select) {
    return Array.from(select.selectedOptions || []).map(function (option) { return option.value; });
}

function eslSetRowLabel(el) {
    var row = el.closest('tr');
    var label = row && row.cells[0] && row.cells[0].querySelector('label');
    if (!label) {
        return el.name;
    }
    var clone = label.cloneNode(true);
    clone.querySelectorAll('.esl-hint').forEach(function (hint) { hint.remove(); });
    return clone.textContent.trim();
}

// Общий ключ widget нужен, если хотя бы у одного сайта нет своего ключа (у такого сайта
// виджет берёт общий ключ, а при пустом молча не выводится - ComponentOrder).
function eslSetWidgetKeyRequired(form) {
    var frameLib = eslSetByName(form, 'frame_lib');
    if (!frameLib || !frameLib.checked) {
        return false;
    }
    var siteKeys = Array.from(form.querySelectorAll('.esl-sitekeys__input'));
    return !siteKeys.length || siteKeys.some(function (input) { return input.value.trim() === ''; });
}

// Ошибка поля или null.
function eslSetCheckField(form, el) {
    var name = el.name;
    var raw = String(el.value || '');
    var value = raw.trim();

    // Без ключа API модуль не авторизуется в eShopLogistic: не работают ни расчёт,
    // ни выгрузка. Остальные настройки страницы можно оставить пустыми - они нужны
    // только тем, кто пользуется соответствующей функцией или ТК.
    if (name === 'api_key' && value === '') {
        return eslSetMsg('API_KEY_REQUIRED');
    }
    // Поле ключа видно только при включённом корзинном виджете.
    if (name === 'widget_key' && value === '' && eslSetWidgetKeyRequired(form)) {
        return eslSetMsg('WIDGET_KEY_REQUIRED');
    }

    // Группы оплат: пересечение - предупреждение (eslSetCheckWarning), не ошибка.
    if (ESL_SET_PAYMENT_GROUPS.indexOf(name) !== -1) {
        return null;
    }

    // Ключи API/виджета вставляют копированием - лишний пробел или перенос строки
    // ломает авторизацию, а в самих ключах пробелов не бывает.
    if (/^(api_key|api_yamap_key|widget_key)$|^widget_key_site\[/.test(name)) {
        return /\s/.test(raw) && value !== '' ? eslSetMsg('SPACES') : null;
    }

    if (name === 'weight_default') {
        return /^\d+$/.test(value) && parseInt(value, 10) >= 1 ? null : eslSetMsg('WEIGHT_DEFAULT');
    }
    if (/^(width|height|length)_default$/.test(name)) {
        return value === '' || /^\d+$/.test(value) ? null : eslSetMsg('DIMENSION_DEFAULT');
    }

    if (value === '') {
        return null;
    }

    if (name === 'sender-phone' || /^seller-phone-/.test(name)) {
        var digits = eslSetDigits(value);
        return /^[\d\s()+\-]+$/.test(value) && digits.length >= 10 && digits.length <= 15 ? null : eslSetMsg('PHONE');
    }
    if (/^sender-email(-|$)/.test(name)) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value) ? null : eslSetMsg('EMAIL');
    }
    // receiver-inn-props[] - список свойств заказа, откуда брать ИНН, а не сам ИНН.
    if (/-inn-|^sender-inn-/.test(name) && !/-props(\[|$)/.test(name)) {
        return /^(\d{10}|\d{12})$/.test(value) ? null : eslSetMsg('INN');
    }
    if (/-kpp-/.test(name)) {
        return /^\d{4}[\dA-Z]{2}\d{3}$/.test(value) ? null : eslSetMsg('KPP');
    }
    if (name === 'receiver-unp-kit') {
        return /^\d{9}$/.test(value) ? null : eslSetMsg('UNP');
    }
    if (name === 'receiver-bin-kit') {
        return /^\d{12}$/.test(value) ? null : eslSetMsg('BIN');
    }

    // ПЭК: серия/номер проверяются только для паспорта РФ (пробелы допускаются).
    if (name === 'sender-identity-series-pecom' || name === 'sender-identity-number-pecom') {
        var docType = eslSetByName(form, 'sender-identity-type-pecom');
        if (!docType || ESL_SET_RF_PASSPORT_TYPES.indexOf(docType.value) === -1) {
            return null;
        }
        var isSeries = name === 'sender-identity-series-pecom';
        return /^[\d\s]+$/.test(value) && eslSetDigits(value).length === (isSeries ? 4 : 6)
            ? null : eslSetMsg(isSeries ? 'PASSPORT_SERIES' : 'PASSPORT_NUMBER');
    }
    if (name === 'sender-identity-date-pecom') {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(value)) {
            return eslSetMsg('DATE');
        }
        return value > eslSetToday() ? eslSetMsg('DATE_FUTURE') : null;
    }

    // Деловые линии: интервал забора груза.
    if (name === 'sender-time-to-delline') {
        var from = eslSetByName(form, 'sender-time-from-delline');
        return from && from.value && value <= from.value ? eslSetMsg('TIME_RANGE') : null;
    }

    if (/^combine-places-dimensions-/.test(name)) {
        return eslSetIsDimensions(value) ? null : eslSetMsg('DIMENSIONS');
    }
    if (/^combine-places-weight-/.test(name)) {
        return /^\d+([.,]\d+)?$/.test(value) && parseFloat(value.replace(',', '.')) > 0 ? null : eslSetMsg('WEIGHT');
    }

    return null;
}

// Предупреждение (не мешает сохранению) или null - для настроек, которые могли
// выставить намеренно, но обычно это ошибка.
function eslSetCheckWarning(form, el) {
    // Платёжная система учитывается только в первой подходящей группе
    // (CalculateHandler::getCurrentPaymentTypes), выбор в следующих не действует.
    // Сохранять это не мешает: так могли настроить намеренно, и это работает.
    var paymentIndex = ESL_SET_PAYMENT_GROUPS.indexOf(el.name);
    if (paymentIndex > 0) {
        for (var i = 0; i < paymentIndex; i++) {
            var earlier = eslSetByName(form, ESL_SET_PAYMENT_GROUPS[i]);
            if (!earlier) {
                continue;
            }
            var taken = eslSetSelectedValues(earlier);
            var duplicates = Array.from(el.selectedOptions).filter(function (option) {
                return taken.indexOf(option.value) !== -1;
            }).map(function (option) { return option.textContent.trim(); });
            if (duplicates.length) {
                var group = eslSetRowLabel(earlier);
                if (duplicates.length > 1 && duplicates.length === el.selectedOptions.length) {
                    return eslSetMsg('PAYMENT_DUPLICATE_ALL').replace('#GROUP#', group);
                }
                var systems = duplicates.length > 3
                    ? duplicates.slice(0, 3).join(', ') + eslSetMsg('PAYMENT_MORE').replace('#COUNT#', duplicates.length - 3)
                    : duplicates.join(', ');
                return eslSetMsg('PAYMENT_DUPLICATE').replace('#SYSTEMS#', systems).replace('#GROUP#', group);
            }
        }
        return null;
    }

    // Агент отслеживает только заказы в выбранных статусах (UnloadingHandler). Если
    // статус "после выгрузки" в этот список не входит, агент перестанет обновлять
    // заказ сразу после выгрузки. Пустой список - агент работает со всеми статусами.
    if (el.name === 'after-unloading-status' || el.name === 'cron-status-unloading[]') {
        var after = eslSetByName(form, 'after-unloading-status');
        var cron = eslSetByName(form, 'cron-status-unloading[]');
        if (!after || !cron || after.value === '') {
            return null;
        }
        var statuses = eslSetSelectedValues(cron);
        if (statuses.length && statuses.indexOf(after.value) === -1 && el.name === 'after-unloading-status') {
            return eslSetMsg('STATUS_NOT_TRACKED');
        }
    }
    return null;
}

function eslSetShowWarning(el, message) {
    var host = eslSetErrorHost(el);
    if (!host) {
        return;
    }
    var note = document.createElement('div');
    note.className = 'esl-set-error esl-set-warning';
    note.textContent = message;
    host.appendChild(note);
}

// Поле проверяется, если оно уходит с формой и не скрыто правилом видимости (у таких
// строк выставлен hidden). Скрытая вкладка ТК, свёрнутая карточка и неактивная вкладка
// Bitrix поле не исключают - оно всё равно сохраняется.
function eslSetIsActive(form, el) {
    if (!el.name || el.disabled || el.type === 'hidden' || el.type === 'button' || el.type === 'submit') {
        return false;
    }
    var row = el.closest('tr');
    while (row && form.contains(row)) {
        if (row.hidden || row.style.display === 'none') {
            return false;
        }
        row = row.parentElement && row.parentElement.closest('tr');
    }
    var sitekeys = el.closest('.esl-sitekeys-wrap');
    var sitekeysRow = sitekeys && sitekeys.closest('tr');
    return !(sitekeysRow && sitekeysRow.hidden);
}

function eslSetFieldLabel(el) {
    var siteRow = el.closest('.esl-sitekeys__row');
    if (siteRow) {
        var site = siteRow.querySelector('.esl-sitekeys__site');
        return site ? site.textContent.trim() : el.name;
    }
    var text = eslSetRowLabel(el);
    // В сводке поля ТК подписываем названием службы - подписи у разных ТК одинаковые.
    var panel = el.closest('section[role="tabpanel"]');
    var heading = panel && panel.querySelector('h3');
    return heading ? heading.textContent.trim() + ': ' + text : text;
}

function eslSetErrorHost(el) {
    return el.closest('.esl-sitekeys__row') || el.closest('td');
}

function eslSetClearError(el) {
    el.classList.remove('esl-set-invalid');
    el.removeAttribute('aria-invalid');
    var host = eslSetErrorHost(el);
    if (!host) {
        return;
    }
    if (host.classList.contains('esl-sitekeys__row')) {
        var next = host.nextElementSibling;
        if (next && next.classList.contains('esl-set-error')) {
            next.remove();
        }
        return;
    }
    host.querySelectorAll(':scope > .esl-set-error').forEach(function (note) { note.remove(); });
}

function eslSetShowError(el, message) {
    el.classList.add('esl-set-invalid');
    el.setAttribute('aria-invalid', 'true');
    var host = eslSetErrorHost(el);
    if (!host) {
        return;
    }
    var note = document.createElement('div');
    note.className = 'esl-set-error';
    note.textContent = message;
    if (host.classList.contains('esl-sitekeys__row')) {
        host.after(note);
    } else {
        host.appendChild(note);
    }
}

// Сводка ошибок - над кнопкой "Сохранить", чтобы её было видно с любой вкладки.
function eslSetSummary(form, errors) {
    var box = form.querySelector('.esl-set-summary');
    if (!errors.length) {
        if (box) {
            box.remove();
        }
        return;
    }
    if (!box) {
        box = document.createElement('div');
        box.className = 'esl-set-summary';
        box.setAttribute('role', 'alert');
        var buttons = form.querySelector('.adm-detail-content-btns') || form;
        buttons.prepend(box);
    }
    box.innerHTML = '<div class="esl-set-summary__title">' + BX.util.htmlspecialchars(eslSetMsg('TITLE')) + '</div>'
        + '<ul class="esl-set-summary__list">' + errors.map(function (error) {
            return '<li>' + BX.util.htmlspecialchars(eslSetFieldLabel(error.el) + ': ' + error.message) + '</li>';
        }).join('') + '</ul>';
}

// Показывает поле: вкладку Bitrix, вкладку ТК и свёрнутую карточку.
function eslSetReveal(el) {
    var bxTab = el.closest('.adm-detail-content');
    if (bxTab && window.tabControl && typeof window.tabControl.SelectTab === 'function') {
        window.tabControl.SelectTab(bxTab.id);
    }
    var panel = el.closest('section[role="tabpanel"]');
    if (panel && panel.hidden) {
        var tab = document.getElementById(panel.getAttribute('aria-labelledby'));
        if (tab) {
            tab.click();
        }
    }
    var card = el.closest('details');
    if (card && !card.open) {
        card.open = true;
    }
    setTimeout(function () {
        el.focus();
        el.scrollIntoView({block: 'center'});
    }, 0);
}

// submitted - была попытка сохранения: тогда показываем все ошибки и сводку.
function eslSettingsValidate(form, reveal) {
    var state = form.eslSetValidation;
    var errors = [];
    form.querySelectorAll('input, select, textarea').forEach(function (el) {
        if (!el.name) {
            return;
        }
        eslSetClearError(el);
        if (!eslSetIsActive(form, el)) {
            return;
        }
        var message = eslSetCheckField(form, el);
        if (!message) {
            var warning = eslSetCheckWarning(form, el);
            if (warning) {
                eslSetShowWarning(el, warning);
            }
            return;
        }
        errors.push({el: el, message: message});
        // До попытки сохранения ошибку показываем у заполненного поля (в т.ч. у уже
        // сохранённого неверного значения) и у поля, в котором уже побывали.
        if (state.submitted || state.touched[el.name] || String(el.value).trim() !== '') {
            eslSetShowError(el, message);
        }
    });

    if (state.submitted) {
        eslSetSummary(form, errors);
    }
    if (reveal && errors.length) {
        eslSetReveal(errors[0].el);
    }
    return errors.length === 0;
}

function eslSettingsWireValidation(form) {
    if (!form || form.eslSetValidation) {
        return;
    }
    form.eslSetValidation = {submitted: false, touched: {}};
    // Свою проверку показываем сами: встроенная проверка браузера молча блокирует
    // отправку, если неверное поле лежит в скрытой вкладке ТК.
    form.noValidate = true;

    function touch(event) {
        if (event.target && event.target.name) {
            form.eslSetValidation.touched[event.target.name] = true;
        }
        eslSettingsValidate(form, false);
    }
    form.addEventListener('focusout', touch);
    form.addEventListener('change', touch);
    form.addEventListener('input', function (event) {
        var el = event.target;
        if (form.eslSetValidation.submitted || (el && el.classList && el.classList.contains('esl-set-invalid'))) {
            eslSettingsValidate(form, false);
        }
    });
    // Захват - раньше остальных обработчиков отправки; при ошибках форма не уходит.
    form.addEventListener('submit', function (event) {
        form.eslSetValidation.submitted = true;
        if (!eslSettingsValidate(form, true)) {
            event.preventDefault();
            event.stopImmediatePropagation();
            // Кнопку "Применить"/"Сохранить" при клике блокирует ядро (BX.adminPanel.showWait,
            // отложенно через BX.defer - setTimeout 10 мс). Форма не ушла - снимаем блокировку
            // позже ядра, иначе после исправления полей сохранить можно только перезагрузкой.
            if (window.BX && BX.adminPanel && BX.adminPanel.closeWait) {
                setTimeout(function () {
                    BX.adminPanel.closeWait();
                }, 50);
            }
        }
    }, true);

    eslSettingsValidate(form, false);
}

BX.ready(function () {
    var table = document.querySelector('#edit table.edit-table, #unloading table.edit-table');
    // Запускается после initSettingsTable (тот же BX.ready, зарегистрирован раньше):
    // строки уже разложены по карточкам и вкладкам ТК, правила видимости применены.
    eslSettingsWireValidation(table && table.closest('form'));
});
