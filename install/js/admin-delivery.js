// Перерасчёт доставки заказа менеджером (портировано из WP: assets/js/admin-delivery.js).
// Окно открывается кнопкой "Перерасчёт доставки" в контекстном меню страницы заказа
// (Unloading::OrderDetailAdminContextMenuShow). Серверная часть - lib/controller/admindelivery.php.
(function () {
    'use strict';

    if (!window.BX) return;
    BX.namespace('BX.EShopLogistic');

    var ACTION_PREFIX = 'eshoplogistic:delivery.api.admindelivery.';
    var RESTART_KEY = 'esl-admin-delivery-restart-';

    var msg = function (code, replace) {
        var text = BX.message('ESL_AD_' + code) || '';
        Object.keys(replace || {}).forEach(function (key) {
            text = text.split(key).join(replace[key]);
        });
        return text;
    };

    var errorText = function (response) {
        var errors = response && response.errors;
        if (errors && errors.length) {
            return errors.map(function (error) { return error.message; }).join(' ');
        }
        return msg('REQUEST_FAILED');
    };

    // BX.ajax.runAction возвращает BX.Promise: его цепочки .then() ведут себя не как у
    // нативного Promise (следующий .then не вызывается) - оборачиваем в нативный.
    var run = function (action, data) {
        return new Promise(function (resolve, reject) {
            BX.ajax.runAction(ACTION_PREFIX + action, {data: data}).then(
                function (response) { resolve(response.data); },
                function (response) { reject(new Error(errorText(response))); }
            );
        });
    };

    var state = {orderId: 0, dialog: null, busy: false};

    var showError = function (message) {
        var dialog = document.createElement('dialog');
        dialog.className = 'esl-admin-delivery-dialog esl-admin-delivery-dialog--error';
        dialog.innerHTML = '<div class="esl-ad-heading"><h2></h2><button type="button" data-close></button></div><p role="alert"></p>'
            + '<div class="esl-ad-actions"><button type="button" class="esl-ad-btn" data-close></button></div>';
        dialog.querySelector('h2').textContent = msg('TITLE');
        dialog.querySelector('.esl-ad-heading [data-close]').setAttribute('aria-label', msg('CLOSE'));
        dialog.querySelector('.esl-ad-heading [data-close]').textContent = '\u00d7';
        dialog.querySelector('.esl-ad-actions [data-close]').textContent = msg('CLOSE');
        dialog.querySelector('[role=alert]').textContent = message;
        dialog.querySelectorAll('[data-close]').forEach(function (button) {
            button.addEventListener('click', function () { dialog.close(); });
        });
        dialog.addEventListener('close', function () { dialog.remove(); });
        document.body.append(dialog);
        dialog.showModal();
    };

    var build = function (context) {
        var orderId = state.orderId;
        var city = null, selected = null, searchTimer = null, searchVersion = 0;

        var dialog = document.createElement('dialog');
        dialog.className = 'esl-admin-delivery-dialog';
        dialog.innerHTML =
            '<div class="esl-ad-heading"><h2 data-text="TITLE"></h2><button type="button" data-close></button></div>'
            + '<p data-text="INTRO"></p>'
            + '<label data-sender-wrap><span data-text="SENDER"></span><select data-sender></select></label>'
            + '<label><span data-text="CITY"></span><input type="search" data-city autocomplete="off" aria-busy="false"></label>'
            + '<div class="esl-ad-city-loading" data-city-loading role="status" hidden><span class="esl-ad-spinner" aria-hidden="true"></span></div>'
            + '<div data-results></div>'
            + '<label><span data-text="ADDRESS"></span><input type="text" data-address></label>'
            + '<p data-status role="status" data-text="STATUS_PICK_CITY"></p>'
            + '<div id="eShopLogisticWidgetCart" data-lazy-load="false"></div>'
            + '<p data-selection></p><p data-save-error role="alert" hidden></p>'
            + '<div class="esl-ad-actions">'
            + '<button type="button" class="esl-ad-btn" data-restart hidden data-text="RESTART"></button>'
            + '<button type="button" class="esl-ad-btn" data-close data-text="CANCEL"></button>'
            + '<button type="button" class="esl-ad-btn esl-ad-btn--primary" data-apply disabled data-text="APPLY"></button>'
            + '</div>';
        dialog.querySelectorAll('[data-text]').forEach(function (node) {
            node.textContent = msg(node.getAttribute('data-text'));
        });
        var heading = dialog.querySelector('.esl-ad-heading [data-close]');
        heading.textContent = '\u00d7';
        heading.setAttribute('aria-label', msg('CLOSE'));
        dialog.querySelector('[data-city-loading]').setAttribute('aria-label', msg('CITY_LOADING'));

        var q = function (selector) { return dialog.querySelector(selector); };
        var sender = q('[data-sender]');
        var cityInput = q('[data-city]');
        var addressInput = q('[data-address]');
        var results = q('[data-results]');
        var status = q('[data-status]');
        var apply = q('[data-apply]');
        var saveError = q('[data-save-error]');
        var widget = q('#eShopLogisticWidgetCart');

        addressInput.placeholder = msg('ADDRESS_PLACEHOLDER');
        (context.senders || []).forEach(function (option) {
            sender.add(new Option(option.name, option.fias));
        });
        if ((context.senders || []).length) {
            sender.value = context.from || '';
        } else {
            // Список "Города отправки" не задан - считаем от города из ЛК eShopLogistic
            q('[data-sender-wrap]').hidden = true;
        }
        cityInput.value = context.city || '';
        addressInput.value = context.address || '';

        var invalidate = function () {
            selected = null;
            apply.disabled = true;
            q('[data-selection]').textContent = '';
        };

        var update = function () {
            invalidate();
            if (!city) return;
            var params = {offers: JSON.stringify(context.offers), payment: context.payment};
            if (sender.value) params.from = sender.value;
            widget.dispatchEvent(new CustomEvent('eShopLogisticWidgetCart:updateParamsRequest', {detail: {
                settlement: {name: city.name, type: city.type, fias: city.fias, services: city.services || []},
                requestParams: params
            }}));
        };

        var setCityLoading = function (loading) {
            q('[data-city-loading]').hidden = !loading;
            cityInput.setAttribute('aria-busy', String(loading));
        };

        var search = function () {
            var version = ++searchVersion;
            var target = cityInput.value.trim();
            results.replaceChildren();
            setCityLoading(target.length >= 2);
            if (target.length < 2) return Promise.resolve();

            return run('searchCity', {orderId: orderId, target: target}).then(function (cities) {
                if (version !== searchVersion || !dialog.open) return;
                (cities || []).forEach(function (value) {
                    var button = document.createElement('button');
                    button.type = 'button';
                    button.textContent = [value.type, value.name, value.region, value.sub_region].filter(Boolean).join(' ');
                    button.addEventListener('click', function () {
                        city = value;
                        cityInput.value = button.textContent;
                        results.replaceChildren();
                        status.textContent = '';
                        update();
                    });
                    results.append(button);
                });
                if (!results.children.length) results.textContent = msg('CITY_NOT_FOUND');
            }, function (error) {
                if (version === searchVersion && dialog.open) status.textContent = error.message || msg('CITY_SEARCH_ERROR');
            }).then(function () {
                // Завершение старого запроса не должно скрывать индикатор нового поиска.
                if (version === searchVersion) setCityLoading(false);
            });
        };

        dialog.querySelectorAll('[data-close]').forEach(function (button) {
            button.addEventListener('click', function () { dialog.close(); });
        });
        q('[data-restart]').addEventListener('click', function () {
            // SDK монтируется при выполнении скрипта только один раз за загрузку страницы -
            // для нового контейнера и data-controller с новым токеном нужен новый документ.
            sessionStorage.setItem(RESTART_KEY + orderId, '1');
            window.location.reload();
        });
        sender.addEventListener('change', update);
        cityInput.addEventListener('input', function () {
            city = null;
            invalidate();
            ++searchVersion;
            clearTimeout(searchTimer);
            results.replaceChildren();
            setCityLoading(cityInput.value.trim().length >= 2);
            searchTimer = setTimeout(search, 300);
        });

        widget.dataset.key = context.key;
        widget.dataset.controller = '/bitrix/services/main/ajax.php?' + new URLSearchParams({
            action: ACTION_PREFIX + 'proxy',
            sessid: BX.bitrix_sessid(),
            orderId: String(orderId),
            token: context.token
        }).toString();

        widget.addEventListener('eShopLogisticWidgetCart:onLoadApp', update);
        widget.addEventListener('eShopLogisticWidgetCart:onSelectedService', function (event) {
            var value = event.detail || {};
            var service = value.service || {};
            var data = service.responseData && service.responseData[value.typeDelivery];
            if (!city || !data || !data.price || data.price.value === undefined) return;
            selected = {
                service: service.code,
                name: service.name || '',
                mode: value.typeDelivery,
                price: data.price.value,
                tariff: String(data.tariff && data.tariff.code !== undefined && data.tariff.code !== null ? data.tariff.code : ''),
                terminal: value.terminal && typeof value.terminal === 'object'
                    ? {code: value.terminal.code || '', address: value.terminal.address || ''}
                    : {},
                fias: city.fias,
                city: city.name,
                region: city.region || '',
                postcode: city.postal_code || '',
                from: sender.value
            };
            var target = selected.mode === 'terminal'
                ? (selected.terminal.address || msg('SELECTION_PICK_TERMINAL'))
                : msg('SELECTION_DOOR');
            q('[data-selection]').textContent = msg('SELECTION', {'#NAME#': selected.name, '#PRICE#': selected.price, '#TARGET#': target});
            apply.disabled = selected.mode === 'terminal' && !selected.terminal.code;
        });
        widget.addEventListener('eShopLogisticWidgetCart:onAcceptAddress', function (event) {
            var address = event.detail && event.detail.address;
            if (typeof address === 'string') addressInput.value = address;
        });
        widget.addEventListener('eShopLogisticWidgetCart:onNotAvailableServices', function () {
            invalidate();
            status.textContent = msg('NO_SERVICES');
        });

        apply.addEventListener('click', function () {
            if (!selected) return;
            saveError.hidden = true;
            selected.address = addressInput.value;
            if (selected.mode === 'door' && !selected.address.trim()) {
                saveError.textContent = msg('ADDRESS_REQUIRED');
                saveError.hidden = false;
                return;
            }
            apply.disabled = true;
            run('save', {orderId: orderId, token: context.token, selection: JSON.stringify(selected)}).then(function (result) {
                var warnings = (result && result.warnings) || [];
                if (warnings.length) window.alert(warnings.join('\n'));
                window.location.reload();
            }, function (error) {
                saveError.textContent = error.message;
                saveError.hidden = false;
                q('[data-restart]').hidden = false;
                apply.disabled = false;
            });
        });

        document.body.append(dialog);
        dialog.showModal();

        // Тот же SDK корзины, что и на чекауте; подключаем после создания контейнера.
        var script = document.createElement('script');
        script.src = 'https://api.esplc.ru/widgets/cart/app.js';
        script.onload = function () {
            if (window.eShopLogistic && typeof window.eShopLogistic.init === 'function') window.eShopLogistic.init();
        };
        script.onerror = function () { status.textContent = msg('WIDGET_ERROR'); };
        dialog.append(script);

        search();
        return dialog;
    };

    BX.EShopLogistic.AdminDelivery = {
        open: function (orderId) {
            orderId = parseInt(orderId, 10) || 0;
            if (!orderId || state.busy) return;
            if (state.dialog && state.orderId === orderId) {
                state.dialog.showModal();
                return;
            }
            state.busy = true;
            state.orderId = orderId;
            run('begin', {orderId: orderId}).then(function (context) {
                state.dialog = build(context);
            }, function (error) {
                showError(error.message);
            }).then(function () {
                state.busy = false;
            });
        },
        restoreAfterReload: function (orderId) {
            if (sessionStorage.getItem(RESTART_KEY + orderId) === '1') {
                sessionStorage.removeItem(RESTART_KEY + orderId);
                this.open(orderId);
            }
        }
    };

    // "Начать новый расчёт" перезагружает страницу заказа (sale_order_view/edit.php?ID=...)
    BX.ready(function () {
        var orderId = new URLSearchParams(window.location.search).get('ID');
        if (orderId) BX.EShopLogistic.AdminDelivery.restoreAfterReload(orderId);
    });
})();
