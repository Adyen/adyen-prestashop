$(document).ready(function () {
    const onePageCheckout = isOnePageCheckout();

    if (!onePageCheckout && !isPaymentStepCurrent()) {
        return;
    }

    let submitButtonReplacingComponents = ['applepay', 'paywithgoogle', 'googlepay', 'paypal'],
        checkoutController = null,
        checkoutConfigUrl = null,
        additionalDataUrl = null,
        checkoutUrl = null,
        paymentUrl = null,
        reference = '',
        paymentData = null,
        type = '',
        url = new URL(location.href),
        formConditions = null,
        checkBox = $(),
        paymentStarted = false,
        // With a gift card every payment request authorizes the gift card again, so after a payment
        // request the wallets stay locked while the gift card is applied.
        paymentLocked = false,
        paymentRequestSent = false,
        paymentRequestPending = false,
        cancelledDuringRequest = false,
        paymentRoot = document,
        initialized = false,
        initPending = false;
    let token = '';
    let saveStateDataUrl = '';
    let getStateDataUrl = '';

    function preventSubmit(event) {
        event.preventDefault(); // Prevents the form from being submitted for ApplePay button
    }

    let opcSubmitFailed = false;
    // Full checkout validity from OPC (fields, carrier, payment option, terms); null until known.
    let opcFormValid = null;

    if (onePageCheckout) {
        prestashop.on('opcFormValidated', function (event) {
            opcFormValid = !!(event && event.isValid);
        });
        prestashop.on('handleError', function (event) {
            if (event && event.eventType === 'opcSubmit') {
                opcSubmitFailed = true;
            }
        });
        prestashop.on('opcPaymentMethodsUpdated', init);
        // The list HTML is unchanged, but the cart amount may have changed: a wallet button
        // keeps the amount it was created with, so it is created again.
        prestashop.on('opcPaymentMethodsRefreshed', remountSelectedWallet);
    }

    init();

    // OPC re-renders the payment list on every address or carrier change, so every lookup and
    // every binding to an element inside the list is repeated on each render.
    function init() {
        // Saving the checkout data before a wallet payment can make OPC re-render the list; the
        // controller that started the payment must stay in place to handle its action.
        if (paymentStarted) {
            initPending = true;

            return;
        }

        // The express checkout block uses the same hidden input classes as the payment options,
        // so lookups stay inside the payment list where OPC provides one.
        paymentRoot = document.getElementById('opc-payment-methods') || document;
        checkoutController = null;

        if (onePageCheckout) {
            replaceAdyenButton();
        }

        let tokenInput = findInput('adyen-token');

        if (!tokenInput) {
            return;
        }

        checkoutConfigUrl = findInput('adyen-config-url');
        additionalDataUrl = findInput('adyen-redirect-action-url');
        checkoutUrl = findInput('adyen-checkout-url');
        paymentUrl = findInput('adyen-action-url');
        formConditions = document.getElementById('conditions-to-approve');
        checkBox = $(formConditions).find('[name="conditions_to_approve[terms-and-conditions]"]');
        token = tokenInput.value;
        saveStateDataUrl = findInput('adyen-state-data-url').value;
        getStateDataUrl = findInput('adyen-get-state-data-url').value;

        // Bound on the checkbox itself, because stopPropagation() in mountComponent() must stop
        // the theme handlers registered higher up.
        checkBox.off('change.adyenWallets').on('change.adyenWallets', function (event) {
            let selectedPayment = $('input[name="payment-option"]:checked');
            if (selectedPayment.attr('data-module-name') !== 'adyenofficial') {
                replaceAdyenButton();

                return;
            }

            let paymentForm = $("#pay-with-" + paymentId + "-form");
            type = paymentForm.find('[name=adyen-type]').val();
            if (!checkBox.is(":checked") || !submitButtonReplacingComponents.includes(type)) {
                replaceAdyenButton();

                return;
            }

            mountComponent(paymentForm, event);
        });

        if (!initialized) {
            $(document).on("change", "input[name='payment-option']", function () {
                paymentId = this.id;
                let paymentForm = $("#pay-with-" + paymentId + "-form");

                mountComponent(paymentForm);
            });

            initialized = true;
        }

        mountPreselectedComponent();
    }

    function findInput(className) {
        return paymentRoot.getElementsByClassName(className)[0];
    }

    // OPC restores the last selected option in the template, without a change event.
    function mountPreselectedComponent() {
        let paymentOptions = $(paymentRoot).find('input[name="payment-option"]');
        let selectedOption = onePageCheckout ? paymentOptions.filter(':checked')[0] : null;

        if (selectedOption) {
            paymentId = selectedOption.id;
            mountComponent($("#pay-with-" + paymentId + "-form"));

            return;
        }

        if (paymentOptions.length === 1) {
            let paymentForm = $("#pay-with-payment-option-1-form");
            if (paymentForm.children(".adyen-payment-method").length > 0) {
                paymentId = "payment-option-1";
                mountComponent(paymentForm);
            }
        }
    }

    function remountSelectedWallet() {
        if (!checkoutController || paymentStarted) {
            return;
        }

        let selectedOption = $(paymentRoot).find('input[name="payment-option"]:checked')[0];

        if (selectedOption) {
            mountComponent($("#pay-with-" + selectedOption.id + "-form"));
        }
    }

    function mountComponent(paymentForm, event) {
        replaceAdyenButton();

        if (paymentForm.children(".adyen-payment-method").length === 0) {
            return;
        }

        type = paymentForm.find('[name=adyen-type]').val();
        if (!submitButtonReplacingComponents.includes(type) || (checkBox.length && !checkBox.is(":checked"))) {
            return;
        }

        checkoutController = new AdyenComponents.CheckoutController({
            "checkoutConfigUrl": checkoutConfigUrl.value + '?discountAmount=' + sessionStorage.getItem('totalDiscount'),
            "showPayButton": true,
            "sessionStorage": sessionStorage,
            "onStateChange": submitOrder,
            "onAdditionalDetails": onAdditionalDetails,
            "onPayButtonClick": onPayButtonClick,
            "onPaymentCancelled": onPaymentCancelled,
            "saveStateDataUrl": saveStateDataUrl + '?token=' + token,
            "getStateDataUrl": getStateDataUrl + '?token=' + token
        });

        replacePlaceOrderButton(type, event);
    }

    function getPlaceOrderButton() {
        if (onePageCheckout) {
            return $('#opc-pay-button');
        }

        return $("#payment-confirmation button[type=submit]");
    }

    function replaceAdyenButton() {
        let orderBtn = getPlaceOrderButton();
        orderBtn.show();

        let adyenSubmitButton = $("[data-adyen-submit-button]");
        adyenSubmitButton.remove();
    }

    function replacePlaceOrderButton(type, event) {
        let orderBtn = getPlaceOrderButton();

        orderBtn.parent().append(
            $('<div />')
                .attr('data-adyen-submit-button', 'true')
                .addClass('center-block')
        );
        orderBtn.hide();
        // OPC validates the terms through its own change handler, which must still run.
        if (event && !onePageCheckout) {
            event.stopPropagation();
        }

        checkoutController.mount(type, '[data-adyen-submit-button]');
    }

    function onPayButtonClick(resolve, reject) {
        formConditions = document.getElementById('conditions-to-approve');
        let checkbox = $(formConditions).find('[name="conditions_to_approve[terms-and-conditions]"]');
        let checked = !checkbox.length ? true : checkbox.is(":checked");

        if (onePageCheckout && !isOnePageCheckoutValid()) {
            checked = false;
        }

        return checked && !isPaymentLocked() ? resolve() : reject();
    }

    // OPC grays out its own button only for the terms and refreshing sections; the full validity,
    // which also covers the address fields and the carrier, comes with opcFormValidated. Before the
    // first event the button state is the best known value.
    function isOnePageCheckoutValid() {
        let valid = opcFormValid !== null ? opcFormValid : !getPlaceOrderButton().prop('disabled');

        if (!valid) {
            let form = document.getElementById('opc-form');

            if (form && typeof form.reportValidity === 'function') {
                form.reportValidity();
            }
        }

        return valid;
    }

    // Wallets send the payment themselves, so OPC requires its checkout data to be saved first.
    // submitBeforePayment() resolves on every outcome and OPC emits no event when the save succeeds:
    // field errors, validation alerts, a reload, a submit already in flight and unmet preconditions
    // all end without the handleError event. The save counts only when the OPC submit request
    // answered with success.
    function saveOnePageCheckoutData() {
        if (!onePageCheckout) {
            return Promise.resolve();
        }

        let opc = window.ps_onepagecheckout;
        let submitUrl = opc && opc.urls ? opc.urls.opcSubmit : '';

        // submitBeforePayment() returns without saving when the checkout is not valid, so the
        // validity is checked again after the wallet authorization.
        if (!isOnePageCheckoutValid()
            || !submitUrl
            || typeof opc.submitBeforePayment !== 'function'
            || typeof window.fetch !== 'function') {
            return Promise.reject();
        }

        let saved = false;
        let fetch = window.fetch;

        window.fetch = function (resource) {
            let request = fetch.apply(this, arguments);

            if (absoluteUrl(resource && resource.url ? resource.url : resource) !== absoluteUrl(submitUrl)) {
                return request;
            }

            // OPC reads the response only after the result is recorded here.
            return request.then(function (response) {
                return response.clone().json().then(function (body) {
                    saved = !!body && body.success === true;

                    return response;
                }, function () {
                    return response;
                });
            });
        };

        opcSubmitFailed = false;

        return new Promise(function (resolve) {
            resolve(opc.submitBeforePayment());
        }).then(function () {
            window.fetch = fetch;

            if (!saved || opcSubmitFailed) {
                return Promise.reject();
            }
        }, function () {
            window.fetch = fetch;

            return Promise.reject();
        });
    }

    function absoluteUrl(url) {
        try {
            return new URL(String(url), window.location.href).href;
        } catch (err) {
            return String(url);
        }
    }

    function showPaymentError() {
        let paymentMethod = $("#pay-with-" + paymentId + "-form .adyen-payment-method")[0];
        let messageInput = findInput('adyen-opc-save-error');

        if (!paymentMethod || !messageInput) {
            return;
        }

        $(paymentMethod).find('.adyen-opc-error').remove();

        let alert = document.createElement('article');
        alert.classList.add('alert', 'alert-danger', 'adyen-opc-error');
        alert.textContent = messageInput.value;
        paymentMethod.appendChild(alert);
    }

    function onAdditionalDetails(additionalData) {
        if (paymentData) {
            additionalData.paymentData = paymentData
        }

        $.ajax({
            method: 'POST',
            dataType: 'json',
            url: additionalDataUrl.value + "&adyenMerchantReference=" + reference + '&adyenPaymentType=' + type + '&isXHR=1',
            data: additionalData,
            success: function (response) {
                window.location.href = response.nextStepUrl;
            },
            error: function () {
                try {
                    const checkoutUrlObject = new URL(checkoutUrl.value);
                    window.location.href = checkoutUrlObject.href;
                } catch (err) {
                    console.error('Invalid URL, redirection aborted.', err);
                }
            }
        });
    }

    function isSameWalletType(savedType, selectedType) {
        if (!savedType || !selectedType) {
            return false;
        }

        if (savedType === selectedType) {
            return true;
        }

        let googlePayAliases = ['googlepay', 'paywithgoogle'];

        return googlePayAliases.includes(savedType) && googlePayAliases.includes(selectedType);
    }

    function submitOrder() {
        checkoutController.getPaymentMethodStateData().then(state => {
            if (state.length === 0 || state.stateData.length === 0 || paymentStarted || isPaymentLocked()) {
                return;
            }
            
            let savedType = state.stateData.paymentMethod ? state.stateData.paymentMethod.type : '';
            let matchesSelectedWallet = type
                ? isSameWalletType(savedType, type)
                : submitButtonReplacingComponents.includes(savedType);
            if (!matchesSelectedWallet) {
                return;
            }

            paymentStarted = true;
            let cardsData = document.getElementsByClassName('adyen-giftcard-state-data');
            let stateData = '';

            for (let element of cardsData) {
                if (element.value !== '') {
                    stateData += element.value + ',';
                }
            }

            // Apple Pay has no click callback, so for it the checkout is first checked here, after
            // the shopper authorized the payment. The shopper is told and can pay again.
            saveOnePageCheckoutData().then(sendPayment, function () {
                showPaymentError();
                discardWalletStateData().then(function () {
                    paymentStarted = false;

                    if (initPending) {
                        initPending = false;
                        init();
                    } else {
                        remountSelectedWallet();
                    }
                });
            });
        });
    }

    // The approved wallet data stays in the session until a payment request uses it, and mounting a
    // wallet button reads it and starts the payment, so the data of a payment that was not sent is
    // removed before the button is mounted again.
    function discardWalletStateData() {
        return fetch(saveStateDataUrl + '?token=' + token, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({stateData: 'null'})
        }).catch(function () {
        });
    }

    function isGiftCardApplied() {
        return Array.from(document.getElementsByClassName('adyen-giftcard-state-data'))
            .some(element => element.value !== '');
    }

    // A removed gift card ends the lock; a gift card added later was not authorized yet.
    function isPaymentLocked() {
        paymentLocked = paymentLocked && isGiftCardApplied();

        return paymentLocked;
    }

    // The shopper closed the PayPal window or PayPal failed. A cancel during the payment request is
    // handled when its response arrives, because the response would otherwise start the action.
    function onPaymentCancelled() {
        if (paymentRequestPending) {
            cancelledDuringRequest = true;

            return;
        }

        releasePayment();
    }

    // A list render that waited for the payment runs now, and the payment can be started again
    // unless a request was sent with a gift card applied.
    function releasePayment() {
        paymentLocked = paymentLocked || (paymentRequestSent && isGiftCardApplied());
        paymentRequestSent = false;
        paymentStarted = false;

        if (initPending) {
            initPending = false;
            init();
        }
    }

    function sendPayment() {
        paymentRequestSent = true;
        paymentRequestPending = true;
        cancelledDuringRequest = false;

        $.ajax({
            method: 'POST',
            dataType: 'json',
            url: paymentUrl.value + '?isXHR=1',
            data: {},
            success: function (response) {
                paymentRequestPending = false;

                if (response.nextStepUrl) {
                    window.location.href = response.nextStepUrl;
                    return;
                }

                if (!response.action) {
                    try {
                        const checkoutUrlObject = new URL(checkoutUrl.value);
                        window.location.href = checkoutUrlObject.href;
                    } catch (err) {
                        console.error('Invalid URL, redirection aborted.', err);
                    }
                    return;
                }

                if (cancelledDuringRequest) {
                    releasePayment();

                    return;
                }

                reference = response.reference;
                paymentData = null;
                if (response.action.paymentData) {
                    paymentData = response.action.paymentData;
                }

                checkoutController.handleAction(response.action);
            },
            error: function () {
                try {
                    const checkoutUrlObject = new URL(checkoutUrl.value);
                    window.location.href = checkoutUrlObject.href;
                } catch (err) {
                    console.error('Invalid URL, redirection aborted.', err);
                }
            }
        });
    }

    function isOnePageCheckout() {
        return document.querySelector('.one-page-checkout') !== null;
    }

    function isPaymentStepCurrent() {
        // Classic theme
        const classicCurrent = document.querySelector('.checkout-step.-current');
        if (classicCurrent && classicCurrent.id === 'checkout-payment-step') {
            return true;
        }

        // Hummingbird theme
        const paymentStep = document.getElementById('checkout-payment-step');
        if (paymentStep && paymentStep.classList.contains('active')) {
            return true;
        }

        return false;
    }
})
