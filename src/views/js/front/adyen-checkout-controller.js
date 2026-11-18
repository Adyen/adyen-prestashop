;var AdyenComponents = window.AdyenComponents || {};
(function () {
    'use strict';

    function CheckoutConfigProvider() {
        let configCache = {};

        this.getConfiguration = async (configUrl) => {
            if (configCache[configUrl]) {
                return configCache[configUrl];
            }

            configCache[configUrl] = new Promise(async (resolve, reject) => {
                const urlParams = new URLSearchParams(window.location.search);
                const idCart = urlParams.get('id_cart');
                const idOrder = urlParams.get('id_order');
                const key = urlParams.get('key');
                const isThankYouPage = Boolean(idCart && idOrder && key);
                let fullConfigUrl = configUrl;

                if (isThankYouPage) {
                    const paramsToAdd = [];

                    if (idCart) paramsToAdd.push(`id_cart=${encodeURIComponent(idCart)}`);
                    if (idOrder) paramsToAdd.push(`id_order=${encodeURIComponent(idOrder)}`);
                    if (key) paramsToAdd.push(`key=${encodeURIComponent(key)}`);

                    if (paramsToAdd.length > 0) {
                        const separator = configUrl.includes('?') ? '&' : '?';
                        fullConfigUrl = `${configUrl}${separator}${paramsToAdd.join('&')}`;
                    }
                }

                let checkoutConfig = await (await fetch(fullConfigUrl, {
                    method: "GET"
                })).json();

                if (checkoutConfig.errorCode) {
                    reject('Checkout configuration error');
                }

                return resolve(checkoutConfig);
            });

            return configCache[configUrl];
        };
    }

    AdyenComponents.CheckoutConfigProvider = new CheckoutConfigProvider();
})();

