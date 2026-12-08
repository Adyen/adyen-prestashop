$(document).ready(function () {
    const onePageCheckout = isOnePageCheckout();

    if (!onePageCheckout && !isPaymentStepCurrent()) {
        return;
    }

    let submitButtonReplacingComponents = ['applepay', 'paywithgoogle', 'googlepay', 'paypal'];
    let divPlaceOrder = document.getElementById('payment-confirmation');
    let placeOrder = onePageCheckout ? $('#opc-pay-button') : $(divPlaceOrder).find('[type=submit]');
    // The Place order button state OPC set last, before any change made here; null until known.
    let opcPayButtonEnabled = null;
    // Per element: the text OPC rendered and the text written here, to tell OPC rewrites apart.
    let surchargeTexts = {};
    let formConditions = null;
    let checkBox = $();
    let checkoutController = null;
    let paymentId = 0;
    let paymentRoot = document;
    let paymentUrl = null;
    let checkoutUrl = null;
    let token = '';
    let saveStateDataUrl = '';
    let getStateDataUrl = '';
    let totalDiscount = 0;
    let minorTotalDiscount = 0;
    let remainingAmount = -1;
    let initialized = false;

    if (onePageCheckout) {
        prestashop.on('opcPaymentMethodsUpdated', init);
        // OPC sets the button state on every field change, section refresh and terms change,
        // and emits this event right after, so invalid card details are applied on top of it.
        prestashop.on('opcFormValidated', function () {
            opcPayButtonEnabled = !placeOrder.prop('disabled');
            disableForInvalidComponent();
        });
        prestashop.on('opcPaymentMethodsRefreshed', applyOpcSurcharge);
        observeOpcSurchargeTargets();
    }

    init();

    // OPC re-renders the payment list on every address or carrier change, so every lookup and
    // every binding to an element inside the list is repeated on each render.
    function init() {
        // The express checkout block uses the same hidden input classes as the payment options,
        // so lookups stay inside the payment list where OPC provides one.
        paymentRoot = document.getElementById('opc-payment-methods') || document;
        checkoutController = null;

        let tokenInput = findInput('adyen-token');

        if (!tokenInput) {
            return;
        }

        formConditions = document.getElementById('conditions-to-approve');
        checkBox = $(formConditions).find('[name="conditions_to_approve[terms-and-conditions]"]');
        paymentUrl = findInput('adyen-action-url');
        checkoutUrl = findInput('adyen-checkout-url');
        token = tokenInput.value;
        saveStateDataUrl = findInput('adyen-state-data-url').value;
        getStateDataUrl = findInput('adyen-get-state-data-url').value;

        checkoutController = getCheckoutController(findInput('adyen-config-url').value);

        $(paymentRoot).find('.payment__option, .payment-option').filter(function () {
            return $(this).find('input[data-module-name="adyenofficial"]').length > 0;
        }).addClass('adyen-image');

        for (let adyenPaymentMethod of paymentRoot.getElementsByClassName('adyen-payment-method')) {
            adyenPaymentMethod.addEventListener('click', (event) => {
                event.stopPropagation();
            })
        }

        // Bound on the checkbox itself, because stopPropagation() must stop the theme handlers
        // registered higher up.
        checkBox.off('change.adyen').on('change.adyen', function (event) {
            if (checkBox.is(":checked") && checkoutController) {
                let paymentForm = $("#pay-with-" + paymentId + "-form");
                let type = paymentForm.find('[name=adyen-type]').val();
                if (paymentForm.children(".adyen-payment-method").length > 0
                    && !submitButtonReplacingComponents.includes(type)) {
                    handleStateChange();

                    // OPC validates the terms through its own change handler, which must still run.
                    if (!onePageCheckout) {
                        event.stopPropagation();
                    }
                }
            }
        })

        if (!initialized) {
            $(document).on("change", "input[name='payment-option']", function () {
                paymentId = this.id;
                let paymentForm = $("#pay-with-" + paymentId + "-form");
                let type = paymentForm.find('[name=adyen-type]').val();

                if (onePageCheckout && opcPayButtonEnabled !== null) {
                    placeOrder.prop('disabled', !opcPayButtonEnabled);
                }

                if (paymentForm.children(".adyen-payment-method").length > 0
                    && !submitButtonReplacingComponents.includes(type)) {
                    mountComponent(paymentForm);
                }

                disableForInvalidComponent();
                applyOpcSurcharge();
            });

            initialized = true;
        }

        mountPreselectedComponent();
        disableForInvalidComponent();
        applyOpcSurcharge();

        remainingAmount = sessionStorage.getItem('remainingAmount') ? parseFloat(sessionStorage.getItem('remainingAmount')) : -1;
        totalDiscount = sessionStorage.getItem('totalDiscount') ? parseFloat(sessionStorage.getItem('totalDiscount')) : 0;
        minorTotalDiscount = sessionStorage.getItem('minorTotalDiscount') ? parseInt(sessionStorage.getItem('minorTotalDiscount')) : 0;
        let orderTotalAmount = findInput('adyen-order-total-amount');
        let orderTotalAmountValue = orderTotalAmount ? parseFloat(orderTotalAmount.value) : -1;
        if (orderTotalAmountValue !== -1 && remainingAmount !== -1 && orderTotalAmountValue !== remainingAmount + totalDiscount) {
            remainingAmount = orderTotalAmountValue - totalDiscount;
            sessionStorage.setItem('remainingAmount', remainingAmount);
        }

        checkoutController.getGiftCardStateData().then(responses => {
            let originalPaymentId = paymentId;
            if (responses.giftCardsData !== undefined) {
                for (let response of responses.giftCardsData) {
                    paymentId = response.paymentId;
                    renderGiftCardDetails(response, response.cardValue, response);
                }
            }

            paymentId = originalPaymentId;
        });
    }

    function findInput(className) {
        return paymentRoot.getElementsByClassName(className)[0];
    }

    // OPC restores the last selected option in the template, without a change event.
    function mountPreselectedComponent() {
        let paymentOptions = $(paymentRoot).find('input[name="payment-option"]');
        let selectedOption = onePageCheckout ? paymentOptions.filter(':checked')[0] : null;

        if (selectedOption) {
            let paymentForm = $("#pay-with-" + selectedOption.id + "-form");
            let type = paymentForm.find('[name=adyen-type]').val();

            if (paymentForm.children(".adyen-payment-method").length > 0
                && !submitButtonReplacingComponents.includes(type)) {
                paymentId = selectedOption.id;
                mountComponent(paymentForm);
            }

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

    function mountComponent(paymentForm) {
        let type = paymentForm.find('[name=adyen-type]').val();
        let configUrl = paymentForm.find(".adyen-config-url").val();
        let form = paymentForm.find(".adyen-form-" + type)[0];
        let stored = paymentForm.find('[name=adyen-stored-value]').val();
        let paymentMethodId = paymentForm.find('[name=adyen-payment-method-id]').val();

        checkoutController = getCheckoutController(configUrl);

        if (stored) {
            checkoutController.mount(type, form, paymentMethodId);

            return;
        }

        checkoutController.mount(type, form);
    }

    function handleStateChange() {
        // A component mounted before the customer switched to another option still reports its
        // state, and on OPC it must not change the button of the option now selected.
        if (onePageCheckout && !isComponentOptionSelected()) {
            return;
        }

        let paymentForm = $("#pay-with-" + paymentId + "-form");
        let prestaVersion = paymentForm.find('[name=adyen-presta-version]').val();
        let checkbox = $(formConditions).find('[name="conditions_to_approve[terms-and-conditions]"]');

        if (checkoutController.isPaymentMethodStateValid() && ((checkbox.length && checkbox.is(":checked")) || !checkbox.length)) {
            let addData = paymentForm.find('[name=adyen-additional-data]');
            let giftcardData = paymentForm.find('[name=adyen-giftcards-data]');
            let cardsData = document.getElementsByClassName('adyen-giftcard-state-data');
            let stateData = '';

            for (let element of cardsData) {
                if (element.value !== '') {
                    stateData += element.value + ',';
                }
            }

            giftcardData.val('[' + stateData.slice(0, -1) + ']');
            addData.val(checkoutController.getPaymentMethodStateData());
            enablePlaceOrderButton();

            return
        }

        disablePlaceOrderButton(prestaVersion);
    }

    function disablePlaceOrderButton(prestaVersion) {
        if (onePageCheckout) {
            rememberOpcPayButtonState();
            placeOrder.prop('disabled', true);

            return;
        }

        placeOrder.attr('disabled', 'disabled');
        if (prestaVersion >= '1.7.7.2') {
            placeOrder.addClass('disabled');
        }
    }

    function enablePlaceOrderButton() {
        if (onePageCheckout) {
            // Valid card details never override an OPC requirement such as the terms.
            rememberOpcPayButtonState();
            placeOrder.prop('disabled', !opcPayButtonEnabled);

            return;
        }

        placeOrder.removeAttr('disabled');
        // Always drop the CSS class as well: Hummingbird renders the button with the "disabled"
        // class when no payment option is preselected, and PrestaShop < 1.7.7.2 core.js only ever
        // toggles the attribute, so nothing else would remove the class and the button stays blocked.
        placeOrder.removeClass('disabled');
    }

    function rememberOpcPayButtonState() {
        if (opcPayButtonEnabled === null) {
            opcPayButtonEnabled = !placeOrder.prop('disabled');
        }
    }

    // OPC lets the customer place the order without valid details for a component payment
    // option, so its button is disabled while the selected Adyen component is invalid.
    function disableForInvalidComponent() {
        if (!onePageCheckout || !checkoutController || !isComponentOptionSelected()) {
            return;
        }

        if (!checkoutController.isPaymentMethodStateValid()) {
            disablePlaceOrderButton();
        }
    }

    function isComponentOptionSelected() {
        let selectedOption = $('input[name="payment-option"]:checked')[0];

        if (!selectedOption) {
            return false;
        }

        let paymentForm = $("#pay-with-" + selectedOption.id + "-form");
        let type = paymentForm.find('[name=adyen-type]').val();

        return paymentForm.children(".adyen-payment-method").length > 0
            && !submitButtonReplacingComponents.includes(type);
    }

    // The surcharge is added to the order only when it is created, so OPC shows the cart total
    // without it on the Place order button and in the cart summary.
    function applyOpcSurcharge() {
        if (!onePageCheckout) {
            return;
        }

        let surcharge = getSelectedSurcharge();
        let totalLine = findCartTotalLine();
        let payAmount = document.getElementById('opc-pay-amount');
        let totalValue = findCartTotalValue(totalLine, surcharge && surcharge.base);
        let opcPayAmount = readOpcText('payAmount', payAmount);
        let opcCartTotal = readOpcText('cartTotal', totalValue);
        let opcTotal = opcPayAmount !== null ? opcPayAmount : opcCartTotal;

        // The surcharge total was calculated on the cart total of the last payment list render.
        // When OPC shows another total, the list has not caught up yet and OPC's values stay.
        if (surcharge && digitsOf(opcTotal) !== digitsOf(surcharge.base)) {
            surcharge = null;
        }

        writeSurchargeText('payAmount', payAmount, surcharge && surcharge.total);
        writeSurchargeText('cartTotal', totalValue, surcharge && surcharge.total);
        renderSurchargeLine(totalLine, surcharge);
    }

    function digitsOf(text) {
        return (text || '').replace(/\D/g, '');
    }

    function getSelectedSurcharge() {
        let selectedOption = $('input[name="payment-option"]:checked')[0];

        if (!selectedOption) {
            return null;
        }

        let paymentForm = $("#pay-with-" + selectedOption.id + "-form");
        let total = paymentForm.find('.adyen-surcharge-total').val();

        if (!total) {
            return null;
        }

        return {
            amount: paymentForm.find('.adyen-surcharge-amount').val(),
            total: total,
            base: paymentForm.find('.adyen-surcharge-base').val(),
            label: paymentForm.find('.adyen-surcharge-label').val()
        };
    }

    // Returns the text OPC rendered last, remembering it when OPC has rewritten the element.
    function readOpcText(key, element) {
        if (!element) {
            return null;
        }

        let texts = surchargeTexts[key];

        if (!texts || element.textContent !== texts.applied) {
            texts = surchargeTexts[key] = {original: element.textContent, applied: element.textContent};
        }

        return texts.original;
    }

    function writeSurchargeText(key, element, value) {
        if (!element) {
            return;
        }

        let texts = surchargeTexts[key];
        let text = value || texts.original;

        if (value) {
            element.setAttribute('data-adyen-surcharge-total', '');
        } else {
            element.removeAttribute('data-adyen-surcharge-total');
        }

        if (element.textContent !== text) {
            element.textContent = text;
        }

        texts.applied = text;
    }

    // Hummingbird shows the total without tax first and the total with tax second when prices are
    // displayed without tax; the surcharge total includes tax, so it goes into the line that shows
    // the total it was calculated on, or into the line it was written to before.
    function findCartTotalValue(totalLine, base) {
        if (!totalLine) {
            return null;
        }

        let written = totalLine.querySelector('[data-adyen-surcharge-total]');

        if (written) {
            return written;
        }

        let values = totalLine.querySelectorAll('.cart-summary__value, .value');

        for (let value of values) {
            if (base && digitsOf(value.textContent) === digitsOf(base)) {
                return value;
            }
        }

        return values[0] || null;
    }

    // The cart summary is in the aside column of the checkout page, outside .one-page-checkout.
    function findCartTotalLine() {
        // The gift card summary lines also carry .cart-total, with .cart-summary-subtotals.
        return document.querySelector('.cart-summary__total')
            || document.querySelector('.cart-total:not(.cart-summary-subtotals)');
    }

    function renderSurchargeLine(totalLine, surcharge) {
        let line = document.querySelector('.adyen-surcharge-line');

        if (!totalLine || !surcharge) {
            if (line) {
                line.remove();
            }

            return;
        }

        let text = surcharge.label + surcharge.amount;

        if (line && line.nextElementSibling === totalLine && line.dataset.text === text) {
            return;
        }

        if (line) {
            line.remove();
        }

        line = document.createElement('div');
        line.classList.add('cart-summary-line', 'cart-summary__line', 'adyen-surcharge-line');
        line.dataset.text = text;

        let label = document.createElement('span');
        label.classList.add('label', 'cart-summary__label');
        label.textContent = surcharge.label;

        let value = document.createElement('span');
        value.classList.add('value', 'cart-summary__value');
        value.textContent = surcharge.amount;

        line.appendChild(label);
        line.appendChild(value);
        totalLine.parentNode.insertBefore(line, totalLine);
    }

    // OPC rewrites the button amount and re-renders the cart summary on cart updates, so the
    // surcharge is applied again after each of them. Writes happen only when the text differs,
    // so the observer does not trigger itself in a loop.
    // OPC rewrites the button amount and re-renders the cart summary, which is outside
    // .one-page-checkout, so the observed root is the closest element that holds both.
    function observeOpcSurchargeTargets() {
        let root = document.querySelector('.one-page-checkout');

        if (!root || typeof MutationObserver === 'undefined') {
            return;
        }

        let totalLine = findCartTotalLine();

        while (totalLine && root.parentElement && !root.contains(totalLine)) {
            root = root.parentElement;
        }

        new MutationObserver(applyOpcSurcharge).observe(root, {childList: true, subtree: true, characterData: true});
    }

    function getCheckoutController(checkoutConfigUrl) {
        if (checkoutController && totalDiscount === 0) {
            return checkoutController;
        }

        return new AdyenComponents.CheckoutController({
            "checkoutConfigUrl": checkoutConfigUrl + '?discountAmount=' + totalDiscount,
            "onStateChange": handleStateChange,
            "onClickToPay": handleClickOnPay,
            "balanceCheck": checkBalance,
            "saveStateDataUrl": saveStateDataUrl + '?token=' + token,
            "getStateDataUrl": getStateDataUrl + '?token=' + token
        });
    }

    function handleClickOnPay() {
        $.ajax({
            method: 'POST',
            dataType: 'json',
            url: paymentUrl.value + '?isXHR=1',
            data: {},
            success: function (response) {
                sessionStorage.removeItem('remainingAmount');
                sessionStorage.removeItem('totalDiscount');
                sessionStorage.removeItem('minorTotalDiscount');

                if (response.nextStepUrl) {
                    window.location.href = response.nextStepUrl;
                    return;
                }

                try {
                    const checkoutUrlObject = new URL(checkoutUrl.value);
                    window.location.href = checkoutUrlObject.href;
                } catch (err) {
                    console.error('Invalid URL, redirection aborted.', err);
                }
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

    function checkBalance(resolve, reject, data) {
        let checkBalanceUrl = findInput('adyen-balance-check-url').value;

        $.ajax({
            method: 'POST',
            dataType: 'json',
            url: checkBalanceUrl + '?remainingAmount=' + remainingAmount,
            data: data,
            success: function (response) {
                if (!response.success) {
                    reject(response);

                    return;
                }

                resolve(response.response);
                delete response.response;
                checkoutController.getGiftCardStateData().then(savedData => {
                    checkoutController.getPaymentMethodStateData().then(stateData => {
                        let cardValue = parseFloat(response.majorValue);

                        if (remainingAmount === -1) {
                            remainingAmount = response.orderTotal;
                        }

                        if (response.resultCode === 'Success') {
                            cardValue = parseFloat(remainingAmount).toFixed(2);
                            remainingAmount = 0;
                            totalDiscount = response.orderTotal;
                        } else {
                            remainingAmount -= response.majorValue;
                            totalDiscount = parseFloat(totalDiscount) + parseFloat(response.majorValue);
                        }

                        minorTotalDiscount = parseInt(minorTotalDiscount) + parseInt(response.minorValue);

                        let data = [];
                        data['cardAmount'] = remainingAmount === 0 ? response.minorOrderTotal - minorTotalDiscount : parseInt(response.minorValue);

                        sessionStorage.setItem('remainingAmount', remainingAmount);
                        sessionStorage.setItem('totalDiscount', totalDiscount);
                        sessionStorage.setItem('minorTotalDiscount', minorTotalDiscount);
                        response['cardValue'] = cardValue;
                        response['paymentId'] = paymentId;
                        response['stateData'] = JSON.stringify(data);
                        stateData.stateData.majorValue = response.majorValue;
                        stateData.stateData.orderTotal = response.orderTotal;
                        stateData.stateData.minorValue = response.minorValue;
                        stateData.stateData.responseCurrency = response.responseCurrency;
                        stateData.stateData.currency = response.currency;
                        stateData.stateData.minorOrderTotal = response.minorOrderTotal;
                        stateData.stateData.paymentId = paymentId;
                        stateData.stateData.cardAmount = parseInt(response.minorValue);
                        stateData.stateData.cardValue = cardValue;

                        if (savedData.giftCardsData === undefined) {
                            savedData.giftCardsData = [stateData.stateData];
                        } else {
                            savedData.giftCardsData.push(stateData.stateData);
                        }

                        checkoutController.saveGiftCardStateData(savedData.giftCardsData);

                        renderGiftCardDetails(response, cardValue, stateData.stateData);
                    });
                })
            },
            error: function (response) {
                reject(response)
            }
        });
    }

    function removeCard(event) {
        event.preventDefault();
        let parentEl = event.target.parentElement;
        let cardValue = parentEl.getAttribute('adyen-card-value');
        let minorValue = parentEl.getAttribute('adyen-card-value-minor');
        let currency = parentEl.getAttribute('adyen-card-currency');
        let adyenMessage = document.getElementsByClassName('adyen-message')[0];
        let stateData = parentEl.getElementsByClassName('adyen-giftcard-state-data')[0];

        if (typeof adyenMessage !== 'undefined') {
            adyenMessage.remove();
        }

        totalDiscount = parseFloat(totalDiscount) - parseFloat(cardValue);
        remainingAmount = parseFloat(remainingAmount) + parseFloat(cardValue);
        minorTotalDiscount = parseInt(minorTotalDiscount) - parseInt(minorValue);

        sessionStorage.setItem('remainingAmount', remainingAmount);
        sessionStorage.setItem('totalDiscount', totalDiscount);
        sessionStorage.setItem('minorTotalDiscount', minorTotalDiscount);

        checkoutController.getGiftCardStateData().then(savedData => {
            if (savedData.giftCardsData !== undefined) {
                for (let data of savedData.giftCardsData) {
                    if (JSON.stringify(data) === stateData.value) {
                        let index = savedData.giftCardsData.indexOf(data);

                        if (paymentId === data.paymentId) {
                            let paymentForm = $("#pay-with-" + paymentId + "-form");
                            mountComponent(paymentForm);
                        }

                        if (index !== -1) {
                            savedData.giftCardsData.splice(index, 1);
                        }
                    }
                }
            }

            checkoutController.saveGiftCardStateData(savedData.giftCardsData).then(savedData => {
                renderCartSummary(currency);

                stateData.value = '';
                parentEl.hidden = true;

                let paymentOptions = $('input[name="payment-option"]');

                for (let paymentOption of paymentOptions) {
                    paymentOption.disabled = false;
                }
            })
        });
    }

    /**
     * Finds the cart totals block for the active theme.
     *
     * Classic (1.7.7+): .cart-summary-totals, .js-cart-summary-totals (8.0+), .cart-total
     * Hummingbird 9.0: .cart-summary__totals
     * Hummingbird 9.1+: .cart-summary__total, .js-cart-summary-totals
     *
     * @returns {HTMLElement|null}
     */
    function findCartTotalsElement() {
        const selectors = [
            '.js-cart-summary-totals',
            '.cart-summary-totals',
            '.cart-summary__total',
            '.cart-summary__totals',
            '.cart-total'
        ];

        for (const selector of selectors) {
            const element = document.querySelector(selector);

            if (element) {
                return element;
            }
        }

        return null;
    }

    function renderCartSummary(currency) {
        let totalDiv = findCartTotalsElement();

        if (!totalDiv || !totalDiv.parentNode) {
            console.warn('Adyen: cart totals element not found, gift card summary will not be rendered.');

            return;
        }

        let cartSummary = totalDiv.parentNode;
        let adyenSummary = $('.adyen-cart-summary')[0];

        if (typeof adyenSummary !== 'undefined') {
            adyenSummary.remove();
        }

        adyenSummary = document.createElement('div');
        adyenSummary.classList.add('card-block', 'adyen-cart-summary');

        let adyenInnerBlock = document.createElement('div');
        adyenInnerBlock.classList.add('card-block', 'cart-summary-subtotals-container');
        adyenInnerBlock.style.borderTop = "none";
        adyenInnerBlock.style.paddingTop = "0";
        let redeemed = document.createElement('div');
        let redeemedTitle = document.createElement('span');
        let redeemedTitleValue = $('[name="adyen-giftcard-discount"]')[0];
        redeemedTitle.innerText = redeemedTitleValue.value;
        let redeemedValue = document.createElement('span');
        redeemedValue.innerText = currency + totalDiscount.toFixed(2);
        redeemedTitle.classList.add('label', 'cart-summary__label');
        redeemedValue.classList.add('value', 'cart-summary__value');
        redeemed.classList.add('cart-summary-line', 'cart-summary-subtotals', 'cart-summary__line', 'cart-total');

        redeemed.appendChild(redeemedTitle);
        redeemed.appendChild(redeemedValue);

        let remaining = document.createElement('div');
        let remainingTitle = document.createElement('span');
        let remainingTitleValue = $('[name="adyen-giftcard-remaining-amount"]')[0];
        remainingTitle.innerText = remainingTitleValue.value;
        let remainingValue = document.createElement('span');
        remainingValue.innerText = currency + remainingAmount.toFixed(2);
        remaining.classList.add('cart-summary-line', 'cart-summary-subtotals', 'cart-summary__line', 'cart-total');
        remainingTitle.classList.add('label', 'cart-summary__label');
        remainingValue.classList.add('value', 'cart-summary__value');

        remaining.appendChild(remainingTitle);
        remaining.appendChild(remainingValue);

        adyenInnerBlock.appendChild(redeemed);
        adyenInnerBlock.appendChild(remaining);

        adyenSummary.appendChild(adyenInnerBlock);
        cartSummary.insertBefore(adyenSummary, totalDiv);
    }

    function renderGiftCardDetails(response, cardValue, savedData) {
        let paymentForm = $("#pay-with-" + paymentId + "-form");
        let paymentMethod = $("#" + paymentId + "-container")[0];
        let configUrl = paymentForm.find(".adyen-config-url").val();

        // OPC re-renders the payment list, and the option the gift card was redeemed on can be gone.
        if (!paymentMethod) {
            return;
        }

        if (!checkoutController) {
            checkoutController = getCheckoutController(configUrl);
        }

        let cardInfo = document.createElement("div");
        cardInfo.style.display = 'flex';
        let cardLabel = document.createElement("p");
        cardLabel.style.flexGrow = 1;
        let removeLink = document.createElement("a");
        let removeLabel = $('[name="adyen-giftcard-remove"]')[0];
        removeLink.innerText = removeLabel.value;
        removeLink.href = "#";
        removeLink.addEventListener('click', removeCard);
        let stateData = document.createElement('input');
        stateData.type = 'hidden';
        stateData.value = JSON.stringify(savedData);
        stateData.classList.add('adyen-giftcard-state-data');
        cardInfo.appendChild(stateData);

        let deductedAmount = $('[name="adyen-giftcard-deducted-amount"]')[0];
        cardLabel.innerText = deductedAmount.value.replace("{currencySymbol}", response.currency)
            .replace("{cardValue}", cardValue).replace("{currencyIso}", response.responseCurrency);
        cardInfo.appendChild(cardLabel);
        cardInfo.appendChild(removeLink);
        cardInfo.setAttribute('adyen-card-value-minor', parseInt(response.minorValue));
        cardInfo.setAttribute('adyen-card-value', parseFloat(cardValue));
        cardInfo.setAttribute('adyen-card-currency', response.currency);

        paymentMethod.append(cardInfo);

        renderCartSummary(response.currency);
        checkoutController.unmount();

        if (remainingAmount === 0) {
            let completelyElements = document.getElementsByClassName('adyen-message');

            if (typeof completelyElements !== 'undefined') {
                for (let element of completelyElements) {
                    element.remove();
                }
            }

            let completelyPaid = document.createElement('article');
            completelyPaid.classList.add('alert', 'alert-success', 'adyen-message');
            let messageBox = document.createElement('ul');
            let message = document.createElement('li');
            let messageValue = $('[name="adyen-giftcard-complete-order"]')[0];
            message.innerText = messageValue.value;
            messageBox.appendChild(message);
            completelyPaid.appendChild(messageBox);
            paymentMethod.appendChild(completelyPaid);

            let paymentOptions = $('input[name="payment-option"]');

            for (let paymentOption of paymentOptions) {
                paymentOption.disabled = true;
            }

            return;
        }

        mountComponent(paymentForm);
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
