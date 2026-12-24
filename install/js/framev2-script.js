let init_esl = false
let search_city = false
let global_check = false
let first_load = true
let button_click = false
let add_frame_esl
let servicesLoad = false
let eslAddressChanged = false
// eslRun() может вызываться повторно на каждый onAjaxSuccess, пока global_check не
// станет true (виджет ещё не отрисовал свои поля) - без этого флага каждый такой вызов
// навешивал бы ещё одну копию обработчика onAjaxSuccess внутри eslRun(), и калькулятор
// доставки пересчитывался бы N раз на одно и то же AJAX-обновление чекаута.
let eslRunAjaxSuccessBound = false
let widgetWatchdogTimer = null
let eslWidgetButtonBound = false

// Скрипт работает внутри чужого чекаута: наши обработчики вызываются из BX.ajax
// (onAjaxSuccess), из патча XMLHttpRequest/fetch, из колбэков sale.order.ajax. Исключение,
// вылетевшее из них, ломает не только калькулятор, но и сам чекаут клиента (обработка
// AJAX-ответа обрывается, лоадер не снимается и т.п.). Поэтому каждая точка входа
// оборачивается в eslSafe: ошибка пишется в консоль и дальше не пробрасывается.
function eslLogError(e) {
    try { console.error('ESL:', e) } catch (_) {}
}

function eslSafe(fn) {
    return function () {
        try {
            let result = fn.apply(this, arguments)
            if (result && typeof result.then === 'function') {
                result.then(null, eslLogError)
            }
            return result
        } catch (e) {
            eslLogError(e)
        }
    }
}

function eslOn(target, name, fn) {
    if (target && target.addEventListener) {
        target.addEventListener(name, eslSafe(fn))
    }
}

function eslOnCustom(target, name, fn) {
    if (window.BX && BX.addCustomEvent) {
        BX.addCustomEvent(target, name, eslSafe(fn))
    }
}

function eslMessage(code) {
    return (window.BX && BX.message) ? BX.message(code) : ''
}

// Диагностика для разработчика сайта. Калькулятор работает внутри чужого шаблона
// оформления заказа: если в шаблоне нет нужного поля или блока, раньше он просто молча
// не запускался или через 30 с показывал «Ошибка при расчёте». Теперь в консоль
// (console.warn, с префиксом «ESL:») пишется, чего именно не хватает и где это взять.
// Каждое сообщение - один раз за загрузку страницы.
let eslDiagShown = {}
let eslDiagState = {onLoadApp: false, widgetRequests: 0, lastWidgetError: '', missing: []}

function eslDiagText(code, replace) {
    let text = eslMessage(code) || code
    if (replace) {
        Object.keys(replace).forEach(function (k) { text = text.split('#' + k + '#').join(String(replace[k])) })
    }
    return text
}

function eslDiag(id, code, replace, extra) {
    if (eslDiagShown[id]) return
    eslDiagShown[id] = true
    try {
        let text = 'ESL: ' + eslDiagText(code, replace)
        if (extra !== undefined) console.warn(text, extra)
        else console.warn(text)
    } catch (_) {}
}

// Проверка check() не прошла: элементы могут появиться чуть позже (первый AJAX-ответ
// чекаута), поэтому пишем только если через 5 с их так и нет.
let eslDiagCheckTimer = null
function eslDiagMissingLater(missing) {
    eslDiagState.missing = missing
    if (eslDiagCheckTimer) return
    eslDiagCheckTimer = setTimeout(function () {
        eslDiagCheckTimer = null
        try {
            eslDiagState.missing.forEach(function (m) { eslDiag('missing:' + m, 'ESHOP_LOGISTIC_DIAG_MISSING_' + m) })
        } catch (_) {}
    }, 5000)
}
function eslDiagMissingCancel() {
    eslDiagState.missing = []
    if (eslDiagCheckTimer) { clearTimeout(eslDiagCheckTimer); eslDiagCheckTimer = null }
}

// Виджет показал ошибку (блок .eshoplogistic-theme-error-state): текст - ответ API.
// «Доступ запрещён» - API не принял ключ для домена страницы (виджет отправляет ключ вместе
// с отметкой домена), «ключ ...» - такого ключа нет.
function eslDiagWidgetError(text) {
    text = String(text || '').trim()
    eslDiagState.lastWidgetError = text
    let host = ''
    try { host = window.location.host } catch (_) {}
    if (/Доступ запрещ/i.test(text)) {
        eslDiag('key:403', 'ESHOP_LOGISTIC_DIAG_KEY_DOMAIN', {HOST: host || '-'})
    } else if (/ключ/i.test(text)) {
        eslDiag('key:422', 'ESHOP_LOGISTIC_DIAG_KEY_INVALID', {HOST: host || '-', MESSAGE: text})
    } else {
        eslDiag('widget:' + text, 'ESHOP_LOGISTIC_DIAG_WIDGET_ERROR', {MESSAGE: text || '-'})
    }
}