(function () {
    'use strict';
    // Use for local testing only
    const devOnlyConfig = {
        localShopDomain: '',
        globalReplacementDomain: ''
    };

    const wallets = ['applepay', 'paywithgoogle', 'googlepay', 'paypal'],
        giftCards = [
            'auriga', 'babygiftcard', 'bloemengiftcard', 'cashcomgiftcard', 'eagleeye_voucher', 'entercard',
            'expertgiftcard', 'fashioncheque', 'fijncadeau', 'valuelink', 'fleuropbloemenbon', 'fonqgiftcard',
            'gallgall', 'givex', 'hallmarkcard', 'igive', 'ikano', 'kadowereld', 'kidscadeau', 'kindpas',
            'leisurecard', 'nationalebioscoopbon', 'netscard', 'oberthur', 'pathegiftcard', 'payex', 'podiumcard',
            'resursgiftcard', 'rotterdampas', 'genericgiftcard', 'schoolspullenpas', 'sparnord', 'sparebank',
            'svs', 'universalgiftcard', 'vvvcadeaubon', 'vvvgiftcard', 'webshopgiftcard', 'winkelcheque',
            'winterkledingpas', 'xponcard', 'yourgift', 'prosodie_illicado'
        ];

    /**
     * Handles Adyen web components mounting and session data managing.
     *
     * @constructor
     *
     * @param {{
     * checkoutConfigUrl: string,
     * showPayButton: boolean,
     * requireAddress: boolean,
     * requireEmail: boolean,
     * sessionStorage: sessionStorage,
     * onStateChange: function|undefined,
     * onSubmit: function|undefined,
     * onAdditionalDetails: function|undefined,
     * onAuthorized: function|undefined,
     * onApplePayPaymentAuthorized: function|undefined,
     * onShippingContactSelected: function|undefined,
     * onPaymentDataChanged: function|undefined,
     * onShopperDetails: function|undefined
     * onPayButtonClick: function|undefined,
     * onClickToPay: function|undefined,
     * onShippingAddressChanged: function|undefined,
     * balanceCheck: function|undefined,
     * saveStateDataUrl: string|undefined,
     * getStateDataUrl: string|undefined
     * }} config
     */
    function CheckoutController(config) {
        const url = new URL(location.href);
        let clickToPayHandled = false;

        if (url.hostname === devOnlyConfig.localShopDomain && devOnlyConfig.globalReplacementDomain) {
            url.hostname = devOnlyConfig.globalReplacementDomain;
            url.protocol = 'https:';
        }

        config.requireAddress = config.requireAddress || false;

        config.requireEmail = config.requireEmail || false;

        config.onStateChange = config.onStateChange || function () {
        };
        config.onAdditionalDetails = config.onAdditionalDetails || function () {
        };
        config.onPaymentDataChanged = config.onPaymentDataChanged || function () {
            return new Promise(async resolve => {
                resolve({});
            });
        };
        config.onAuthorized = config.onAuthorized || function (data, actions) {
            actions.resolve();
        };
        config.onApplePayPaymentAuthorized = config.onApplePayPaymentAuthorized || function (data, actions) {
            actions.resolve();
        };
        config.onPayButtonClick = config.onPayButtonClick || function (resolve, reject) {
            resolve();
        };
        config.onClickToPay = config.onClickToPay || function () {
        };
        config.balanceCheck = config.balanceCheck || function (resolve, reject, data) {
        };

        const handleOnClick = (resolve, reject) => {
            return config.onPayButtonClick(resolve, reject);
        };

        /**
         * PayPal passes its own onClick arguments (data, actions) to the handler.
         */
        const handlePayPalOnClick = (data, actions) => {
            if (!actions || typeof actions.resolve !== 'function') {
                return;
            }

            return handleOnClick(actions.resolve, actions.reject);
        };

        /* GooglePay callbacks */
        const handleAuthorized = (data, actions) => {
            return config.onAuthorized(data, actions);
        }

        const handlePaymentDataChanged = (intermediatePaymentData) => {
            return config.onPaymentDataChanged(intermediatePaymentData);
        };

        const handleApplePayPaymentAuthorized = (data, actions) => {
            return config.onApplePayPaymentAuthorized(data, actions);
        }

        const handleOnShippingContactSelected = (resolve, reject, event) => {
            return config.onShippingContactSelected(resolve, reject, event);
        }

        const shippingAddressChanged = (data, actions, component) => {
            return config.onShippingAddressChanged(data, actions, component);
        }

        let checkout,
            activeComponent,
            isStateValid = true,
            paymentMethodsConfiguration = {},
            paymentMethodsResponse = {paymentMethods: [], storedPaymentMethods: []},
            sessionStorage = config.sessionStorage || window.sessionStorage;

        let googlePaymentDataCallbacks = {};
        if (config.requireAddress) {
            googlePaymentDataCallbacks = {
                onPaymentDataChanged: handlePaymentDataChanged
            };
        }

        let paymentMethodSpecificConfig = {
            "paywithgoogle": {
                onClick: handleOnClick,
                isExpress: true,
                callbackIntents: config.requireAddress ? ['SHIPPING_ADDRESS'] : [],
                shippingAddressRequired: config.requireAddress,
                emailRequired: config.requireEmail,
                shippingAddressParameters: {
                    allowedCountryCodes: [],
                    phoneNumberRequired: true
                },
                shippingOptionRequired: false,
                buttonSizeMode: "fill",
                onAuthorized: handleAuthorized,
                paymentDataCallbacks: googlePaymentDataCallbacks
            },
            "googlepay": {
                onClick: handleOnClick,
                isExpress: true,
                callbackIntents: config.requireAddress ? ['SHIPPING_ADDRESS'] : [],
                shippingAddressRequired: config.requireAddress,
                emailRequired: config.requireEmail,
                shippingAddressParameters: {
                    allowedCountryCodes: [],
                    phoneNumberRequired: true
                },
                shippingOptionRequired: false,
                buttonSizeMode: "fill",
                onAuthorized: handleAuthorized,
                paymentDataCallbacks: googlePaymentDataCallbacks
            },
            "paypal": {
                blockPayPalCreditButton: true,
                blockPayPalPayLaterButton: true,
                onClick: handlePayPalOnClick
            },
            "giftcard": {
                type: 'giftcard',
                showPayButton: true,
                onBalanceCheck: function (resolve, reject, data) {
                    config.balanceCheck(resolve, reject, data);
                },
                // Partial payments are handled by the module itself (the component is re-mounted once the
                // gift card is applied), so the SDK order request is intentionally left pending.
                onOrderRequest: function (resolve, reject, data) {
                }
            }
        };

        if (config.requireAddress) {
            paymentMethodSpecificConfig.applepay = {
                isExpress: true,
                requiredBillingContactFields: ['postalAddress'],
                requiredShippingContactFields: ['postalAddress', 'name', 'phoneticName', 'phone', 'email'],
                onAuthorized: handleApplePayPaymentAuthorized,
            }

            if (config.onShippingContactSelected) {
                paymentMethodSpecificConfig.applepay.onShippingContactSelected = handleOnShippingContactSelected
            }
        }

        if (config.amount) {
            paymentMethodSpecificConfig['paypal']['amount'] = config.amount;
        }

        /**
         * @returns {Promise<AdyenCheckout>}
         */
        const getCheckoutInstance = async () => {
            if (!checkout) {
                let checkoutConfig = await AdyenComponents.CheckoutConfigProvider.getConfiguration(config.checkoutConfigUrl);

                // The fetched configuration is cached and shared between controllers, so work on a copy.
                checkoutConfig = Object.assign({}, checkoutConfig);

                checkoutConfig.onChange = handleOnChange;
                checkoutConfig.onSubmit = handleOnSubmit;
                checkoutConfig.onAdditionalDetails = handleAdditionalDetails;

                if (config.showPayButton) {
                    checkoutConfig.showPayButton = true;
                } else {
                    checkoutConfig.showPayButton = false;
                }

                // Country code is mandatory in Adyen Web v6.
                if (!checkoutConfig.countryCode) {
                    checkoutConfig.countryCode = getFallbackCountryCode(checkoutConfig.locale);
                }

                // Adyen Web v6 applies paymentMethodsConfiguration only to Drop-in, so the per-method
                // settings are kept here and passed to each component when it is created.
                paymentMethodsConfiguration = checkoutConfig.paymentMethodsConfiguration || {};
                paymentMethodsResponse = checkoutConfig.paymentMethodsResponse ||
                    {paymentMethods: [], storedPaymentMethods: []};
                delete checkoutConfig.paymentMethodsConfiguration;

                checkout = await window.AdyenWeb.AdyenCheckout(checkoutConfig);
            }

            return Promise.resolve(checkout);
        };

        /**
         * Returns the country part of the locale (en-US, en_US) or an empty string if there is none.
         *
         * @param {string|undefined} locale
         *
         * @returns {string}
         */
        const getFallbackCountryCode = (locale) => {
            const parts = String(locale || '').split(/[-_]/);

            return parts.length > 1 ? parts[1].toUpperCase() : '';
        };

        const handleOnChange = (state) => {
            isStateValid = state.isValid;

            if (isStateValid) {
                saveStateData(state.data).then(response => {
                    if (isStateValid && !clickToPayHandled && isClickToPayPaymentMethod(state.data.paymentMethod)) {
                        clickToPayHandled = true;
                        config.onClickToPay();
                    }

                    config.onStateChange();
                });

                return;
            }

            config.onStateChange();
        };

        const saveStateData = (stateData) => {
            let payload = {
                stateData: JSON.stringify(stateData)
            };
            return fetch(config.saveStateDataUrl, {
                method: "POST",
                headers: {
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify(payload)
            });
        }

        const saveGiftCardStateData = (stateData) => {
            let payload = {
                giftCardsData: JSON.stringify(stateData)
            };
            return fetch(config.saveStateDataUrl, {
                method: "POST",
                headers: {
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify(payload)
            });
        }

        /**
         * Returns stringify version of gift card state data
         *
         * @returns {string}
         */
        const getGiftCardStateData = async () => {
            const params = new URLSearchParams({
                key: 'giftCardsData'
            });
            const getStateDataUrl = config.getStateDataUrl + '&' + params.toString();

            return await fetch(getStateDataUrl).then(response => response.json());
        };

        /**
         * Returns true if Click to Pay is selected.
         *
         * @returns {boolean}
         */
        const isClickToPayPaymentMethod = (paymentMethod) => {
            return paymentMethod.type === 'scheme' && !paymentMethod.hasOwnProperty('encryptedSecurityCode');
        };

        /**
         * Adyen Web v6 expects every submit to be completed through actions.resolve or actions.reject.
         *
         * Components with their own pay button (wallets) hand the payment request over to the page script
         * through config.onSubmit, after the state data is stored. All other components are submitted with the
         * shop place order button, so a submit from the component itself (for example the Enter key or
         * Click to Pay) is handled as a state change only.
         */
        const handleOnSubmit = (state, component, actions) => {
            if (!config.onSubmit) {
                const isClickToPay = state.isValid && state.data && state.data.paymentMethod &&
                    isClickToPayPaymentMethod(state.data.paymentMethod);

                handleOnChange(state);
                actions.reject();

                if (!isClickToPay && component && typeof component.setStatus === 'function') {
                    component.setStatus('ready');
                }

                return;
            }

            isStateValid = state.isValid;

            saveStateData(state.data).then(() => {
                config.onSubmit(state.data, actions, component);
            }).catch(() => {
                actions.reject();
            });
        };

        const handleAdditionalDetails = (state, component, actions) => {
            config.onAdditionalDetails(state.data, actions);
        };

        /**
         * Mounts adyen web component for a given type under the mount element.
         *
         * @param paymentType string Web component payment method type
         * @param mountElement string|HTMLElement Dom elemnt or selector for dom element
         * @param storedPaymentMethodId string Optional stored payment method id to render component for
         */
        const mount = (paymentType, mountElement, storedPaymentMethodId) => {
            isStateValid = true;

            getCheckoutInstance().then((checkoutInstance) => {
                unmount();

                // Do not mount unavailable payment method
                if (!findPaymentMethodConfig(checkoutInstance, paymentType)) {
                    return;
                }

                sessionStorage.setItem('adyen-needs-sate-data-reinit', 'false');

                if (!config.showPayButton && wallets.includes(paymentType)) {
                    return;
                }

                if (storedPaymentMethodId && paymentType !== 'scheme') {
                    config.onStateChange();

                    return;
                }

                let paymentMethodConfig = Object.assign(
                    {},
                    findBackendPaymentMethodConfig(paymentType),
                    findSpecificPaymentMethodConfig(paymentType) ||
                    findStoredPaymentMethodConfig(checkoutInstance, storedPaymentMethodId) ||
                    {}
                );

                if ('googlepay' === paymentType || 'paywithgoogle' === paymentType) {
                    paymentMethodConfig.configuration = getGooglePayConfiguration(checkoutInstance, paymentType);
                }

                activeComponent = window.AdyenWeb.createComponent(
                    giftCards.includes(paymentType) ? 'giftcard' : paymentType,
                    checkoutInstance,
                    paymentMethodConfig
                ).mount(mountElement);

                isStateValid = !!activeComponent.isValid && activeComponent.isValid;

                config.onStateChange();
            });
        };

        const handleAdditionalAction = (action, mountElement) => {
            getCheckoutInstance().then((checkoutInstance) => {
                unmount();

                checkoutInstance.createFromAction(action).mount(mountElement);
            });
        };

        const handleAction = (action) => {
            activeComponent.handleAction(action);
        }

        /**
         * Unmounts the active web component (f there is one) and resets the payment method state
         */
        const unmount = () => {
            isStateValid = true;
            forceFetchingComponentStateData();


            if (activeComponent && checkout) {
                checkout.remove(activeComponent);
                activeComponent = null;
            }

            config.onStateChange();
        };

        /**
         * Checks if payment method state is valid for currently mounted component
         *
         * @returns {boolean}
         */
        const isPaymentMethodStateValid = () => {
            return isStateValid;
        };

        /**
         * Returns stringify version of payment method state data
         *
         * @returns {string}
         */
        const getPaymentMethodStateData = async () => {
            const params = new URLSearchParams({
                key: 'stateData'
            });
            const getStateDataUrl = config.getStateDataUrl + '&' + params.toString();

            return await fetch(getStateDataUrl).then(response => response.json());
        };

        /**
         * Returns true if Adyen web component was never mounted and therefore the initial payment state data collection
         * is required.
         *
         * @returns {boolean}
         */
        const isPaymentMethodStateReinitializationRequired = () => {
            return 'true' === sessionStorage.getItem('adyen-needs-sate-data-reinit');
        };

        /**
         * Forces the validation errors to appear in currently mounted component
         */
        const showValidation = () => {
            if (activeComponent && 'showValidation' in activeComponent) {
                activeComponent.showValidation();
            }
        };

        const forceFetchingComponentStateData = () => {
            sessionStorage.setItem('adyen-needs-sate-data-reinit', 'true');
        }

        const findSpecificPaymentMethodConfig = (paymentType) => {
            if (giftCards.includes(paymentType)) {
                let result = paymentMethodSpecificConfig['giftcard'];
                result['brand'] = paymentType;

                return result;
            }

            return paymentMethodSpecificConfig[paymentType] || null;
        };

        /**
         * Returns the per-method settings from the checkout configuration endpoint. Card settings are keyed
         * under 'card'. Wallet settings are not component options and are handled separately.
         *
         * @param {string} paymentType
         *
         * @returns {object}
         */
        const findBackendPaymentMethodConfig = (paymentType) => {
            if (wallets.includes(paymentType)) {
                return {};
            }

            if (paymentType === 'scheme') {
                let cardConfig = Object.assign({}, paymentMethodsConfiguration.card || {});
                // Removed in Adyen Web v6, brands are always rendered inside the card number field.
                delete cardConfig.showBrandsUnderCardNumber;

                return cardConfig;
            }

            return Object.assign({}, paymentMethodsConfiguration[paymentType] || {});
        };

        /**
         * Google Pay merchant identifiers must be set in the component "configuration" object in Adyen Web v6.
         * Values from the payment methods response are used as a base and the ones from the module
         * configuration, if set, take precedence.
         *
         * @returns {object}
         */
        const getGooglePayConfiguration = (checkoutInstance, paymentType) => {
            const responsePaymentMethod = findPaymentMethodConfig(checkoutInstance, paymentType) || {};
            const backendConfig = paymentMethodsConfiguration.googlepay || paymentMethodsConfiguration.paywithgoogle || {};
            let configuration = Object.assign({}, responsePaymentMethod.configuration || {});

            if (backendConfig.merchantId) {
                configuration.merchantId = backendConfig.merchantId;
            }

            if (backendConfig.gatewayMerchantId) {
                configuration.gatewayMerchantId = backendConfig.gatewayMerchantId;
            }

            return configuration;
        };

        const findStoredPaymentMethodConfig = (checkoutInstance, storedPaymentMethodId) => {
            if (!storedPaymentMethodId) {
                return null;
            }

            for (const paymentMethod of paymentMethodsResponse.storedPaymentMethods || []) {
                if (paymentMethod.id === storedPaymentMethodId) {
                    return {
                        ...paymentMethod,
                        storedPaymentMethodId
                    };
                }
            }

            return null;
        };

        const findPaymentMethodConfig = (checkoutInstance, paymentMethodType) => {
            if (!paymentMethodType) {
                return null;
            }

            let isGiftCard = giftCards.includes(paymentMethodType);

            for (const paymentMethod of paymentMethodsResponse.paymentMethods || []) {
                if (paymentMethod.type === paymentMethodType) {
                    return paymentMethod;
                }

                if (isGiftCard && paymentMethod.brand === paymentMethodType) {
                    return paymentMethod;
                }

                if (paymentMethodType === 'googlepay' && paymentMethod.type === 'paywithgoogle') {
                    return paymentMethod;
                }

                if (paymentMethodType === 'paywithgoogle' && paymentMethod.type === 'googlepay') {
                    return paymentMethod;
                }
            }

            return null;
        };

        this.mount = mount;
        this.handleAdditionalAction = handleAdditionalAction;
        this.handleAction = handleAction;
        this.unmount = unmount;
        this.getPaymentMethodStateData = getPaymentMethodStateData;
        this.isPaymentMethodStateReinitializationRequired = isPaymentMethodStateReinitializationRequired;
        this.isPaymentMethodStateValid = isPaymentMethodStateValid;
        this.showValidation = showValidation;
        this.forceFetchingComponentStateData = forceFetchingComponentStateData;
        this.saveGiftCardStateData = saveGiftCardStateData;
        this.getGiftCardStateData = getGiftCardStateData;
    }

    AdyenComponents.CheckoutController = CheckoutController;
})();
