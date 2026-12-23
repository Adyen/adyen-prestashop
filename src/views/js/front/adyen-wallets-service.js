var AdyenWallets = window.AdyenWallets || {};

(function () {
    'use strict';

    function AdyenWalletsService() {
        let checkoutController = {},
            paymentStarted = false,
            applePayStateData = null,
            applePayStateDataResolver = null,
            pspReference = '',
            reference = '',
            paymentData = null,
            type = '',
            productData = null,
            countryCode = '';
        let token = document.getElementsByClassName('adyen-token')[0].value;
        let saveStateDataUrl = document.getElementsByClassName('adyen-state-data-url')[0].value;
        let getStateDataUrl = document.getElementsByClassName('adyen-get-state-data-url')[0].value;

        function mountElements(getData) {
            if (!document.getElementById('adyen-express-checkout')) {
                return;
            }

            productData = getData;
            let checkoutElements = document.getElementsByClassName("adyen-express-checkout-element");

            if (checkoutElements.length === 0) {
                return;
            }

            $.each(checkoutController, function (type, controller) {
                controller.unmount();
            });

            checkoutController = {};
            if (!verifyIfComponentsShouldBeMounted()) {
                return;
            }

            let checkoutConfigUrl = document.getElementsByClassName('adyen-config-url')[0],
                userLoggedIn = $('[name=adyenLoggedIn]').length;

            for (let i = 0; i < checkoutElements.length; i++) {
                let type = checkoutElements[i].getElementsByClassName('adyen-type')[0].value;

                checkoutController[type] = new AdyenComponents.CheckoutController({
                    "checkoutConfigUrl": checkoutConfigUrl.value + getConfigParams(),
                    "showPayButton": true,
                    "requireAddress": !userLoggedIn,
                    "requireEmail": !userLoggedIn,
                    "sessionStorage": sessionStorage,
                    "onSubmit": (function (type) {
                        return function (stateData) {
                            submitOrder(type, stateData);
                        }
                    })(type),
                    "onAuthorized": onAuthorized,
                    "onPaymentAuthorized": onPaymentAuthorized,
                    "onPaymentDataChanged": onPaymentDataChanged,
                    "onApplePayPaymentAuthorized": onApplePayPaymentAuthorized,
                    "onShippingContactSelected": onShippingContactSelected,
                    "onAdditionalDetails": onAdditionalDetails,
                    "onShopperDetails": onShopperDetails,
                    "onShippingAddressChanged": onShippingAddressChanged,
                    "saveStateDataUrl": saveStateDataUrl + '?token=' + token,
                    "getStateDataUrl": getStateDataUrl + '?token=' + token
                });

                checkoutController[type].mount(type, checkoutElements[i]);
            }
        }

        function verifyIfComponentsShouldBeMounted() {
            let cartDetailedActions = document.querySelector('.checkout.cart-detailed-actions.card-block'),
                cartDetailedActionsLink = cartDetailedActions ? cartDetailedActions.querySelector('a') : null;

            if (cartDetailedActionsLink && (cartDetailedActionsLink.hasAttribute('disabled') ||
                cartDetailedActionsLink.classList.contains('disabled'))) {
                return false;
            }

            let addToCartButton = document.querySelector('.btn.btn-primary.add-to-cart');

            return !(addToCartButton && (addToCartButton.hasAttribute('disabled') ||
                addToCartButton.classList.contains('disabled')));
        }

        function getAjaxUrlParam(parameterName, string) {
            let decodedURL = decodeURIComponent(string),
                queryParams = decodedURL.substring(decodedURL.indexOf('?') + 1),
                variables = queryParams.split('&');

            for (let i = 0; i < variables.length; i++) {
                let queryParameter = variables[i].split('=');

                if (queryParameter[0] === parameterName) {
                    return queryParameter[1] === undefined ? true : queryParameter[1];
                }
            }
        }

        function getConfigParams() {
            // CLASSIC theme
            let productDetailsEl = document.getElementById('product-details');
            if (productDetailsEl && productDetailsEl.dataset && productDetailsEl.dataset.product) {
                try {
                    let d = JSON.parse(productDetailsEl.dataset.product);
                    return '?id_product=' + d.id_product
                        + '&id_product_attribute=' + d.id_product_attribute
                        + '&id_customization=' + d.id_customization
                        + '&quantity_wanted=' + d.quantity_wanted
                        + '&price_amount=' + d.price_amount;
                } catch (e) {}
            }

            // HUMMINGBIRD theme
            let idProductInput = document.getElementById('product_page_product_id');
            if (idProductInput) {
                let form = document.getElementById('add-to-cart-or-refresh');
                let attrInput = form && form.querySelector('input[name="id_product_attribute"]');
                let customizationInput = document.getElementById('product_customization_id');
                let qtyInput = document.getElementById('quantity_wanted');
                let priceMeta = document.querySelector('meta[property="product:price:amount"]');

                let id_product = Number.parseInt(idProductInput.value, 10) || 0;
                let id_product_attribute = attrInput ? (Number.parseInt(attrInput.value, 10) || 0) : 0;
                let id_customization = customizationInput ? (Number.parseInt(customizationInput.value, 10) || 0) : 0;
                let quantity_wanted = qtyInput ? (Number.parseInt(qtyInput.value, 10) || 1) : 1;
                let price_amount = priceMeta ? (Number.parseFloat(priceMeta.getAttribute('content')) || 0) : 0;

                return '?id_product=' + id_product
                    + '&id_product_attribute=' + id_product_attribute
                    + '&id_customization=' + id_customization
                    + '&quantity_wanted=' + quantity_wanted
                    + '&price_amount=' + price_amount;
            }

            return '';
        }

        function waitForApplePayStateData() {
            return new Promise(resolve => {
                if (applePayStateData) {
                    resolve(applePayStateData);

                    return;
                }

                applePayStateDataResolver = resolve;
            });
        }

        function submitOrder(walletType, stateData) {
            let savedType = (stateData && stateData.paymentMethod) ? stateData.paymentMethod.type : '';

            if (!AdyenComponents.CheckoutController.isSamePaymentMethodType(savedType, walletType)) {
                checkoutController[walletType].setStatusReady();

                return;
            }

            let userLoggedIn = $('[name=adyenLoggedIn]').length;

            // Guest Apple Pay sends the payment from onApplePayPaymentAuthorized, which waits for this saved state data.
            if (walletType === 'applepay' && !userLoggedIn) {
                resolveApplePayStateData(stateData);

                return;
            }

            if (paymentStarted && (walletType === 'paywithgoogle' || walletType === 'googlepay' || walletType === 'applepay')) {
                checkoutController[walletType].setStatusReady();

                return;
            }

            // onAdditionalDetails reads the service level type when it sends the additional details.
            type = savedType;

            let shippingAddress = $('[name=adyenShippingAddress]').val();
            let billingAddress = $('[name=adyenBillingAddress]').val();
            let email = $('[name=adyenEmail]').val();

            if (type === 'paywithgoogle' || type === 'googlepay' || type === 'applepay') {
                paymentStarted = true;
            }

            let data;

            if (productData) {
                data = {
                    'product': productData,
                    'adyenShippingAddress': shippingAddress,
                    'adyenBillingAddress': billingAddress,
                    'adyenEmail': email
                };
            } else {
                data = {
                    'adyenShippingAddress': shippingAddress,
                    'adyenBillingAddress': billingAddress,
                    'adyenEmail': email
                };
            }

            let paymentUrl = document.getElementsByClassName('adyen-action-url')[0];

            $.ajax({
                method: 'POST',
                dataType: 'json',
                url: paymentUrl.value + '?isXHR=1',
                data: data,
                success: function (response) {
                    handlePaymentResponse(response, walletType);
                },
                error: function () {
                    window.location.reload();
                }
            });
        }

        function handlePaymentResponse(response, walletType) {
            if (response.nextStepUrl) {
                window.location.href = response.nextStepUrl;

                return;
            }

            if (!response.action) {
                window.location.reload();

                return;
            }

            if (response.pspReference) {
                pspReference = response.pspReference;
            }

            reference = response.reference;
            paymentData = response.action.paymentData ? response.action.paymentData : null;

            checkoutController[walletType].handleAction(response.action);
        }

        function resolveApplePayStateData(stateData) {
            applePayStateData = stateData;
            if (!applePayStateDataResolver) {
                return;
            }

            applePayStateDataResolver(stateData);
        }

        function onAdditionalDetails(additionalData) {
            if (paymentData) {
                additionalData.paymentData = paymentData

                if (additionalData.details.paymentSource === 'paypal') {
                    let shippingAddressInput = $('[name=adyenShippingAddress]'),
                        billingAddressInput = $('[name=adyenBillingAddress]'),
                        emailInput = $('[name=adyenEmail]');

                    additionalData.adyenShippingAddress = shippingAddressInput.val();
                    additionalData.adyenBillingAddress = billingAddressInput.val();
                    additionalData.adyenEmail = emailInput.val();
                }
            }

            type = type !== '' ? type : additionalData.details.paymentSource;
            let additionalDataUrl = document.getElementsByClassName('adyen-redirect-action-url')[0];

            $.ajax({
                method: 'POST',
                dataType: 'json',
                url: additionalDataUrl.value + "?adyenMerchantReference=" + reference + '&adyenPaymentType=' + type + '&isXHR=1',
                data: additionalData,
                success: function (response) {
                    window.location.href = response.nextStepUrl;
                },
                error: function () {
                    window.location.reload();
                }
            });
        }

        function onAuthorized(paymentData) {
        }

        function onPaymentAuthorized(paymentData) {
            return new Promise(function (resolve, reject) {
                let shippingAddressInput = $('[name=adyenShippingAddress]'),
                    billingAddressInput = $('[name=adyenBillingAddress]'),
                    emailInput = $('[name=adyenEmail]');

                let shippingAddress = {
                    firstName: paymentData.shippingAddress.name,
                    lastName: '',
                    street: paymentData.shippingAddress.address1,
                    zipCode: paymentData.shippingAddress.postalCode,
                    state: paymentData.shippingAddress.administrativeArea,
                    city: paymentData.shippingAddress.locality,
                    country: paymentData.shippingAddress.countryCode,
                    phone: paymentData.shippingAddress.phoneNumber
                };

                shippingAddressInput.val(JSON.stringify(shippingAddress));
                billingAddressInput.val(JSON.stringify(shippingAddress));
                emailInput.val(JSON.stringify(paymentData.email));

                resolve({transactionState: 'SUCCESS'});
            });
        }

        /**
         * Callback to get updated payment data from GooglePay if the shipping address changes
         */
        function onPaymentDataChanged(intermediatePaymentData) {
            return new Promise(async resolve => {
                const {shippingAddress} = intermediatePaymentData;
                const paymentDataRequestUpdate = {};
                let amount = 0,
                    data = {};

                let shippingAddressData = {
                    zipCode: shippingAddress.postalCode,
                    city: shippingAddress.locality,
                    country: shippingAddress.countryCode,
                    state: shippingAddress.administrativeArea,
                    firstName: 'Temp',
                    lastName: 'Temp',
                    street: 'Street 123'
                };

                data = {
                    'newAddress': {
                        'adyenShippingAddress': JSON.stringify(shippingAddressData),
                        'adyenBillingAddress': JSON.stringify(shippingAddressData),
                    }
                }

                let configUrlInput = document.getElementsByClassName('adyen-config-url')[0],
                    checkoutConfigUrl = configUrlInput.value + getConfigParams();


                $.ajax({
                    type: "POST",
                    url: checkoutConfigUrl,
                    data: data,
                    success: function (response) {
                        amount = Number.parseInt(response.amount) / 100;

                        if (countryCode === '') {
                            countryCode = response.country;
                        }

                        paymentDataRequestUpdate.newTransactionInfo = {
                            currencyCode: response.currency,
                            totalPriceStatus: "FINAL",
                            totalPrice: (amount).toString(),
                            totalPriceLabel: "Total",
                            countryCode: countryCode,
                        };
                        resolve(paymentDataRequestUpdate);
                    },
                    error: function (response) {
                        paymentDataRequestUpdate.error = {
                            reason: "SHIPPING_ADDRESS_UNSERVICEABLE",
                            message: response.message ?? "Cannot ship to the selected address",
                            intent: "SHIPPING_ADDRESS"
                        };
                        resolve(paymentDataRequestUpdate);
                    }
                });
            });
        }

        /**
         * Configure the callback to get the shopper's information from Apple Pay
         */
        function onApplePayPaymentAuthorized(resolve, reject, event) {
            let shippingContact = event.payment.shippingContact;
            let shippingAddress = {
                firstName: shippingContact.givenName,
                lastName: shippingContact.familyName,
                street: shippingContact.addressLines.length > 0 ? shippingContact.addressLines[0] : '',
                city: shippingContact.locality,
                state: shippingContact.administrativeArea,
                country: shippingContact.countryCode,
                zipCode: shippingContact.postalCode,
                phone: shippingContact.phoneNumber,
            };

            // Without the Apple Pay token Adyen does not call onSubmit, so the state data that the payment waits for
            // never comes.
            if (paymentStarted || !hasApplePayToken(event)) {
                reject(window.ApplePaySession.STATUS_FAILURE);

                return;
            }

            paymentStarted = true;
            let data;

            if (productData) {
                data = {
                    "product": productData,
                    'adyenShippingAddress': JSON.stringify(shippingAddress),
                    'adyenBillingAddress': JSON.stringify(shippingAddress),
                    'adyenEmail': JSON.stringify(shippingContact.emailAddress)
                };
            } else {
                data = {
                    'adyenShippingAddress': JSON.stringify(shippingAddress),
                    'adyenBillingAddress': JSON.stringify(shippingAddress),
                    'adyenEmail': JSON.stringify(shippingContact.emailAddress)
                };
            }

            let paymentUrl = document.getElementsByClassName('adyen-action-url')[0];

            // Adyen calls onSubmit before this callback, and the payment controller reads the Apple Pay token from the
            // session, so the request waits until submitOrder confirms that the token is saved.
            waitForApplePayStateData().then(() => {
                $.ajax({
                    method: 'POST',
                    dataType: 'json',
                    url: paymentUrl.value + '?isXHR=1',
                    data: data,
                    success: function (response) {
                        handleApplePayResponse(response, resolve, reject);
                    },
                    error: function () {
                        reject(window.ApplePaySession.STATUS_FAILURE);
                        window.location.reload();
                    }
                });
            }, () => {
                reject(window.ApplePaySession.STATUS_FAILURE);
            });
        }

        function hasApplePayToken(event) {
            return !!(event && event.payment && event.payment.token && event.payment.token.paymentData);
        }

        function handleApplePayResponse(response, resolve, reject) {
            if (response.nextStepUrl && response.nextStepUrl.includes('order-confirmation')) {
                resolve(window.ApplePaySession.STATUS_SUCCESS);
                window.location.href = response.nextStepUrl;

                return;
            }

            reject(window.ApplePaySession.STATUS_FAILURE);

            if (response.nextStepUrl) {
                window.location.href = response.nextStepUrl;

                return;
            }

            window.location.reload();
        }

        /**
         * Callback to get shipping contact changes from Apple Pay
         */
        function onShippingContactSelected(resolve, reject, event) {
            let address = event.shippingContact;
            let data = {};
            let amount = 0;

            let shippingAddress = {
                firstName: 'Temp',
                lastName: 'Temp',
                street: 'Street 123',
                city: address.locality,
                state: address.administrativeArea,
                country: address.countryCode,
                zipCode: address.postalCode,
                phone: '',
            };

            data = {
                'newAddress': {
                    'adyenShippingAddress': JSON.stringify(shippingAddress),
                    'adyenBillingAddress': JSON.stringify(shippingAddress),
                }
            }

            let configUrlInput = document.getElementsByClassName('adyen-config-url')[0],
                checkoutConfigUrl = configUrlInput.value + getConfigParams();

            $.ajax({
                method: 'POST',
                dataType: 'json',
                url: checkoutConfigUrl,
                data: data,
                success: function (response) {
                    amount = Number.parseInt(response.amount) / 100;
                    let applePayShippingMethodUpdate = {};

                    applePayShippingMethodUpdate.newTotal = {
                        type: 'final',
                        label: 'Total amount',
                        amount: (amount).toString()
                    };

                    resolve(applePayShippingMethodUpdate);
                },
                error: function (response) {
                    let update = {
                        newTotal: {
                            type: 'final',
                            label: 'Total amount',
                            amount: (amount).toString()
                        },
                        errors: [new ApplePayError(
                            'shippingContactInvalid',
                            'countryCode',
                            response.message)
                        ]
                    };
                    resolve(update);
                }
            });
        }

        function onShopperDetails(shopperDetails, rawData, actions) {
            let shippingAddressInput = $('[name=adyenShippingAddress]'),
                billingAddressInput = $('[name=adyenBillingAddress]'),
                emailInput = $('[name=adyenEmail]'),
                shippingAddress = {
                    firstName: shopperDetails.shopperName.firstName,
                    lastName: shopperDetails.shopperName.lastName,
                    street: shopperDetails.shippingAddress.street,
                    zipCode: shopperDetails.shippingAddress.postalCode,
                    city: shopperDetails.shippingAddress.city,
                    country: shopperDetails.shippingAddress.country,
                    phone: shopperDetails.telephoneNumber
                },
                billingAddress = {
                    firstName: shopperDetails.shopperName.firstName,
                    lastName: shopperDetails.shopperName.lastName,
                    street: shopperDetails.billingAddress.street,
                    zipCode: shopperDetails.billingAddress.postalCode,
                    city: shopperDetails.billingAddress.city,
                    country: shopperDetails.billingAddress.country,
                    phone: shopperDetails.telephoneNumber
                };

            shippingAddressInput.val(JSON.stringify(shippingAddress));
            billingAddressInput.val(JSON.stringify(billingAddress));
            emailInput.val(JSON.stringify(shopperDetails.shopperEmail));

            actions.resolve();
        }

        function onShippingAddressChanged(data, actions, component) {
            let updateUrl = document.getElementsByClassName('adyen-paypal-update-order-url')[0];

            $.ajax({
                type: "POST",
                url: updateUrl.value + getConfigParams() + '&isXHR=1',
                data: {
                    shippingAddress: data.shippingAddress,
                    paymentData: component.paymentData,
                    pspReference: pspReference
                },
                success: function (response) {
                    component.updatePaymentData(response.paymentData);
                    actions.resolve();
                },
                error: function (response) {
                    actions.reject(new Error('fail'));
                }
            });
        }

        this.mountElements = mountElements;
        this.getAjaxUrlParam = getAjaxUrlParam;
    }

    AdyenWallets.AdyenWalletsService = AdyenWalletsService;
})();