// Виджет (api.esplc.ru) при неверном "Ключе widget" ничего не бросает как JS-ошибку и
// не диспатчит ни одно из своих кастомных событий - просто вечно висит в состоянии
// загрузки. #eslCalcErrorMsg - видимый плейсхолдер внутри самой карточки способа
// доставки (см. componentorder.php), а не внутри #eShopLogisticWidgetCart, который до
// открытия попапа скрыт через display:none.
function eslShowWidgetError() {
    let box = document.getElementById('eslCalcErrorMsg')
    if (!box) return
    box.textContent = eslMessage('ESHOP_LOGISTIC_WIDGET_CALC_ERROR')
    box.style.display = 'block'
}

function eslClearWidgetError() {
    let box = document.getElementById('eslCalcErrorMsg')
    if (box) box.style.display = 'none'
}

function eslStartWidgetWatchdog() {
    if (widgetWatchdogTimer) clearTimeout(widgetWatchdogTimer)

    function fire(retriesLeft) {
        let btn = document.getElementById('container_widget_esl_button')
        let box = document.getElementById('eslCalcErrorMsg')
        let buttonStuck = btn && btn.classList.contains('loading-esl')

        // #eslCalcErrorMsg рисуется Bitrix-ом отдельно от #eShopLogisticWidgetCart и может
        // на момент первой проверки ещё не оказаться в DOM - вместо того чтобы сразу
        // сдаваться, дожидаемся его появления повторными попытками в течение ~5 секунд.
        if (!box) {
            if (retriesLeft > 0) {
                widgetWatchdogTimer = setTimeout(eslSafe(function () { fire(retriesLeft - 1) }), 500)
            }
            return
        }

        if (buttonStuck || !servicesLoad) {
            if (btn) btn.classList.remove('loading-esl')
            eslShowWidgetError()
            let reason = !document.getElementById('eShopLogisticWidgetCart') ? 'ESHOP_LOGISTIC_DIAG_TIMEOUT_NO_CONTAINER'
                : !eslDiagState.onLoadApp ? 'ESHOP_LOGISTIC_DIAG_TIMEOUT_NO_APP'
                : !eslDiagState.widgetRequests ? 'ESHOP_LOGISTIC_DIAG_TIMEOUT_NO_REQUESTS'
                : 'ESHOP_LOGISTIC_DIAG_TIMEOUT_NO_SERVICES'
            eslDiag('timeout', reason, {MESSAGE: eslDiagState.lastWidgetError || '-'})
        }
    }

    widgetWatchdogTimer = setTimeout(eslSafe(function () { fire(10) }), 30000)
}

// Не полагаемся на 'DOMContentLoaded' ниже по файлу: если этот скрипт подгружается уже
// после того, как это событие произошло (например, блок доставки перерисован по AJAX),
// слушатель 'DOMContentLoaded' никогда не сработает - событие задним числом не вызывается.
// Поэтому вотчдог стартует сам по себе, независимо от остального кода файла и порядка
// загрузки: как только контейнер виджета появляется в DOM - запускаем 30-секундный отсчёт.
;(function eslWaitForWidgetContainer() {
    if (document.getElementById('eShopLogisticWidgetCart')) {
        eslStartWidgetWatchdog()
    } else {
        setTimeout(eslWaitForWidgetContainer, 200)
    }
})()

function init_popup(){
    button_click = true
}

function isHidden(el) {
    var style = window.getComputedStyle(el);
    return (style.display === 'none')
}

function isNumeric(value) {
    return /^-{0,1}\d+$/.test(value);
}

