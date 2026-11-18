var AdyenWallets = window.AdyenWallets || {};

(function () {
    'use strict';

    function AdyenWalletsService() {
        let checkoutController = {},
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
                    "onSubmit": submitOrder,
                    "onAuthorized": onAuthorized,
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

                let id_product = parseInt(idProductInput.value, 10) || 0;
                let id_product_attribute = attrInput ? (parseInt(attrInput.value, 10) || 0) : 0;
                let id_customization = customizationInput ? (parseInt(customizationInput.value, 10) || 0) : 0;
                let quantity_wanted = qtyInput ? (parseInt(qtyInput.value, 10) || 1) : 1;
                let price_amount = priceMeta ? (parseFloat(priceMeta.getAttribute('content')) || 0) : 0;

                return '?id_product=' + id_product
                    + '&id_product_attribute=' + id_product_attribute
                    + '&id_customization=' + id_customization
                    + '&quantity_wanted=' + quantity_wanted
                    + '&price_amount=' + price_amount;
            }

            return '';
        }

        /**
         * Completes the wallet payment sheet and redirects to the next step.
         *
         * @param {{resolve: function, reject: function}} actions Adyen Web submit actions
         * @param {string} nextStepUrl
         */
        function finishPayment(actions, nextStepUrl) {
            if (nextStepUrl.includes('order-confirmation')) {
                actions.resolve({resultCode: 'Authorised'});
            } else {
                actions.reject();
            }

            window.location.href = nextStepUrl;
        }

        /**
         * Starts the payment for the wallet component. Called by the checkout controller on component submit,
         * after the payment method state data is stored. For guests, the address and email inputs are filled
         * in the wallet onAuthorized callback, which Adyen Web calls before the submit.
         *
         * @param {object} stateData Web component state data
         * @param {{resolve: function, reject: function}} actions Adyen Web submit actions
         */
        function submitOrder(stateData, actions) {
            type = (stateData && stateData.paymentMethod) ? stateData.paymentMethod.type : '';

            let data = {
                'adyenShippingAddress': $('[name=adyenShippingAddress]').val(),
                'adyenBillingAddress': $('[name=adyenBillingAddress]').val(),
                'adyenEmail': $('[name=adyenEmail]').val()
            };

            if (productData) {
                data.product = productData;
            }

            let paymentUrl = document.getElementsByClassName('adyen-action-url')[0];

            $.ajax({
                method: 'POST',
                dataType: 'json',
                url: paymentUrl.value + '?isXHR=1',
                data: data,
                success: function (response) {
                    if (response.nextStepUrl) {
                        finishPayment(actions, response.nextStepUrl);

                        return;
                    }

                    if (!response.action) {
                        actions.reject();
                        window.location.reload();

                        return;
                    }

                    if (response.pspReference) {
                        pspReference = response.pspReference;
                    }

                    reference = response.reference;
                    paymentData = null;
                    if (response.action.paymentData) {
                        paymentData = response.action.paymentData;
                    }

                    // The component handles the action itself (PayPal order token, 3DS2 challenge...)
                    actions.resolve({action: response.action});
                },
                error: function () {
                    actions.reject();
                    window.location.reload();
                }
            });
        }

        function onAdditionalDetails(additionalData, actions) {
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
                    if (actions) {
                        actions.reject();
                    }

                    window.location.reload();
                }
            });
        }

        /**
         * Google Pay onAuthorized callback (Adyen Web v6). Stores the shopper address and email for guests
         * before the payment is submitted.
         *
         * @param {{authorizedEvent: object}} data authorizedEvent is the Google Pay payment data
         * @param {{resolve: function, reject: function}} actions
         */
        function onAuthorized(data, actions) {
            let paymentData = (data && data.authorizedEvent) || {};

            if (paymentData.shippingAddress) {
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

                $('[name=adyenShippingAddress]').val(JSON.stringify(shippingAddress));
                $('[name=adyenBillingAddress]').val(JSON.stringify(shippingAddress));
                $('[name=adyenEmail]').val(JSON.stringify(paymentData.email));
            }

            actions.resolve();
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
                        amount = parseInt(response.amount) / 100;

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
         * Apple Pay onAuthorized callback (Adyen Web v6). Stores the shopper address and email for guests
         * before the payment is submitted.
         *
         * @param {{authorizedEvent: object}} data authorizedEvent is the ApplePayPaymentAuthorizedEvent
         * @param {{resolve: function, reject: function}} actions
         */
        function onApplePayPaymentAuthorized(data, actions) {
            let payment = (data && data.authorizedEvent && data.authorizedEvent.payment) || {},
                shippingContact = payment.shippingContact;

            if (!shippingContact) {
                actions.reject();

                return;
            }

            let addressLines = shippingContact.addressLines || [];
            let shippingAddress = {
                firstName: shippingContact.givenName,
                lastName: shippingContact.familyName,
                street: addressLines.length > 0 ? addressLines[0] : '',
                city: shippingContact.locality,
                state: shippingContact.administrativeArea,
                country: shippingContact.countryCode,
                zipCode: shippingContact.postalCode,
                phone: shippingContact.phoneNumber,
            };

            $('[name=adyenShippingAddress]').val(JSON.stringify(shippingAddress));
            $('[name=adyenBillingAddress]').val(JSON.stringify(shippingAddress));
            $('[name=adyenEmail]').val(JSON.stringify(shippingContact.emailAddress));

            actions.resolve();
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
                    amount = parseInt(response.amount) / 100;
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
