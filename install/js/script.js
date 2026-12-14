BX.namespace('EShopLogistic.Delivery.sale_order_ajax');

(function () {
    BX.EShopLogistic.Delivery.sale_order_ajax = {

        init: function () {
            var myMap;
            var popup;
        },

        calcFullAddress: function () {
            BX.Sale.OrderAjaxComponent.sendRequest();
        },

        getPvzList: function(profileId) {

            let locationFieldId = '';
            let locationInput = '';
            let isAddressName = false;
            let paymentInput = document.querySelector('input[name=PAY_SYSTEM_ID]:checked');

            // Всегда получаем стандартный bitrix location code как fallback
            let fallbackLocationCode = '';
            let bitrixLocId = BX.Sale.OrderAjaxComponent.deliveryLocationInfo ? BX.Sale.OrderAjaxComponent.deliveryLocationInfo.loc : '';
            if (bitrixLocId) {
                let bitrixField = document.querySelector('input[name=ORDER_PROP_' + bitrixLocId + ']');
                if (bitrixField) fallbackLocationCode = bitrixField.value;
            }

            let addressRequar =  document.getElementById('eslogic-address-requar');
            if (typeof(addressRequar) != 'undefined' && addressRequar != null) {
                if (addressRequar.value && addressRequar.value !== '0') {
                    let locationFields = document.getElementById('eslogic-location-fields');
                    let locationIds = (locationFields && locationFields.value) ? locationFields.value.split(',').map(s => s.trim()) : [];
                    // Порядок в настройке = приоритет: берём первое заполненное поле
                    // (местоположение — по коду, текстовое — по названию города),
                    // если заполненных нет — первое найденное текстовое поле на форме
                    let firstFound = null;
                    let picked = false;
                    const addressRequarArr = addressRequar.value.split(',')
                    addressRequarArr.forEach((val) => {
                        val = val.trim();
                        let el = document.querySelector('[name=ORDER_PROP_'+val+']');
                        if (picked || typeof(el) == 'undefined' || el == null) return;
                        let isLocation = locationIds.indexOf(val) !== -1;
                        if (!isLocation && !firstFound) firstFound = el;
                        if (el.value && el.value.trim() !== '') {
                            picked = true;
                            locationInput = el;
                            isAddressName = !isLocation;
                            if (isLocation) locationFieldId = val;
                        }
                    })
                    if (!picked && firstFound) {
                        locationInput = firstFound;
                        isAddressName = true;
                    }
                }
            }

            if(!locationInput){
                locationFieldId = bitrixLocId;
                locationInput = document.querySelector('input[name=ORDER_PROP_'+locationFieldId+']')
                isAddressName = false;
            }

            if(!locationInput){
                var request = BX.ajax.runAction('eshoplogistic:delivery.api.ajaxhandler.getDefaultCity');

                request.then(function(response){
                    locationInput = response.data[0]
                    BX.EShopLogistic.Delivery.sale_order_ajax.initPvzList(locationFieldId, locationInput, paymentInput, profileId, false, '')
                });
            }else{
                BX.EShopLogistic.Delivery.sale_order_ajax.initPvzList(locationFieldId, locationInput.value, paymentInput, profileId, isAddressName, fallbackLocationCode)
            }

        },

        initPvzList: function (locationFieldId, locationInput, paymentInput, profileId, isAddressName, fallbackLocationCode) {
            let width = window.screen.width/2;
            let height = window.screen.height/2;

            let map_container = BX.create({
                tag:'div',
                props: {className: 'ymap-container'},
                children: [
                    BX.create({
                        tag:'div',
                        props: {id: 'eslogic-loader', className: 'loader loader-default is-active'}
                    }),
                    BX.create({
                        tag:'div',
                        props: {id: 'elog_pvz_map'},
                        style: {height: height+'px', width: width+'px'}
                    }),
                ]

            });

            popup = BX.PopupWindowManager.create("elog_pvz_popup", "", {
                content: map_container,
                width: 'auto',
                height: 'auto',
                zIndex: 100,
                closeIcon: {
                    opacity: 1
                },
                overlay : true,
                closeByEsc: true,
                darkMode: false,
                autoHide: true,
                draggable: false,
                resizable: false,
                min_height: 100,
                min_width: 100,
                lightShadow: false,
                angle: false,
                events: {
                    onPopupClose: function (PopupWindow) {
                        PopupWindow.destroy();
                    }
                }
            });

            popup.show();

            ymaps.ready(BX.EShopLogistic.Delivery.sale_order_ajax.initYMap);


            var request = BX.ajax.runAction('eshoplogistic:delivery.api.ajaxhandler.getPvzList', {
                data: {
                    profileId: profileId,
                    locationCode: locationInput,
                    paymentId: paymentInput.value,
                    isAddressName: isAddressName ? 1 : 0,
                    fallbackLocationCode: fallbackLocationCode || ''
                }
            });

            request.then(function(response){
                geoObjects = [];
                let curPhone, curWorkTime, contentBody, contentFooter;
                let pvzList = response.data[0];

                if(pvzList !== null && pvzList.terminals.length > 0) {
                    pvzList.terminals.forEach(function(item, i, pvzList) {

                        if(item.phones) {
                            curPhone = item.phones;
                        } else {
                            curPhone = false;
                        }

                        if(item.workTime) {
                            curWorkTime = item.workTime;
                        } else {
                            curWorkTime = false;
                        }
                        contentBody = '';
                        if(curPhone) {
                            contentBody += '<div class="eslog-point-info">'
                                + BX.message('ESHOP_LOGISTIC_DELIVERY_PHONE') + curPhone + '</div>';
                        }

                        if(item.is_postamat === 1) {
                            contentBody += '<div class="eslog-point-postamat">'
                                + BX.message('ESHOP_LOGISTIC_DELIVERY_POSTAMAT') + '</div>';
                        }

                        if(curWorkTime) {
                            contentBody += '<div class="eslog-point-info">'
                                + BX.message('ESHOP_LOGISTIC_DELIVERY_WORK_TIME') + curWorkTime + '</div>'
                                + '<div class="eslog-point-info">'+item.note+'</div>';
                        }

                        if(item.surcharge === 1) {
                            contentBody += '<div class="eslog-point-add-payment">'
                                + BX.message('ESHOP_LOGISTIC_DELIVERY_ADDITIONAL_PAYMENT') +'</div>';
                        }

                        contentFooter = '<div class="eslog-point-info">' +
                            '<a' +
                            ' onclick="BX.EShopLogistic.Delivery.sale_order_ajax.getPvz(this)"' +
                            ' href="javascript:void(0)"' +
                            ' id="eslogistic-btn-choose-pvz"' +
                            ' class="eslog-btn-default"' +
                            ' data-code="'+item.code+'"'+
                            '>' + BX.message('ESHOP_LOGISTIC_DELIVERY_CHOOSE_BTN') +
                            '</a>' +
                            '</div>';
                        geoObjects[i] = new ymaps.Placemark([item.lat, item.lon], {
                            balloonContentHeader: '<span id="'+item.code+'" data-postamat="'+item.is_postamat+'">'+item.address+'</span>',
                            balloonContentBody: contentBody,
                            balloonContentFooter: contentFooter
                        }, {
                            preset: 'islands#darkGreenDotIcon',
                        });

                    });

                    clusterer = new ymaps.Clusterer({
                        preset: 'islands#darkGreenClusterIcons',
                    }),
                        clusterer.add(geoObjects);

                    myMap.geoObjects.add(clusterer);

                    myMap.setBounds(clusterer.getBounds(), {
                        checkZoomRange: true
                    });
                } else {
                    popup = BX.PopupWindowManager.create("eslog-popup-message", null, {
                        content: BX.message('ESHOP_LOGISTIC_POPUP_TEXT'),
                        darkMode: true,
                        autoHide: true,
                        buttons: [
                            new BX.PopupWindowButton({
                                text: BX.message('ESHOP_LOGISTIC_POPUP_BTN') ,
                                className: "popup-window-button-accept" ,
                                events: {
                                    click: function(){
                                        this.popupWindow.close();
                                    },
                                    onPopupClose: function (PopupWindow) {
                                        PopupWindow.destroy();
                                    }

                                }
                            }),
                        ]
                    });

                    popup.show();
                }


                BX.removeClass(BX('eslogic-loader'), 'is-active');
            });
        },

        initYMap: function() {
            myMap = new ymaps.Map('elog_pvz_map', {
                center: [55.76, 37.64],
                zoom: 5
            }, {
                searchControlProvider: 'yandex#search'
            })
        },

        getPvz: function (e) {
            let pvzTitle;
            let choosenPvz = BX(e.dataset.code);
            pvzTitle = choosenPvz.textContent;
            BX.adjust(BX('eslogistic-description'), { text: pvzTitle});

            if(choosenPvz.dataset.postamat == 1) {
                pvzTitle += pvzTitle + ' (POSTAMAT)';
            }
            BX.adjust(BX('eslogic-pvz-value'), {props: { value: e.dataset.code+', '+pvzTitle}});
            BX.adjust(BX('eslogistic-btn-choose-pvz'), {text: BX.message('ESHOP_LOGISTIC_CHANGE_PVZ_BTN')});

            let addressRequar =  document.getElementById('eslogic-address-requar');
            if (typeof(addressRequar) != 'undefined' && addressRequar != null)
            {
                if(addressRequar.value && addressRequar.value !== '0'){
                    let locationFields = document.getElementById('eslogic-location-fields');
                    let locationIds = (locationFields && locationFields.value) ? locationFields.value.split(',').map(s => s.trim()) : [];
                    const addressRequarArr = addressRequar.value.split(',')
                    addressRequarArr.forEach((val) => {
                        val = val.trim();
                        if (locationIds.indexOf(val) !== -1) return;
                        if (typeof(document.querySelector('[name=ORDER_PROP_'+val+']')) != 'undefined' && document.querySelector('[name=ORDER_PROP_'+val+']') != null){
                            document.querySelector('[name=ORDER_PROP_'+val+']').value = pvzTitle;
                        }
                    })
                }
            }

            myMap.destroy();
            popup.destroy();
        }

    };
    BX.EShopLogistic.Delivery.sale_order_ajax.init();

    function eslBindAddressChange() {
        var addressRequar = document.getElementById('eslogic-address-requar');
        if (!addressRequar || !addressRequar.value || addressRequar.value === '0') return;
        var locationFields = document.getElementById('eslogic-location-fields');
        var locationIds = (locationFields && locationFields.value) ? locationFields.value.split(',').map(function(s){ return s.trim(); }) : [];
        var ids = addressRequar.value.split(',');
        ids.forEach(function(id) {
            id = id.trim();
            // LOCATION-поля обслуживает Bitrix — не привязываем change listener
            if (locationIds.indexOf(id) !== -1) return;
            var field = document.querySelector('[name="ORDER_PROP_' + id + '"]');
            if (field && !field.dataset.eslChangeBound) {
                field.dataset.eslChangeBound = '1';
                field.addEventListener('change', function() {
                    BX.Sale.OrderAjaxComponent.sendRequest();
                });
            }
        });
    }
    BX.ready(eslBindAddressChange);
    BX.addCustomEvent(window, 'onAjaxSuccess', eslBindAddressChange);
})();