(function () {
    let esl = {
        items: {
            widget_id: 'eShopLogisticWidgetCart',
            esldata_field_id: 'widgetCityEsl',
            esldata_offers_id: 'widgetOffersEsl',
            esldata_payments_id: 'widgetPaymentEsl',
            esl_button_id: 'container_widget_esl_button',
            sender_cities_id: 'widgetSenderCitiesEsl',
        },
        current: {payment_id: null, delivery_id: null},
        widget_offers: '',
        widget_city: {name: null, type: null, fias: null, services: {}},
        widget_payment: {key: ''},
        esldata_value: {},
        // Город отправки (FIAS), выбранный в окне виджета (см. initSenderCitySelect). Пусто -
        // `from` в виджет не передаётся, и он считает от города из ЛК eShopLogistic.
        from: '',
        fromInitialized: false,
        withFrom: function (params) {
            if (this.from) {
                params.from = this.from
            }
            return params
        },
        request: function (action) {
            return new Promise(function (resolve, reject) {
                BX.EShopLogistic.OrderAjaxComponent.sendRequest('refreshOrderAjax', action);
            })
        },
        check: function () {
            let check = true
            let missing = []

            const esldata = document.getElementById(this.items.esldata_field_id)
            const current_payment = document.querySelector('input[name=PAY_SYSTEM_ID]:checked')
            if (esldata) {
                this.esldata_value = esldata.value
                window.esldata_value = esldata.value
            } else if (window.esldata_value) {
                this.esldata_value = window.esldata_value
            } else {
                check = false
                missing.push('CITY')
            }
            if (!current_payment) {
                check = false
                missing.push('PAYMENT')
            } else {
                this.current.payment_id = current_payment.value
            }
            // Контейнер виджета и эти поля выводятся только при первой загрузке страницы
            // (см. printFrameHtmlField в componentorder.php) - без них prepare()/run() упадут.
            if (!document.getElementById(this.items.widget_id)
                || !document.getElementById(this.items.esldata_offers_id)
                || !document.getElementById(this.items.esldata_payments_id)) {
                check = false
                missing.push('FRAME')
            }
            global_check = check
            if (check) eslDiagMissingCancel()
            else eslDiagMissingLater(missing)

            return check
        },
        prepare: function () {

            const eslJson = function (id, value) {
                try {
                    return JSON.parse(value)
                } catch (e) {
                    eslDiag('json:' + id, 'ESHOP_LOGISTIC_DIAG_BAD_JSON', {ID: id}, value)
                    throw e
                }
            }
            const payments = eslJson(this.items.esldata_payments_id, document.getElementById(this.items.esldata_payments_id).value)
            const terminal = document.getElementById('terminalEsl')
            const to = eslJson(this.items.esldata_field_id, this.esldata_value)
            this.widget_offers = document.getElementById(this.items.esldata_offers_id).value
            this.widget_city.type = to.type
            this.widget_city.name = to.name
            this.widget_city.fias = to.fias
            this.widget_city.services = to.services
            this.widget_payment = (this.current.payment_id) ? this.current.payment_id : 'card'

            let current_payment = this.current.payment_id
            if (current_payment) {
                for (const [key, value] of Object.entries(payments)) {
                    if (key.indexOf(current_payment) != -1) {
                        this.widget_payment = value
                    }
                }
            }

            if(isNumeric(this.widget_payment))
                this.widget_payment = 'card'

            // Город, выбранный раньше (сервер отдаёт его в data-selected), нужен уже
            // первому расчёту виджета - ещё до того, как будет создано окно со списком.
            if (!this.fromInitialized) {
                const senderCities = document.getElementById(this.items.sender_cities_id)
                this.from = (senderCities && senderCities.dataset.selected) ? senderCities.dataset.selected : ''
                this.fromInitialized = true
            }

        },
        run: async function (reload = '') {
            if (!this.check()) {
                return false
            }
            const widget = document.getElementById(this.items.widget_id)
            this.prepare()

            let settlement = this.widget_city
            let params = {
                offers: this.widget_offers,
                payment: this.widget_payment
            }

            if (reload.length !== 0) {
                switch (reload) {
                    case 'offers':
                        let offers = await this.request('cart=1')
                        params = {
                            offers: JSON.stringify(offers)
                        }
                        break
                    case 'payment':
                        params = {
                            offers: this.widget_offers,
                            payment: this.widget_payment
                        }
                        break
                    case 'city':
                        settlement = this.widget_city

                }
                widget.dispatchEvent(new CustomEvent('eShopLogisticWidgetCart:updateParamsRequest', {
                    detail: {
                        settlement: settlement,
                        requestParams: this.withFrom(params)
                    }
                }))
            } else {
                eslOn(widget, 'eShopLogisticWidgetCart:onLoadApp', (event) => {
                    widget.dispatchEvent(new CustomEvent('eShopLogisticWidgetCart:updateParamsRequest', {
                        detail: {
                            settlement: settlement,
                            requestParams: this.withFrom(params)
                        }
                    }))
                })
            }
        },
        confirm: async function (response) {
            //document.getElementById('widgetDeliveriesEsl').value = ''
            let deliveryMethods = {};
            let esldata = {
                price: 0,
                time: '',
                name: response.service.name,
                key: response.service.code,
                mode: response.typeDelivery,
                address: '',
                comment: '',
                deliveryMethods: '',
                selectPvz: '',
                // Сервер считает итоговую цену и сохраняет склад отправки по этому городу
                // (ComponentOrder::getWidgetSenderCity)
                from: this.from
            }

            if(document.getElementById('terminalEsl') && document.getElementById('terminalEsl').value){
                esldata.selectPvz = document.getElementById('terminalEsl').value
            }

            if (response.service.comment) {
                esldata.comment = response.service.comment
            }

            if (response.service.responseData) {
                deliveryMethods = response.service.responseData
            }

            let methodData = (esldata.key === 'postrf') ? deliveryMethods.terminal : deliveryMethods[esldata.mode]
            if (!methodData || !methodData.price || !methodData.time) {
                eslDiag('method:' + esldata.key + ':' + esldata.mode, 'ESHOP_LOGISTIC_DIAG_NO_METHOD',
                    {SERVICE: esldata.key, MODE: esldata.mode}, response.service)
                return
            }
            esldata.price = methodData.price.value
            esldata.time = methodData.time.value
            esldata.unit = methodData.time.unit
            // Тариф, выбранный покупателем в виджете ({code, name}) - сервер сохранит его
            // в ESHOPLOGISTIC_SHIPPING_METHODS.terminal_tarrif для формы выгрузки заказа
            if (methodData.tariff && methodData.tariff.code !== undefined) {
                esldata.tariff = {code: methodData.tariff.code, name: methodData.tariff.name || ''}
            }

            if (response[esldata.mode]) {
                esldata.address = response[esldata.mode].code + ' ' + response[esldata.mode].address
            }

            await this.request(JSON.stringify(esldata))

        },
        setTerminal: function (response) {
            const terminal = document.getElementById('terminalEsl'),
                info = document.getElementById('eslogisticDescription')

            if(!terminal)
                return false


            terminal.value = response.code + ', ' + response.address
            if (info) {
                info.innerHTML = eslMessage('ESHOP_LOGISTIC_FRAME_PVZ')+': ' + response.address
            }

            let addressRequar = document.getElementById('eslogic-address-requar');
            if (addressRequar && addressRequar.value && addressRequar.value !== '0') {
                let locationFields = document.getElementById('eslogic-location-fields');
                let locationIds = (locationFields && locationFields.value) ? locationFields.value.split(',').map(s => s.trim()) : [];
                const addressRequarArr = addressRequar.value.split(',')
                addressRequarArr.forEach((val) => {
                    val = val.trim();
                    if (locationIds.indexOf(val) !== -1) return;
                    let field = document.querySelector('[name=ORDER_PROP_'+val+']');
                    if (field) {
                        field.value = response.address;
                    } else {
                        eslDiag('addr:' + val, 'ESHOP_LOGISTIC_DIAG_ADDRESS_FIELD', {ID: val})
                    }
                })
            }
        },
        error: function (response) {
            console.error('ESL: request error', response)
        },
    }

    // Выбор города отправки в окне виджета (как в МС): список приходит из
    // componentorder.php::frameHtmlField (#widgetSenderCitiesEsl) только если в настройках
    // модуля заданы "Города отправки". Смена города пересчитывает виджет с новым `from`.
    function initSenderCitySelect() {
        let input = document.getElementById(esl.items.sender_cities_id)
        if (!input || document.getElementById('eslSenderCityBox')) return null

        let cities = []
        try {
            cities = JSON.parse(input.value || '[]')
        } catch (e) {
            return null
        }
        if (!Array.isArray(cities) || cities.length < 2) return null

        let selected = esl.from

        let box = document.createElement('div')
        box.id = 'eslSenderCityBox'
        box.className = 'esl-sender-city'

        let label = document.createElement('label')
        label.className = 'esl-sender-city__label'
        label.htmlFor = 'eslSenderCitySelect'
        label.textContent = eslMessage('ESHOP_LOGISTIC_FRAME_SENDER_CITY')
        box.appendChild(label)

        let select = document.createElement('select')
        select.id = 'eslSenderCitySelect'
        select.className = 'esl-sender-city__select'
        cities.forEach(function (city, index) {
            let option = document.createElement('option')
            option.value = city.fias || ''
            option.textContent = city.name
            if (selected ? city.fias === selected : index === 0) option.selected = true
            select.appendChild(option)
        })
        eslOn(select, 'change', function () {
            esl.from = select.value
            esl.run('from')
        })
        box.appendChild(select)

        return box
    }

    esl.run = eslSafe(esl.run)
    esl.confirm = eslSafe(esl.confirm)
    esl.setTerminal = eslSafe(esl.setTerminal)
    eslRun = eslSafe(eslRun)
    eslBindAddressChange = eslSafe(eslBindAddressChange)
    initWidgetPopup = eslSafe(initWidgetPopup)
    validate = eslSafe(validate)

    function eslBindAddressChange() {
        var addressRequar = document.getElementById('eslogic-address-requar');
        if (!addressRequar || !addressRequar.value || addressRequar.value === '0') return;
        var locationFields = document.getElementById('eslogic-location-fields');
        var locationIds = (locationFields && locationFields.value) ? locationFields.value.split(',').map(function(s){ return s.trim(); }) : [];
        var ids = addressRequar.value.split(',');
        ids.forEach(function(id) {
            id = id.trim();
            // LOCATION-поля обслуживает Bitrix - не привязываем change listener
            if (locationIds.indexOf(id) !== -1) return;
            var field = document.querySelector('[name="ORDER_PROP_' + id + '"]');
            if (!field && id !== '') {
                eslDiag('addr:' + id, 'ESHOP_LOGISTIC_DIAG_ADDRESS_FIELD', {ID: id})
            }
            if (field && !field.dataset.eslChangeBound) {
                field.dataset.eslChangeBound = '1';
                eslOn(field, 'change', function() {
                    eslAddressChanged = true;
                    BX.Sale.OrderAjaxComponent.sendRequest();
                });
            }
        });
    }

    function eslRun() {
        if (eslRunAjaxSuccessBound) {
            return
        }
        eslRunAjaxSuccessBound = true

        const delivery = document.querySelector('input[name=DELIVERY_ID]')
        esl.run()

        eslOnCustom(window, 'onAjaxSuccess', function (e, t) {
            // t.url обычно содержит query-параметры поиска (?q=...), поэтому строгое
            // сравнение с путём компонента никогда не совпадает - ищем подстроку.
            if (typeof t.url === 'string' && t.url.indexOf('/sale.location.selector.search/get.php') !== -1){
                search_city = true
                first_load = false
            }

            if (eslAddressChanged) {
                eslAddressChanged = false;
                setTimeout(function () {
                    esl.run('city')
                }, 500);
            } else if (!init_esl && e.order && search_city) {
                setTimeout(function () {
                    esl.run('city')
                    search_city = false
                },2500);
            } else if (!init_esl && e.order) {
                esl.run('payment')
            } else if (t.method === 'POST'){
                esl.run('reload')
            }

            initWidgetPopup(false)
            validate()
            init_esl = false
        });
    }

    function initWidgetPopup(init) {
        let popup = document.getElementById('widget_esl_frame')
        if (init && !popup) {
            let content = BX('eShopLogisticWidgetCart')
            let senderCityBox = initSenderCitySelect()
            if (senderCityBox) {
                let wrapper = document.createElement('div')
                wrapper.className = 'esl-widget-popup-content'
                content.parentNode.insertBefore(wrapper, content)
                wrapper.appendChild(senderCityBox)
                wrapper.appendChild(content)
                content = wrapper
            }
            add_frame_esl = new BX.PopupWindow("widget_esl_frame", null, {
                content: content,
                closeIcon: {right: "20px", top: "10px"},
                titleBar: {
                    content: BX.create("span", {
                        html: '<b>'+eslMessage('ESHOP_LOGISTIC_FRAME_POPUP_TITLE')+'</b>',
                        'props': {'className': 'access-title-bar'}
                    })
                },
                zIndex: 0,
                offsetLeft: 0,
                offsetTop: 1,
                lightShadow: true,
                closeByEsc: true,
                overlay: {
                    backgroundColor: 'black', opacity: '80'
                },
                autoHide: true,
                draggable: {restrict: false},
                buttons: [
                    new BX.PopupWindowButton({
                        text: eslMessage('ESHOP_LOGISTIC_FRAME_SELECT'),
                        className: "webform-button-link-cancel",
                        events: {
                            click: function () {
                                this.popupWindow.close();
                            }
                        }
                    })
                ]
            });
        }
        // Делегируем на document вместо прямого bind на кнопку: блок доставки пересобирается
        // на каждый AJAX-рефреш чекаута (см. комментарий у eslStartWidgetWatchdog), а
        // initWidgetPopup() вызывается на каждый onAjaxSuccess - прямой bind на сам узел кнопки
        // накапливал бы по новому обработчику на каждый такой вызов. Навешиваем один раз и
        // без jQuery - на сайте клиента его может не быть.
        if (!eslWidgetButtonBound) {
            eslWidgetButtonBound = true
            eslOn(document, 'click', function (event) {
                if (!event.target || !event.target.closest || !event.target.closest('.container_widget_esl_button')) return
                first_load = true
                if (add_frame_esl) add_frame_esl.show()
            })
        }
    }

    eslOn(window, 'load', function (event) {
        eslRun()
        eslBindAddressChange()
    });

    eslOnCustom(window, 'onAjaxSuccess', function (e, t) {
        if(!global_check){
            eslRun()
        }
        eslBindAddressChange()

        // Блок "Доставка" на каждый AJAX-рефреш чекаута пересобирается заново (новый
        // #eShopLogisticWidgetCart/#eslCalcErrorMsg с тем же id вместо старого) - вотчдог,
        // запущенный один раз при первой загрузке, к этому моменту уже целится в удалённый
        // из DOM узел. Перезапускаем его на каждый рефреш, чтобы он всегда проверял
        // актуальный, а не устаревший элемент.
        // Важно: onAjaxSuccess - общее событие чекаута, срабатывает на ЛЮБОЙ AJAX на
        // странице (смена оплаты, купон и т.п.), а не только на действия виджета. Если
        // виджет уже успешно отработал (servicesLoad === true), нельзя сбрасывать этот
        // флаг и перезапускать вотчдог заново - иначе первое же постороннее AJAX-действие
        // после успешной загрузки виджета ошибочно покажет ошибку через 30 секунд.
        if (!servicesLoad && document.getElementById('eShopLogisticWidgetCart')) {
            eslClearWidgetError()
            eslStartWidgetWatchdog()
        }
    })

    eslOn(document, 'DOMContentLoaded', () => {


        const root = document.getElementById('eShopLogisticWidgetCart');

        if (!root) {
            console.warn('ESL: Widget key is not set. Widget will not be initialized.');
            return;
        }

        eslStartWidgetWatchdog()

        // Запросы виджета к модулю (widgetData) видим через PerformanceObserver: глобальные
        // fetch и XMLHttpRequest страницы модуль не оборачивает (иначе модуль попадал в стек
        // ошибок чужих запросов сайта - CORS, блокировщики и т.п.). Запись приходит по
        // окончании запроса. Запрос, начатый после загрузки служб (смена города, товаров,
        // оплаты), - новый расчёт: снова ждём службы и перезапускаем наблюдение за зависанием.
        let eslServicesLoadedAt = -1
        if (window.PerformanceObserver) {
            try {
                new PerformanceObserver(eslSafe(function (list) {
                    list.getEntries().forEach(function (entry) {
                        if (!entry.name || entry.name.indexOf('widgetData') === -1) return
                        eslDiagState.widgetRequests++
                        if (servicesLoad && entry.startTime <= eslServicesLoadedAt) return
                        if (servicesLoad) {
                            servicesLoad = false
                            eslClearWidgetError()
                        }
                        eslStartWidgetWatchdog()
                    })
                })).observe({type: 'resource'})
            } catch (e) {}
        }

        // Виджет показал ошибку (например, API не принял ключ - «Доступ запрещён»). Прокси
        // модуля (widgetData) сам проверяет ключ и запоминает отказ, тогда профили модуля
        // при следующем расчёте недоступны. Один раз обновляем форму заказа, чтобы пункт
        // «Калькулятор доставки eShopLogistic» сразу пропал, а Битрикс выбрал другую доставку
        // (если ключ не помечен - пункт остаётся). Причину пишем в консоль.
        let eslKeyRejectHandled = false
        let eslWatchWidgetError = eslSafe(function () {
            let box = root.querySelector('.eshoplogistic-theme-error-state')
            if (!box || eslKeyRejectHandled) return
            eslKeyRejectHandled = true
            let textEl = box.querySelector('.eshoplogistic-theme-error-state__text')
            eslDiagWidgetError((textEl || box).textContent)
            if (widgetWatchdogTimer) clearTimeout(widgetWatchdogTimer)
            eslClearWidgetError()
            if (BX.Sale && BX.Sale.OrderAjaxComponent && typeof BX.Sale.OrderAjaxComponent.sendRequest === 'function') {
                BX.Sale.OrderAjaxComponent.sendRequest()
            }
        })
        if (window.MutationObserver) {
            new MutationObserver(eslWatchWidgetError).observe(root, {childList: true, subtree: true})
        }
        eslWatchWidgetError()

        window.addEventListener('error', eslSafe(function (e) {
            if (!e.filename || e.filename.indexOf('api.esplc.ru') === -1) return
            eslShowWidgetError()
        }), true)

        eslOn(root, 'eShopLogisticWidgetCart:onLoadApp', (event) => {
            eslDiagState.onLoadApp = true
            setTimeout(function () {
                if(servicesLoad !== true){
                    esl.run('city')
                    servicesLoad = true
                }
            },5000);

        });

        eslOn(root, 'eShopLogisticWidgetCart:onSelectedService', (event) => {
            let data = event.detail
            if (typeof data.terminal == 'object') {
                esl.setTerminal(data.terminal)
                esl.confirm(data)
                add_frame_esl.close()
                setTimeout(function () {
                    waitForElm('#terminalEsl').then((elm) => {
                        esl.setTerminal(data.terminal)
                        validate()
                    });
                }, 100)
            }
            // typeEvent: 'trigger' - виджет сам переэмитит выбор после каждой перезагрузки сервисов (смена города и т.п.),
            // без фильтра это вызывает confirm -> ajax -> ререндер блока доставки -> виджет переинициализируется -> новый trigger -> бесконечный цикл
            if(data.typeDelivery === 'door' && data.typeEvent !== 'trigger') {
                if(document.getElementById('terminalEsl')){
                    document.getElementById('terminalEsl').value = ''
                }
                if(document.getElementById('eslogisticDescription')){
                    document.getElementById('eslogisticDescription').innerHTML = ''
                }
                esl.confirm(data)
                add_frame_esl.close()
            }
        })

        eslOn(root, 'eShopLogisticWidgetCart:onAllServicesLoaded', (event) => {
            servicesLoad = true
            eslServicesLoadedAt = (window.performance && performance.now) ? performance.now() : 0
            if (widgetWatchdogTimer) { clearTimeout(widgetWatchdogTimer); widgetWatchdogTimer = null }

            // Это событие наступает и когда с неверным ключом виджет фактически ничего не
            // смог посчитать - просто с пустым списком служб. Кнопка перестаёт "грузиться",
            // но стоимость так и остаётся пустой без всякого объяснения. Пустой список
            // считаем таким же сбоем, как и таймаут.
            let hasServices = Array.isArray(event.detail) ? event.detail.length > 0 : !!event.detail
            if (hasServices) {
                eslClearWidgetError()
            } else {
                eslShowWidgetError()
            }

            initWidgetPopup(true)

            if(document.getElementById("container_widget_esl_button")){
                document.getElementById("container_widget_esl_button").classList.remove("loading-esl");
                addEventListener("click", (event) => {
                    init_popup()
                })
            }

            if(document.getElementsByClassName("eslog-deliverey-desc")[0]){
                let countDelivery = event.detail.length
                let nameDelivery = ''
                if (event.detail) {
                    for (const [key, value] of Object.entries(event.detail)) {
                        if (value.name) {
                            if(key == 0){
                                nameDelivery = value.name
                            }else{
                                nameDelivery += ', '+value.name
                            }
                        }
                    }
                }

                let descriptionTerminal = eslMessage("ESHOP_LOGISTIC_TERMINAL_DESC_1")
                descriptionTerminal += ' '+countDelivery
                if (countDelivery == 1) {
                    descriptionTerminal += ' '+eslMessage("ESHOP_LOGISTIC_TERMINAL_DESC_2")
                }else if(countDelivery > 1 && countDelivery < 5){
                    descriptionTerminal += ' '+eslMessage("ESHOP_LOGISTIC_TERMINAL_DESC_5")
                }else{
                    descriptionTerminal += ' '+eslMessage("ESHOP_LOGISTIC_TERMINAL_DESC_3")
                }
                descriptionTerminal += '<br>'+nameDelivery


                if(countDelivery === 0)
                    descriptionTerminal = ''


                document.getElementsByClassName("eslog-deliverey-desc")[0].innerHTML = descriptionTerminal

            }


            if(isHidden(document.getElementById('widget_esl_frame'))){
                first_load = false
            }else{
                first_load = true
            }

            // Служба в виджете не выбрана: в итогах "не выбрана" (при DELIVERY_PRICE = 0 шаблон пишет
            // "бесплатно"; пустая строка - NaN, выводится DELIVERY_PRICE_FORMATED). Только если отмечен
            // пункт калькулятора: у другой выбранной доставки итоги не трогаем.
            const eslSelected = BX.Sale.OrderAjaxComponent.getSelectedDelivery ? BX.Sale.OrderAjaxComponent.getSelectedDelivery() : null
            if(document.getElementById("widgetEslNotCalc") && (!eslSelected || String(eslSelected.DESCRIPTION || '').indexOf('widgetEslNotCalc') !== -1)){
                BX.Sale.OrderAjaxComponent.result.TOTAL.DELIVERY_PRICE = ''
                BX.Sale.OrderAjaxComponent.result.TOTAL.DELIVERY_PRICE_FORMATED = eslMessage("ESHOP_LOGISTIC_TOTAL_DELIVERY_NOT_SELECTED") || "0 &#8381;"
                BX.Sale.OrderAjaxComponent.result.TOTAL.ORDER_TOTAL_PRICE = BX.Sale.OrderAjaxComponent.result.TOTAL.ORDER_PRICE
                BX.Sale.OrderAjaxComponent.result.TOTAL.ORDER_TOTAL_PRICE_FORMATED = formatPriceWithSpace(BX.Sale.OrderAjaxComponent.result.TOTAL.ORDER_PRICE) +" &#8381;"
                // Форматирование цены с пробелом между тысячами
                function formatPriceWithSpace(price) {
                    price = parseInt(price, 10);
                    if (isNaN(price)) return price;
                    return price.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
                }
                BX.Sale.OrderAjaxComponent.editTotalBlock()
            }

        })

        eslOn(root, 'eShopLogisticWidgetCart:onSelectTypeDelivery', (event) => {
        })

        eslOn(root, 'eShopLogisticWidgetCart:onInvalidSettlementCode', () => {
            console.error('ESL: ' + eslDiagText('ESHOP_LOGISTIC_DIAG_INVALID_CITY_CODE'), {city: esl.widget_city, payment: esl.widget_payment, offers: esl.widget_offers})
            servicesLoad = true
            if (widgetWatchdogTimer) { clearTimeout(widgetWatchdogTimer); widgetWatchdogTimer = null }
        })

        eslOn(root, 'eShopLogisticWidgetCart:onInvalidName', () => {
            console.error('ESL: ' + eslDiagText('ESHOP_LOGISTIC_DIAG_INVALID_CITY_NAME'), {city: esl.widget_city, payment: esl.widget_payment, offers: esl.widget_offers})
            servicesLoad = true
            if (widgetWatchdogTimer) { clearTimeout(widgetWatchdogTimer); widgetWatchdogTimer = null }
        })

        eslOn(root, 'eShopLogisticWidgetCart:onInvalidServices', () => {
            console.error('ESL: ' + eslDiagText('ESHOP_LOGISTIC_DIAG_INVALID_SERVICES'), {city: esl.widget_city, payment: esl.widget_payment, offers: esl.widget_offers})
            servicesLoad = true
            if (widgetWatchdogTimer) { clearTimeout(widgetWatchdogTimer); widgetWatchdogTimer = null }
        })

        eslOn(root, 'eShopLogisticWidgetCart:onInvalidPayment', () => {
            console.error('ESL: ' + eslDiagText('ESHOP_LOGISTIC_DIAG_INVALID_PAYMENT'), {city: esl.widget_city, payment: esl.widget_payment, offers: esl.widget_offers})
            servicesLoad = true
            if (widgetWatchdogTimer) { clearTimeout(widgetWatchdogTimer); widgetWatchdogTimer = null }
        })

        eslOn(root, 'eShopLogisticWidgetCart:onInvalidOffers', () => {
            console.error('ESL: ' + eslDiagText('ESHOP_LOGISTIC_DIAG_INVALID_OFFERS'), {city: esl.widget_city, payment: esl.widget_payment, offers: esl.widget_offers})
            servicesLoad = true
            if (widgetWatchdogTimer) { clearTimeout(widgetWatchdogTimer); widgetWatchdogTimer = null }
        })

        eslOn(root, 'eShopLogisticWidgetCart:onNotAvailableServices', (event) => {
            console.error('ESL: ' + eslDiagText('ESHOP_LOGISTIC_DIAG_NOT_AVAILABLE'), event.detail, {city: esl.widget_city})
            servicesLoad = true
            if (widgetWatchdogTimer) { clearTimeout(widgetWatchdogTimer); widgetWatchdogTimer = null }
            eslShowWidgetError()
        })
    })

    function validate() {
        let fieldTerminal = document.getElementById('terminalEsl')
        let nameErrorDiv = 'errorPvzEsl'
        let cityNotFound = document.querySelector('.eslog-city-not-found')
        if(fieldTerminal){
            if (!fieldTerminal.value && !cityNotFound) {
                let element = document.createElement('div')
                element.id = nameErrorDiv
                element.innerHTML = eslMessage('ESHOP_LOGISTIC_FRAME_ERROR_PVZ')
                if(!document.getElementById(nameErrorDiv))
                    fieldTerminal.parentNode.insertBefore(element, fieldTerminal)
            }else {
                if(document.getElementById(nameErrorDiv))
                    document.getElementById(nameErrorDiv).remove()
            }
        }
    }

    function waitForElm(selector) {
        return new Promise(resolve => {
            if (document.querySelector(selector)) {
                return resolve(document.querySelector(selector));
            }

            const observer = new MutationObserver(mutations => {
                if (document.querySelector(selector)) {
                    observer.disconnect();
                    resolve(document.querySelector(selector));
                }
            });

            observer.observe(document.body, {
                childList: true,
                subtree: true
            });
        });
    }


})();


// Вне IIFE выше: при включённом объединении JS Bitrix склеивает скрипты в один файл,
// и исключение на верхнем уровне (например, BX ещё не загружен) оборвало бы весь бандл.
(function () {
    'use strict';

    if (!window.BX || !BX.namespace) {
        return;
    }

    BX.namespace('BX.EShopLogistic.OrderAjaxComponent');

    /** true, если в ответе чекаута служба eShopLogistic помечена сервером как недоступная
     * (ComponentOrder: eslog-service-not-configured) или не рассчитанная (widgetEslNotCalc). */
    function eslServerRejectedSelection(result) {
        var list = result && result.order && result.order.DELIVERY;
        if (!list) {
            return false;
        }
        var keys = Object.keys(list);
        for (var i = 0; i < keys.length; i++) {
            var desc = String((list[keys[i]] && list[keys[i]].DESCRIPTION) || '');
            if (desc.indexOf('eslog-service-not-configured') !== -1 || desc.indexOf('widgetEslNotCalc') !== -1) {
                return true;
            }
        }
        return false;
    }

    function formatPriceWithSpace(price) {
        price = parseInt(price, 10);
        if (isNaN(price)) return price;
        return price.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
    }

    function endLoader() {
        try {
            BX.Sale.OrderAjaxComponent.endLoader();
        } catch (e) {
            eslLogError(e);
        }
    }

    BX.EShopLogistic.OrderAjaxComponent = {

        sendRequest: function (action, actionData) {
            if (!BX.Sale || !BX.Sale.OrderAjaxComponent || !BX.Sale.OrderAjaxComponent.startLoader())
                return;

            // Лоадер чекаута уже показан - любая ошибка ниже без endLoader() оставила бы
            // покупателя с вечно крутящимся чекаутом.
            try {
                BX.Sale.OrderAjaxComponent.firstLoad = false;

                action = BX.type.isNotEmptyString(action) ? action : 'refreshOrderAjax';

                var eventArgs = {
                    action: action,
                    cancel: false,
                    actionData: ''
                };
                BX.Event.EventEmitter.emit('BX.Sale.OrderAjaxComponent:onBeforeSendRequest', eventArgs);
                if (eventArgs.cancel) {
                    endLoader();
                    return;
                }
                var data = BX.Sale.OrderAjaxComponent.getData(eventArgs.action, eventArgs.actionData);
                var resultEsl = JSON.parse(actionData);
                data['eslData'] = actionData;
                data['location'] = BX.Sale.OrderAjaxComponent.deliveryLocationInfo.loc
                init_esl = true;
            } catch (e) {
                eslLogError(e);
                endLoader();
                return;
            }

            BX.ajax({
                method: 'POST',
                dataType: 'json',
                url: BX.Sale.OrderAjaxComponent.ajaxUrl,
                data: data,
                onsuccess: function (result) {
                    // Подмена цены - наша «надстройка»: если она не удалась, чекаут всё равно
                    // должен обновиться штатным ответом сервера.
                    try {
                        // Сервер не принял выбор (для службы нет профиля в Битриксе - "служба
                        // недоступна", или доставка не рассчитана): цену виджета не подставляем,
                        // иначе в "Доставка" и "Итого" попадает цена недоступной службы.
                        if (!eslServerRejectedSelection(result)) {
                            result.order.TOTAL.DELIVERY_PRICE_FORMATED = resultEsl.price + ' &#8381;';
                            result.order.TOTAL.DELIVERY_PRICE = resultEsl.price;
                            result.order.TOTAL.ORDER_TOTAL_PRICE_FORMATED = formatPriceWithSpace(result.order.TOTAL.ORDER_PRICE + resultEsl.price) + " &#8381;"
                        }
                    } catch (e) {
                        eslLogError(e);
                    }

                    try {
                        if (result && result.redirect && result.redirect.length)
                            document.location.href = result.redirect;

                        switch (eventArgs.action) {
                            case 'refreshOrderAjax':
                                BX.Sale.OrderAjaxComponent.refreshOrder(result);
                                break;
                        }
                        BX.cleanNode(BX.Sale.OrderAjaxComponent.savedFilesBlockNode);
                    } catch (e) {
                        eslLogError(e);
                    } finally {
                        endLoader();
                    }
                },
                onfailure: function () {
                    console.error('ESL: sendRequest failed', action);
                    endLoader();
                }
            });
        },

    };
})();
