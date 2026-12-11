<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once rtrim(_PS_MODULE_DIR_, '/') . '/adyenofficial/vendor/autoload.php';

/**
 * Adyen module base class. This class represents main entry point for the plugin.
 * It is used for: installation, uninstallation, handling hook actions and handling configuration page.
 */
class AdyenOfficial extends PaymentModule
{
    // PrestaShop 1.7.5 parses this file with a PHP 7.0 parser before it loads the module, so methods
    // here declare no nullable return types, and log severities are numbers because the
    // PrestaShopLogger::LOG_SEVERITY_LEVEL_* constants exist only from PrestaShop 1.7.8.

    /**
     * @var PrestaShop\ModuleLibServiceContainer\DependencyInjection\ServiceContainer|null
     */
    private $serviceContainer;

    /**
     * @var AdyenPayment\Classes\PrestaShopIntegration\PrestaShopIntegrationService
     */
    private $integrationService;

    /**
     * Adyen module constructor.
     */
    public function __construct()
    {
        $this->name = 'adyenofficial';
        $this->tab = 'payments_gateways';
        $this->version = '7.5.1';

        $this->author = $this->l('Adyen');
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '1.7.5.0', 'max' => '9.2.1'];
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Adyen');
        $this->description = $this->l('Accept all payments offered by Adyen');
        $this->confirmUninstall = $this->l('Are you sure you want to uninstall?');
        $this->module_key = '0d28de799435cd859f10e31f2edafc39';
    }

    /**
     * Retrieves a service from the module's service container.
     *
     * @param string $serviceName
     *
     * @return object|null
     */
    public function getService(string $serviceName)
    {
        if ($this->serviceContainer === null) {
            $this->serviceContainer = new PrestaShop\ModuleLibServiceContainer\DependencyInjection\ServiceContainer(
                $this->name,
                $this->getLocalPath()
            );
        }

        return $this->serviceContainer->getService($serviceName);
    }

    /**
     * Returns the service handling the PrestaShop Account and CloudSync integrations.
     *
     * @return AdyenPayment\Classes\PrestaShopIntegration\PrestaShopIntegrationService
     */
    public function getIntegrationService(): AdyenPayment\Classes\PrestaShopIntegration\PrestaShopIntegrationService
    {
        if ($this->integrationService === null) {
            $this->integrationService = new AdyenPayment\Classes\PrestaShopIntegration\PrestaShopIntegrationService(
                $this
            );
        }

        return $this->integrationService;
    }

    /**
     * Gets module's context.
     *
     * @return Context|null
     */
    public function getContext()
    {
        return $this->context;
    }

    /**
     * Handle plugin installation.
     *
     * @return bool
     */
    public function install(): bool
    {
        try {
            $success = parent::install();
            $success && $this->getInstaller()->install();

            if ($success) {
                $this->getIntegrationService()->provisionPsAccounts();
                $this->getIntegrationService()->provisionPsEventBus();
            }

            return $success;
        } catch (Throwable $e) {
            $this->_errors[] = $e->getMessage();
            PrestaShopLogger::addLog(
                'Adyen plugin installation failed. Error: ' . $e->getMessage() . ' . Trace: ' . $e->getTraceAsString(),
                3
            );

            return false;
        }
    }

    /**
     * Handle plugin uninstallation.
     *
     * @return bool
     */
    public function uninstall(): bool
    {
        try {
            $success = parent::uninstall();
            $success && $this->getInstaller()->uninstall();

            return $success;
        } catch (Throwable $e) {
            $this->_errors[] = $e->getMessage();
            PrestaShopLogger::addLog(
                'Adyen plugin uninstallation failed. Error: ' . $e->getMessage() . ' . Trace: ' . $e->getTraceAsString(),
                3
            );

            return false;
        }
    }

    /**
     * @param $force_all
     *
     * @return bool
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function enable($force_all = false): bool
    {
        $this->installOverrides();
        $success = parent::enable($force_all);
        $success && $this->getInstaller()->activateCustomOrderStates();

        return $success;
    }

    /**
     * @param $force_all
     *
     * @return bool
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function disable($force_all = false): bool
    {
        $this->uninstallOverrides();
        $success = parent::disable($force_all);
        $success && $this->getInstaller()->deactivateCustomOrderStates();

        return $success;
    }

    /**
     * @return bool|int
     */
    public function installOverrides()
    {
        $this->uninstallOverrides();
        if (!$this->getInstaller()->shouldInstallOverrides()) {
            return true;
        }

        return parent::installOverrides();
    }

    /**
     * Shows the configuration page in the back office
     *
     * @return string
     *
     * @throws PrestaShopException
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     */
    public function getContent(): string
    {
        $isShopContext = Shop::getContext() === Shop::CONTEXT_SHOP;

        if (!$isShopContext) {
            $this->getContext()->controller->errors[] = $this->l('Please select the specific shop to configure.');

            return '';
        }

        if (!$this->isEnabledForShopContext()) {
            $this->getContext()->controller->errors[] = $this->l('Please enable the module.');

            return '';
        }

        AdyenPayment\Classes\Bootstrap::init();

        /** @var Adyen\Core\Infrastructure\TaskExecution\Interfaces\TaskRunnerWakeup $wakeupService */
        $wakeupService = Adyen\Core\Infrastructure\ServiceRegister::getService(
            Adyen\Core\Infrastructure\TaskExecution\Interfaces\TaskRunnerWakeup::CLASS_NAME
        );
        $wakeupService->wakeup();

        $this->loadStyles();
        $this->loadScripts();

        $this->context->smarty->assign(
            array_merge(
                [
                    'urls' => $this->getUrls(),
                    'sidebar' => $this->getSidebarContent(),
                    'translations' => $this->getTranslations(),
                ],
                $this->getIntegrationService()->getConfigurationPageContext()
            )
        );

        return $this->display($this->_path, 'views/templates/hook/index.tpl');
    }

    /**
     * @param array $params
     *
     * @return void
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    public function hookActionOrderGridDefinitionModifier(array $params)
    {
        $definition = $params['definition'];

        /** @var PrestaShop\PrestaShop\Core\Grid\Column\ColumnCollection */
        $columns = $definition->getColumns();

        $columnPspReference = new PrestaShop\PrestaShop\Core\Grid\Column\Type\Common\ActionColumn(
            'adyen_psp_reference'
        );
        $columnPspReference->setName(
            $this->trans($this->l('Adyen Psp Reference'))
        )
            ->setOptions([
                'actions' => (new PrestaShop\PrestaShop\Core\Grid\Action\Row\RowActionCollection()),
            ]);

        $columnPaymentMethod = new PrestaShop\PrestaShop\Core\Grid\Column\Type\Common\ActionColumn(
            'adyen_payment_method'
        );
        $columnPaymentMethod->setName(
            $this->trans($this->l('Adyen Payment Method'))
        )
            ->setOptions([
                'actions' => (new PrestaShop\PrestaShop\Core\Grid\Action\Row\RowActionCollection()),
            ]);

        $columns->addAfter('payment', $columnPspReference);
        $columns->addAfter('adyen_psp_reference', $columnPaymentMethod);

        $definition->setColumns($columns);
    }

    /**
     * @param array $params
     *
     * @return void
     *
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     */
    public function hookActionOrderGridPresenterModifier(array $params)
    {
        AdyenPayment\Classes\Bootstrap::init();

        $records = $params['presented_grid']['data']['records']->all();

        foreach ($records as &$record) {
            $order = new Order((int) $record['id_order']);

            if ($order->module !== 'adyenofficial') {
                $record['pspReference'] = '--';
                $record['paymentMethod'] = '--';

                continue;
            }

            if (empty($order->id_shop)) {
                $record['pspReference'] = '--';
                $record['paymentMethod'] = '--';
                continue;
            }

            /** @var Adyen\Core\BusinessLogic\Domain\TransactionHistory\Services\TransactionHistoryService $service */
            $service = Adyen\Core\Infrastructure\ServiceRegister::getService(Adyen\Core\BusinessLogic\Domain\TransactionHistory\Services\TransactionHistoryService::class);
            /** @var Adyen\Core\BusinessLogic\Domain\TransactionHistory\Models\TransactionHistory $transactionHistory */
            $transactionHistory = Adyen\Core\BusinessLogic\Domain\Multistore\StoreContext::doWithStore(
                (string) $order->id_shop,
                static function () use ($order, $service) {
                    return $service->getTransactionHistory((string) $order->id_cart);
                }
            );

            /** @var Adyen\Core\BusinessLogic\Domain\TransactionHistory\Models\HistoryItem|null $authItem */
            $authItem = $transactionHistory->getLastSuccessfulAuthorizationItem();

            $record['pspReference'] = $authItem ? $authItem->getPspReference() : '--';
            $record['paymentMethod'] = $authItem ? $authItem->getPaymentMethod() : '--';
        }

        $params['presented_grid']['data']['records'] = new PrestaShop\PrestaShop\Core\Grid\Record\RecordCollection(
            $records
        );
    }

    /**
     * Hook for adding Adyen payment options if availability condition is satisfied.
     *
     * @param array $params Array containing cookie and cart objects
     *
     * @return array
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     * @throws Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Exceptions\InvalidCurrencyCode
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     * @throws Exception
     */
    public function hookPaymentOptions(array $params): array
    {
        AdyenPayment\Classes\Bootstrap::init();
        $storeService = Adyen\Core\Infrastructure\ServiceRegister::getService(
            Adyen\Core\BusinessLogic\Domain\Integration\Store\StoreService::class
        );
        $versionHandler = $this->getVersionHandler();
        $precision = $versionHandler->getPrecision();

        $cart = $params['cart'];
        $store = $cart->id_shop;
        $paymentOptions = [];

        if ($cart->id_address_invoice !== '0' && $storeService->checkStoreConnection($store)) {
            $config = AdyenPayment\Classes\Services\CheckoutHandler::getPaymentCheckoutConfig($params['cart'], 0);

            if (!$config->isSuccessful()) {
                return [];
            }

            $availablePaymentMethods = AdyenPayment\Classes\Services\CheckoutHandler::getAvailablePaymentMethods(
                $config
            );
            $storedPaymentMethods = $config->getStoredPaymentMethodResponse();
            $surchargeLimit = 0;

            if ($this->creditCardEnabled($availablePaymentMethods)) {
                foreach ($storedPaymentMethods as $method) {
                    $paymentOption = new PrestaShop\PrestaShop\Core\Payment\PaymentOption();
                    $surchargeLimit = 0;
                    $logo = '';
                    $description = '';
                    $currency = new Currency($cart->id_currency);
                    foreach ($availablePaymentMethods as $availablePaymentMethod) {
                        if ($availablePaymentMethod->getCode() === $method->getType()) {
                            $logo = $availablePaymentMethod->getLogo();
                            $description = $availablePaymentMethod->getDescription();
                            $surchargeLimit = Tools::ps_round(
                                AdyenPayment\Classes\SurchargeCalculator::calculateSurcharge(
                                    $availablePaymentMethod,
                                    (string) $currency->conversion_rate,
                                    Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\Amount\Amount::fromFloat(
                                        $cart->getOrderTotal(),
                                        Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\Amount\Currency::fromIsoCode(
                                            $currency->iso_code
                                        )
                                    )
                                ),
                                $precision
                            );

                            break;
                        }
                    }
                    $this->getContext()->smarty->assign([
                        'paymentMethodId' => $method->getMetadata()['id'],
                        'paymentMethodType' => $method->getType(),
                        'configURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl(
                            'paymentconfig'
                        ),
                        'paymentActionURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl('payment'),
                        'paymentRedirectActionURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl(
                            'paymentredirect',
                            ['adyenPaymentType' => $method->getType()]
                        ),
                        'token' => Tools::getToken(false),
                        'stateDataURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl('statedata'),
                        'getStateDataURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl('statedataget'),
                        'balanceCheckUrl' => AdyenPayment\Classes\Utility\Url::getFrontUrl('partialpaymentbalance'),
                        'stored' => true,
                        'description' => $description,
                        'prestaVersion' => _PS_VERSION_,
                        'checkoutUrl' => $this->context->link->getPageLink('order', true, null),
                        'clickToPayLabel' => $this->l('Finish payment by saved Credit Card'),
                    ] + $this->getOnePageCheckoutSurchargeData($cart, (float) $surchargeLimit));

                    $paymentOption->setForm(
                        $this->getContext()->smarty->fetch($this->getTemplatePath('payment_method.tpl'))
                    );
                    $paymentOption->setLogo($logo);
                    $paymentOption->setModuleName($this->name);
                    $paymentOption->setCallToActionText(
                        sprintf(
                            $this->l('Pay by saved %s ending: %s'),
                            $method->getName(),
                            $method->getMetadata()['lastFour']
                        ) . ($surchargeLimit ? " (+$surchargeLimit" . $currency->sign . ')' : '')
                    );
                    $paymentOption->setForm(
                        $this->getContext()->smarty->fetch($this->getTemplatePath('payment_method.tpl'))
                    );
                    $paymentOption->setLogo($logo);
                    $paymentOption->setModuleName($this->name);

                    $paymentOptions[] = $paymentOption;
                }
            }

            foreach ($config->getRecurringPaymentMethodResponse() as $method) {
                $paymentOption = new PrestaShop\PrestaShop\Core\Payment\PaymentOption();
                $surchargeLimit = 0;
                $logo = '';
                $description = '';
                $name = '';
                $currency = new Currency($cart->id_currency);
                foreach ($availablePaymentMethods as $availablePaymentMethod) {
                    if ($availablePaymentMethod->getCode() === $method->getName()) {
                        $logo = $availablePaymentMethod->getLogo();
                        $description = $availablePaymentMethod->getDescription();
                        $name = $availablePaymentMethod->getName();
                        $surchargeLimit = Tools::ps_round(
                            AdyenPayment\Classes\SurchargeCalculator::calculateSurcharge(
                                $availablePaymentMethod,
                                (string) $currency->conversion_rate,
                                Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\Amount\Amount::fromFloat(
                                    $cart->getOrderTotal(),
                                    Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\Amount\Currency::fromIsoCode(
                                        $currency->iso_code
                                    )
                                )
                            ),
                            $precision
                        );

                        break;
                    }
                }
                $this->getContext()->smarty->assign([
                    'paymentMethodId' => $method->getMetaData()['id'],
                    'paymentMethodType' => $method->getType(),
                    'configURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl(
                        'paymentconfig'
                    ),
                    'paymentActionURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl('payment'),
                    'paymentRedirectActionURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl(
                        'paymentredirect',
                        ['adyenPaymentType' => $method->getType()]
                    ),
                    'token' => Tools::getToken(false),
                    'stateDataURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl('statedata'),
                    'getStateDataURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl('statedataget'),
                    'balanceCheckUrl' => AdyenPayment\Classes\Utility\Url::getFrontUrl('partialpaymentbalance'),
                    'stored' => true,
                    'description' => $description,
                    'prestaVersion' => _PS_VERSION_,
                    'checkoutUrl' => $this->context->link->getPageLink('order', true, null),
                    'clickToPayLabel' => $this->l('Finish payment by saved Credit Card'),
                ] + $this->getOnePageCheckoutSurchargeData($cart, (float) $surchargeLimit));

                $paymentOption->setForm(
                    $this->getContext()->smarty->fetch($this->getTemplatePath('payment_method.tpl'))
                );
                $paymentOption->setLogo($logo);
                $paymentOption->setModuleName($this->name);
                $paymentOption->setCallToActionText(
                    sprintf(
                        $this->l('Pay by saved %s'),
                        $name
                    ) . ($surchargeLimit ? " (+$surchargeLimit" . $currency->sign . ')' : '')
                );
                $paymentOption->setForm(
                    $this->getContext()->smarty->fetch($this->getTemplatePath('payment_method.tpl'))
                );
                $paymentOption->setLogo($logo);
                $paymentOption->setModuleName($this->name);

                $paymentOptions[] = $paymentOption;
            }

            foreach ($availablePaymentMethods as $method) {
                $paymentOption = new PrestaShop\PrestaShop\Core\Payment\PaymentOption();
                $this->getContext()->smarty->assign([
                    'paymentMethodId' => $method->getMethodId(),
                    'paymentMethodType' => $method->getCode(),
                    'configURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl(
                        'paymentconfig'
                    ),
                    'paymentActionURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl('payment'),
                    'paymentRedirectActionURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl(
                        'paymentredirect',
                        ['adyenPaymentType' => $method->getCode()]
                    ),
                    'token' => Tools::getToken(false),
                    'stateDataURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl('statedata'),
                    'getStateDataURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl('statedataget'),
                    'balanceCheckUrl' => AdyenPayment\Classes\Utility\Url::getFrontUrl('partialpaymentbalance'),
                    'stored' => false,
                    'description' => $method->getDescription(),
                    'prestaVersion' => _PS_VERSION_,
                    'checkoutUrl' => $this->context->link->getPageLink('order', true, null),
                    'clickToPayLabel' => $this->l('Finish payment by saved Credit Card'),
                    'orderTotalAmount' => $this->context->cart->getOrderTotal(),
                ]);

                $currency = new Currency($cart->id_currency);
                $surchargeLimit = Tools::ps_round(
                    AdyenPayment\Classes\SurchargeCalculator::calculateSurcharge(
                        $method,
                        (string) $currency->conversion_rate,
                        Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\Amount\Amount::fromFloat(
                            $cart->getOrderTotal(),
                            Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Models\Amount\Currency::fromIsoCode(
                                $currency->iso_code
                            )
                        )
                    ),
                    $precision
                );

                $paymentOption->setCallToActionText(
                    sprintf($this->l('Pay by %s'), $method->getName())
                    . ($surchargeLimit ? " (+$surchargeLimit" . $currency->sign . ')' : '')
                );
                $this->getContext()->smarty->assign(
                    $this->getOnePageCheckoutSurchargeData($cart, (float) $surchargeLimit)
                );
                $paymentOption->setForm(
                    $this->getContext()->smarty->fetch($this->getTemplatePath('payment_method.tpl'))
                );
                $paymentOption->setLogo($method->getLogo());
                $paymentOption->setModuleName($this->name);

                $paymentOptions[] = $paymentOption;
            }
        }

        return $paymentOptions;
    }

    /**
     * Returns the order total the surcharge was calculated on and the total including the surcharge, formatted
     * in the cart currency, for the One Page Checkout Place order button. The surcharge
     * is added to the order only when the order is created, so the cart total shown by One Page Checkout
     * does not include it.
     *
     * @param Cart $cart
     * @param float $surcharge
     *
     * @return array
     */
    private function getOnePageCheckoutSurchargeData(Cart $cart, float $surcharge): array
    {
        // Context::getCurrentLocale() does not exist before PrestaShop 1.7.6, and One Page Checkout
        // exists only from PrestaShop 9.2, so the module check comes first.
        if ($surcharge <= 0 || !Module::isEnabled('ps_onepagecheckout')) {
            return ['surchargeTotal' => '', 'surchargeBase' => ''];
        }

        $currency = new Currency($cart->id_currency);
        $locale = $this->getContext()->getCurrentLocale();
        // The One Page Checkout button shows the cart total on the same tax basis the customer group
        // is displayed in (CartLazyArray::getTotals uses TaxConfiguration::includeTaxes). The base
        // must match it, so the surcharge is shown for a group that is displayed without tax too.
        $orderTotal = $cart->getOrderTotal((new TaxConfiguration())->includeTaxes());

        return [
            'surchargeTotal' => $locale->formatPrice($orderTotal + $surcharge, $currency->iso_code),
            'surchargeBase' => $locale->formatPrice($orderTotal, $currency->iso_code),
        ];
    }

    /**
     * @param array $params
     *
     * @return false|string
     *
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     */
    public function hookDisplayCustomerAccount(array $params)
    {
        AdyenPayment\Classes\Bootstrap::init();

        $this->context->smarty->assign(
            [
                'storedMethods' => AdyenPayment\Classes\Utility\Url::getFrontUrl('storedmethods'),
            ]
        );

        return $this->display(__FILE__, 'views/templates/front/customer-account.tpl');
    }

    /**
     * Loads CSS and JS files on checkout page.
     *
     * @return void
     *
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     * @throws PrestaShopDatabaseException
     */
    public function hookActionFrontControllerSetMedia()
    {
        if ($this->context->controller->page_name === 'module-adyenofficial-storedmethods') {
            $this->getContext()->controller->addCSS($this->getPathUri() . 'views/css/credit-cards.css');
            $this->getContext()->controller->addJS(
                $this->getPathUri() . 'views/js/front/adyen-delete-stored-method.js'
            );
        }

        if ($this->context->controller->php_self === 'order-confirmation') {
            $this->getContext()->controller->addJS(
                $this->getPathUri() . 'views/js/front/adyen-donations-controller.js'
            );
            $this->getContext()->controller->addJS($this->getPathUri() . 'views/js/front/adyen-donations-selection.js');
            $this->getContext()->controller->addJS(
                $this->getPathUri() . 'views/js/front/adyen-order-confirmation.js'
            );
        }

        if ($this->context->controller->php_self === 'order') {
            $this->getContext()->controller->addJS($this->getPathUri() . 'views/js/front/adyen-payment-selection.js');
            $this->getContext()->controller->addJS($this->getPathUri() . 'views/js/front/adyen-wallets.js');

            if ($message = $this->l(AdyenPayment\Classes\Utility\SessionService::get('errorMessage'))) {
                $this->getContext()->controller->errors[] = $message;
            }
        }

        if ($this->context->controller->php_self === 'cart' && $this->verifyIfExpressCheckoutShouldBeDisplayed()) {
            $this->getContext()->controller->addJS(
                $this->getPathUri() . 'views/js/front/adyen-cart-express-checkout.js'
            );
            $this->getContext()->controller->addJS(
                $this->getPathUri() . 'views/js/front/adyen-wallets-service.js'
            );

            if ($message = $this->l(AdyenPayment\Classes\Utility\SessionService::get('errorMessage'))) {
                $this->getContext()->controller->errors[] = $message;
            }
        }

        if ($this->context->controller->php_self === 'product' && $this->verifyIfExpressCheckoutShouldBeDisplayed()) {
            $this->getContext()->controller->addJS(
                $this->getPathUri() . 'views/js/front/adyen-product-express-checkout.js'
            );
            $this->getContext()->controller->addJS(
                $this->getPathUri() . 'views/js/front/adyen-wallets-service.js'
            );

            if ($message = $this->l(AdyenPayment\Classes\Utility\SessionService::get('errorMessage'))) {
                $this->getContext()->controller->warning[] = $message;
            }
        }

        if ($this->shouldLoadWebSdk()) {
            $this->getContext()->controller->addCSS($this->getPathUri() . 'views/css/adyen-checkout.css');
            $this->getContext()->controller->addJS($this->getPathUri() . 'views/js/front/adyen-checkout-controller.js');
            $this->getContext()->controller->addJS(
                $this->getPathUri() . 'views/js/front/adyen-payment-additional-action.js'
            );
        }
    }

    /**
     * Renders the Adyen Web SDK script and stylesheet tags with Subresource Integrity attributes.
     *
     * PrestaShop's asset managers drop the integrity and crossorigin attributes, so the tags are
     * emitted from a template instead of registerJavascript() / registerStylesheet().
     *
     * @return string
     */
    public function hookDisplayHeader(): string
    {
        if (!$this->active || !$this->shouldLoadWebSdk()) {
            return '';
        }

        $this->context->smarty->assign([
            'adyenWebSdkCssUrl' => AdyenPayment\Classes\Utility\WebSdk::cssUrl(),
            'adyenWebSdkJsUrl' => AdyenPayment\Classes\Utility\WebSdk::jsUrl(),
            'adyenWebSdkCssIntegrity' => AdyenPayment\Classes\Utility\WebSdk::CSS_INTEGRITY,
            'adyenWebSdkJsIntegrity' => AdyenPayment\Classes\Utility\WebSdk::JS_INTEGRITY,
        ]);

        return $this->display(__FILE__, 'views/templates/hook/web-sdk.tpl');
    }

    /**
     * Hook for adding Adyen express checkout buttons if availability condition is satisfied.
     *
     * @return string
     *
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     * @throws PrestaShopDatabaseException
     */
    public function hookDisplayProductActions(): string
    {
        $configUrl = AdyenPayment\Classes\Utility\Url::getFrontUrl('paymentconfigexpresscheckout');
        $paymentUrl = AdyenPayment\Classes\Utility\Url::getFrontUrl('paymentproduct');

        return $this->displayExpress($configUrl, $paymentUrl);
    }

    /**
     * Hook for adding Adyen express checkout buttons if availability condition is satisfied.
     *
     * @return string
     *
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     * @throws PrestaShopDatabaseException
     */
    public function hookDisplayProductAdditionalInfo(): string
    {
        $configUrl = AdyenPayment\Classes\Utility\Url::getFrontUrl('paymentconfigexpresscheckout');
        $paymentUrl = AdyenPayment\Classes\Utility\Url::getFrontUrl('paymentproduct');

        return $this->displayExpress($configUrl, $paymentUrl);
    }

    /**
     * Hook for adding Adyen express checkout buttons if availability condition is satisfied.
     *
     * @return string
     *
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     * @throws PrestaShopDatabaseException
     */
    public function hookDisplayExpressCheckout(): string
    {
        // One Page Checkout renders this hook on the checkout page, where no express checkout
        // script is loaded and its hidden inputs would shadow those of the payment options.
        if ($this->context->controller->php_self === 'order') {
            return '';
        }

        $configUrl = AdyenPayment\Classes\Utility\Url::getFrontUrl(
            'paymentconfigexpresscheckout'
        );
        $paymentUrl = AdyenPayment\Classes\Utility\Url::getFrontUrl('payment');

        return $this->displayExpress($configUrl, $paymentUrl);
    }

    /**
     * Hook for displaying tab link on order page.
     *
     * @param array $params hook parameters containing ID of the order
     *
     * @return string Tab link HTML as string
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     *
     * @since 1.7.7
     */
    public function hookDisplayAdminOrderTabLink(array $params): string
    {
        return $this->displayTabLink($params['id_order']);
    }

    /**
     * Hook for displaying tab link on order page
     * Removed in 1.7.7 in favor of displayAdminOrderTabLink.
     *
     * @param array $params Hook parameters containing ID of the order
     *
     * @return string Tab link HTML as string
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     */
    public function hookDisplayAdminOrderTabShip(array $params): string
    {
        return $this->displayTabLink($params['order']->id);
    }

    /**
     * Hook for displaying tab content on order page.
     *
     * @param array $params Hook parameters
     *
     * @return string
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     *
     * @since 1.7.7
     */
    public function hookDisplayAdminOrderTabContent(array $params): string
    {
        return $this->displayTabContent($params['id_order']);
    }

    /**
     * Hook for displaying tab content on order page
     * Removed in 1.7.7 in favor of displayAdminOrderTabContent
     *
     * @param array $params Hook parameters
     *
     * @return string Tab content HTML as string
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     */
    public function hookDisplayAdminOrderContentShip(array $params): string
    {
        return $this->displayTabContent($params['order']->id);
    }

    /**
     * @param array $params
     *
     * @return void
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     * @throws Adyen\Core\BusinessLogic\Domain\TransactionHistory\Exceptions\InvalidMerchantReferenceException
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     * @throws Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Exceptions\InvalidCurrencyCode
     */
    public function hookActionOrderStatusUpdate(array $params)
    {
        $order = new Order($params['id_order']);
        $newOrderStatus = $params['newOrderStatus'];

        if (
            $order->module !== $this->name
            || $newOrderStatus->id == $order->current_state
            || in_array(Tools::getValue('controller'), ['asyncprocess', 'webhook'])
        ) {
            return;
        }

        AdyenPayment\Classes\Services\OrderStatusHandler::handleOrderStatusChange($order, $newOrderStatus->id);
    }

    /**
     * Hook for adding JS && CSS to admin controllers.
     *
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     */
    public function hookActionAdminControllerSetMedia()
    {
        $order = new Order(AdyenPayment\Classes\Utility\AdminRequest::getOrderId());

        $currentController = AdyenPayment\Classes\Utility\AdminRequest::getControllerName();

        if ($currentController === 'AdminOrders') {
            $this->getContext()->controller->addJS(
                [
                    $this->getPathUri() . $this->getVersionHandler()->backofficeOrderJS(),
                ]
            );
        }
        if ($order->module !== $this->name
            && !AdyenPayment\Classes\Services\OrderStatusHandler::shouldGeneratePaymentLinkForNonAdyenOrder($order)) {
            return;
        }

        if ($message = $this->l(AdyenPayment\Classes\Utility\SessionService::get('errorMessage'))) {
            $this->getContext()->controller->errors[] = $message;
        }
        if ($message = $this->l(AdyenPayment\Classes\Utility\SessionService::get('successMessage'))) {
            $this->getContext()->controller->informations[] = $message;
        }

        $this->getContext()->controller->addJS(
            [
                $this->getPathUri() . 'views/js/admin/adyen-order-tab-content.js',
                $this->getPathUri() . 'views/js/admin/adyen-ajax-service.js',
            ]
        );
    }

    /**
     * Hook for handling partial refund through Return products option.
     *
     * @param array $params Array containing order, cart and product list of partial refund
     *
     * @return void
     *
     * @throws Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Exceptions\InvalidCurrencyCode
     * @throws Adyen\Core\BusinessLogic\Domain\TransactionHistory\Exceptions\InvalidMerchantReferenceException
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     */
    public function hookActionOrderSlipAdd(array $params)
    {
        $order = $params['order'];

        if ($order->module !== $this->name) {
            return;
        }

        AdyenPayment\Classes\Services\RefundHandler::handleRefund($order, $params['qtyList'] ?? []);
    }

    /**
     * @param array $params
     *
     * @return false|string|null
     */
    public function hookDisplayOrderConfirmation(array $params)
    {
        if (!$this->active) {
            return null;
        }

        $cartId = AdyenPayment\Classes\Utility\SessionService::get('cartId');
        $adyenAction = AdyenPayment\Classes\Utility\SessionService::get('adyenAction');
        $adyenPaymentType = AdyenPayment\Classes\Utility\SessionService::get('adyenPaymentMethodType');

        $additionalActionConfig = [
            'adyenAction' => $adyenAction,
            'checkoutConfigUrl' => AdyenPayment\Classes\Utility\Url::getFrontUrl(
                'paymentconfig'
            ),
            'additionalDataUrl' => AdyenPayment\Classes\Utility\Url::getFrontUrl(
                'paymentredirect',
                [
                    'adyenMerchantReference' => $cartId,
                    'adyenPaymentType' => $adyenPaymentType,
                    'adyenPage' => 'thankYou',
                ]
            ),
        ];

        $storeId = $params['order']->id_shop;
        $adyenGivingInformation = Adyen\Core\BusinessLogic\AdminAPI\AdminAPI::get()->adyenGivingSettings(
            $storeId
        )->getAdyenGivingSettings()->toArray();

        $cart = new Cart($params['order']->id_cart);
        $donationConfig = [
            'enabled' => $adyenGivingInformation['enableAdyenGiving'],
            'donationsConfigUrl' => AdyenPayment\Classes\Utility\Url::getFrontUrl(
                'adyendonationsconfig',
                [
                    'merchantReference' => $cart->id,
                    'key' => $cart->secure_key,
                    'module' => $params['order']->module,
                ]
            ),
            'makeDonationsUrl' => AdyenPayment\Classes\Utility\Url::getFrontUrl(
                'adyenmakedonation',
                [
                    'merchantReference' => $cart->id,
                    'key' => $cart->secure_key,
                    'module' => $params['order']->module,
                ]
            ),
        ];

        $this->context->smarty->assign(
            array_merge($additionalActionConfig, $donationConfig)
        );

        return $this->display(__FILE__, '/views/templates/front/adyen-combined-order-confirmation.tpl');
    }

    /**
     * @return array[]
     *
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     */
    public function hookModuleRoutes(): array
    {
        AdyenPayment\Classes\Bootstrap::init();

        return [
            'module-adyenofficial-applepay' => [
                'controller' => 'applepay',
                'rule' => '.well-known/apple-developer-merchantid-domain-association',
                'keywords' => [
                    'link_rewrite' => [
                        'regexp' => '[_a-zA-Z0-9-\pL]*',
                        'param' => 'link_rewrite',
                    ],
                ],
                'params' => [
                    'fc' => 'module',
                    'module' => 'adyenofficial',
                ],
            ],
        ];
    }

    /**
     * Hook for displaying header data used in BO.
     *
     * @return string Header HTML data as string
     *
     * @throws PrestaShopException
     * @throws Exception
     */
    public function hookDisplayBackOfficeHeader(): string
    {
        AdyenPayment\Classes\Bootstrap::init();

        if (!$this->isEnabled($this->name)
            || AdyenPayment\Classes\Utility\AdminRequest::getControllerName() !== 'AdminOrders') {
            return '';
        }
        $generalSettings = Adyen\Core\BusinessLogic\AdminAPI\AdminAPI::get()->generalSettings((string) Context::getContext()->shop->id)->getGeneralSettings();

        if (!$generalSettings->isSuccessful() || !$generalSettings->toArray()['enablePayByLink']) {
            return '';
        }
        $expirationTime = $generalSettings->toArray()['defaultLinkExpirationTime'];
        $date = Adyen\Core\Infrastructure\Utility\TimeProvider::getInstance()->getCurrentLocalTime()->add(
            new DateInterval('P' . $expirationTime . 'D')
        )->format('Y-m-d');
        $this->getContext()->smarty->assign(['payByLinkTitle' => $generalSettings->toArray()['payByLinkTitle'], 'expirationDate' => $date]);

        return $this->display($this->getPathUri(), $this->getVersionHandler()->backofficeOrderTemplate());
    }

    /**
     * @param array $params
     *
     * @return void
     *
     * @throws Adyen\Core\BusinessLogic\Domain\TransactionHistory\Exceptions\InvalidMerchantReferenceException
     * @throws Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Exceptions\InvalidCurrencyCode
     */
    public function hookActionValidateOrder(array $params)
    {
        AdyenPayment\Classes\Bootstrap::init();

        if (!isset($this->getContext()->controller)
            || 'admin' !== $this->getContext()->controller->controller_type
            || $params['order']->module !== $this->name) {
            return;
        }

        // When the expiration date is not submitted, the core falls back to the default expiration from general settings.
        $expiresAt = Tools::getValue('adyen-expires-at-date');
        $expiresAt = !empty($expiresAt) ? new DateTime($expiresAt) : null;
        /** @var Order $order */
        $order = $params['order'];
        $currency = new Currency($order->id_currency);

        if (empty($order->id_shop)) {
            AdyenPayment\Classes\Utility\SessionService::set(
                'errorMessage',
                $this->l('Payment link generation failed. Reason: missing shop context.')
            );

            return;
        }

        $paymentLink = Adyen\Core\BusinessLogic\AdminAPI\AdminAPI::get()->paymentLink((string) $order->id_shop)
            ->createPaymentLink(
                new Adyen\Core\BusinessLogic\AdminAPI\PaymentLink\Request\CreatePaymentLinkRequest($order->getOrdersTotalPaid(), $currency->iso_code, (string) $order->id_cart, $expiresAt));

        if ($paymentLink->isSuccessful()) {
            AdyenPayment\Classes\Utility\SessionService::set(
                'successMessage',
                $this->l('Payment link successfully generated.')
            );

            return;
        }

        AdyenPayment\Classes\Utility\SessionService::set(
            'errorMessage',
            $this->l('Payment link generation failed. Reason: ') . ($paymentLink->toArray()['errorMessage'] ?? '')
        );
    }

    /**
     * Hook for altering email template variables before sending.
     *
     * @param array $params Array of parameters including template_vars array and cart
     *
     * @return void
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     * @throws Exception
     */
    public function hookSendMailAlterTemplateVars(array &$params)
    {
        if (isset($params['template_vars']['{adyen_payment_link}']) || !isset($params['template_vars']['{id_order}'])) {
            return;
        }

        $order = new Order($params['template_vars']['{id_order}']);

        if (empty($order->id_shop)) {
            return;
        }

        AdyenPayment\Classes\Bootstrap::init();

        /** @var Adyen\Core\BusinessLogic\Domain\TransactionHistory\Services\TransactionHistoryService $service */
        $service = Adyen\Core\Infrastructure\ServiceRegister::getService(Adyen\Core\BusinessLogic\Domain\TransactionHistory\Services\TransactionHistoryService::class);
        /** @var Adyen\Core\BusinessLogic\Domain\TransactionHistory\Models\TransactionHistory $transactionHistory */
        $transactionHistory = Adyen\Core\BusinessLogic\Domain\Multistore\StoreContext::doWithStore(
            (string) $order->id_shop,
            static function () use ($order, $service) {
                return $service->getTransactionHistory((string) $order->id_cart);
            }
        );

        $link = $transactionHistory->getPaymentLink() ? $transactionHistory->getPaymentLink()->getUrl() : '';

        $params['template_vars']['{adyen_payment_link}'] = $link;
    }

    /**
     * @param array $params
     *
     * @return void
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     * @throws Adyen\Core\BusinessLogic\Domain\AuthorizationAdjustment\Exceptions\AdjustmentRequestAlreadySentException
     * @throws Adyen\Core\BusinessLogic\Domain\AuthorizationAdjustment\Exceptions\AmountNotChangedException
     * @throws Adyen\Core\BusinessLogic\Domain\AuthorizationAdjustment\Exceptions\InvalidAmountException
     * @throws Adyen\Core\BusinessLogic\Domain\AuthorizationAdjustment\Exceptions\InvalidAuthorizationTypeException
     * @throws Adyen\Core\BusinessLogic\Domain\AuthorizationAdjustment\Exceptions\InvalidPaymentStateException
     * @throws Adyen\Core\BusinessLogic\Domain\AuthorizationAdjustment\Exceptions\OrderFullyCapturedException
     * @throws Adyen\Core\BusinessLogic\Domain\AuthorizationAdjustment\Exceptions\PaymentLinkExistsException
     * @throws Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Exceptions\CurrencyMismatchException
     * @throws Adyen\Core\BusinessLogic\Domain\Checkout\PaymentRequest\Exceptions\InvalidCurrencyCode
     * @throws Adyen\Core\BusinessLogic\Domain\TransactionHistory\Exceptions\InvalidMerchantReferenceException
     */
    public function hookActionObjectOrderUpdateAfter(array $params)
    {
        $order = new Order($params['object']->id);

        if (
            $order->module !== $this->name
            || in_array(Tools::getValue('controller'), ['asyncprocess', 'webhook'])
        ) {
            return;
        }

        AdyenPayment\Classes\Services\OrderModificationHandler::handleOrderModification($order);
    }

    /**
     * @param array $transactionDetails
     *
     * @return array|null
     */
    private function getAuthorisationDetail(array $transactionDetails)
    {
        $filteredDetails = array_filter($transactionDetails, function ($detail) {
            return isset($detail['status']) && $detail['status'] === true;
        });

        if (empty($filteredDetails)) {
            return null;
        }

        $reversedDetails = array_reverse($filteredDetails);

        $index = array_search(
            Adyen\Webhook\EventCodes::AUTHORISATION,
            array_column($reversedDetails, 'eventCode'),
            true
        );

        if ($index === false || !isset($reversedDetails[$index])) {
            return null;
        }

        return $reversedDetails[$index];
    }

    /**
     * Creates Adyen Installer.
     *
     * @return AdyenPayment\Classes\Utility\Installer
     */
    private function getInstaller(): AdyenPayment\Classes\Utility\Installer
    {
        return new AdyenPayment\Classes\Utility\Installer($this);
    }

    /**
     * Loads Adyen stylesheets.
     *
     * @return void
     */
    private function loadStyles()
    {
        $this->context->controller->addCSS(
            [
                $this->getPathUri() . 'views/css/adyen-core.css?v=' . $this->version,
                $this->getPathUri() . 'views/css/adyen-presta.css?v=' . $this->version,
            ],
            'all',
            null,
            false
        );
    }

    /**
     * Loads Adyen scripts.
     *
     * @return void
     */
    private function loadScripts()
    {
        $this->context->controller->addJS(
            [
                $this->getPathUri() . 'views/js/AjaxService.js',
                $this->getPathUri() . 'views/js/TranslationService.js',
                $this->getPathUri() . 'views/js/ElementGenerator.js',
                $this->getPathUri() . 'views/js/StateController.js',
                $this->getPathUri() . 'views/js/ConnectionController.js',
                $this->getPathUri() . 'views/js/DataTableComponent.js',
                $this->getPathUri() . 'views/js/DropdownComponent.js',
                $this->getPathUri() . 'views/js/ModalComponent.js',
                $this->getPathUri() . 'views/js/MultiselectDropdownComponent.js',
                $this->getPathUri() . 'views/js/NotificationsController.js',
                $this->getPathUri() . 'views/js/PageControllerFactory.js',
                $this->getPathUri() . 'views/js/PaymentsController.js',
                $this->getPathUri() . 'views/js/ResponseService.js',
                $this->getPathUri() . 'views/js/SettingsController.js',
                $this->getPathUri() . 'views/js/StateUUIDService.js',
                $this->getPathUri() . 'views/js/TableFilterComponent.js',
                $this->getPathUri() . 'views/js/TemplateService.js',
                $this->getPathUri() . 'views/js/UtilityService.js',
                $this->getPathUri() . 'views/js/ValidationService.js',
            ],
            false
        );
    }

    /**
     * Returns Adyen module controller  URLs.
     *
     * @return array
     *
     * @throws PrestaShopException
     */
    private function getUrls(): array
    {
        return [
            'connection' => [
                'getSettingsUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenAuthorization',
                    'getConnectionSettings',
                    '{storeId}'
                ),
                'submitUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenAuthorization',
                    'connect',
                    '{storeId}'
                ),
                'disconnectUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenDisconnect',
                    'disconnect',
                    '{storeId}'
                ),
                'getMerchantsUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenMerchant',
                    'index',
                    '{storeId}'
                ),
                'validateConnectionUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenValidateConnection',
                    'validate',
                    '{storeId}'
                ),
                'validateWebhookUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenWebhookValidation',
                    'validate',
                    '{storeId}'
                ),
            ],
            'payments' => [
                'getAvailablePaymentsUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenPayment',
                    'getAvailableMethods',
                    '{storeId}'
                ),
                'getConfiguredPaymentsUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenPayment',
                    'getConfiguredMethods',
                    '{storeId}'
                ),
                'getMethodConfigurationUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenPayment',
                    'getMethodById',
                    '{storeId}',
                    '{methodId}'
                ),
                'addMethodConfigurationUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenPayment',
                    'saveMethod',
                    '{storeId}'
                ),
                'saveMethodConfigurationUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenPayment',
                    'updateMethod',
                    '{storeId}'
                ),
                'deleteMethodConfigurationUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenPayment',
                    'deleteMethod',
                    '{storeId}',
                    '{methodId}'
                ),
            ],
            'stores' => [
                'storesUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenShopInformation',
                    'getStores'
                ),
                'currentStoreUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenShopInformation',
                    'getCurrentStore'
                ),
                'switchContextUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenShopInformation',
                    'switchContext',
                    '{storeId}'
                ),
            ],
            'integration' => [
                'stateUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenState',
                    'index',
                    '{storeId}'
                ),
            ],
            'version' => [
                'versionUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenVersion',
                    'getVersion'
                ),
            ],
            'settings' => [
                'getShippingStatusesUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenOrderStatuses',
                    'getOrderStatuses',
                    '{storeId}'
                ),
                'getSettingsUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenGeneralSettings',
                    'getGeneralSettings',
                    '{storeId}'
                ),
                'saveSettingsUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenGeneralSettings',
                    'putGeneralSettings',
                    '{storeId}'
                ),
                'getOrderMappingsUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenOrderStatusMap',
                    'getOrderStatusMap',
                    '{storeId}'
                ),
                'saveOrderMappingsUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenOrderStatusMap',
                    'putOrderStatusMap',
                    '{storeId}'
                ),
                'getGivingUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenGivingSettings',
                    'getAdyenGivingSettings',
                    '{storeId}'
                ),
                'saveGivingUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenGivingSettings',
                    'putAdyenGivingSettings',
                    '{storeId}'
                ),
                'webhookValidationUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenWebhookValidation',
                    'validate',
                    '{storeId}'
                ),
                'downloadWebhookReportUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenWebhookValidation',
                    'validateReport',
                    '{storeId}'
                ),
                'integrationValidationUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenAutoTest',
                    'startAutoTest'
                ),
                'integrationValidationTaskCheckUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenAutoTest',
                    'autoTestStatus',
                    null,
                    null,
                    '{queueItemId}'
                ),
                'downloadIntegrationReportUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenAutoTest',
                    'getReport'
                ),
                'downloadSystemInfoFileUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenSystemInfo',
                    'systemInfo'
                ),
                'getSystemInfoUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenDebug',
                    'getDebugMode'
                ),
                'saveSystemInfoUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenDebug',
                    'setDebugMode'
                ),
                'webhookReRegistrationUrl' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenAuthorization',
                    'reRegisterWebhooks',
                    '{storeId}'
                ),
            ],
            'notifications' => [
                'getShopEventsNotifications' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenNotifications',
                    'getNotifications',
                    '{storeId}'
                ),
                'getWebhookEventsNotifications' => AdyenPayment\Classes\Utility\Url::getAdminUrl(
                    'AdyenWebhookNotifications',
                    'getWebhookNotifications',
                    '{storeId}'
                ),
            ],
        ];
    }

    /**
     * Returns Adyen module sidebar.
     *
     * @return false|string
     */
    private function getSidebarContent()
    {
        return file_get_contents(__DIR__ . '/views/templates/sidebar.html');
    }

    /**
     * @return array
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    private function getTranslations(): array
    {
        return [
            'default' => $this->getDefaultTranslations(),
            'current' => $this->getCurrentTranslations(),
        ];
    }

    /**
     * @return mixed
     */
    private function getDefaultTranslations()
    {
        $baseDir = __DIR__ . '/views/lang/';

        return json_decode(file_get_contents($baseDir . 'en.json'), true);
    }

    /**
     * @return mixed
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    private function getCurrentTranslations()
    {
        $baseDir = __DIR__ . '/views/lang/';
        $locale = $this->getLocale();
        $file = file_exists($baseDir . $locale . '.json') ? $baseDir . $locale . '.json' : $baseDir . 'en.json';

        return json_decode(file_get_contents($file), true);
    }

    /**
     * @return string
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     */
    private function getLocale(): string
    {
        $locale = new Language(Context::getContext()->employee->id_lang);

        return in_array($locale->iso_code, ['en', 'de', 'nl']) ? $locale->iso_code : 'en';
    }

    /**
     * @param array $availablePaymentMethods
     *
     * @return bool
     */
    private function creditCardEnabled(array $availablePaymentMethods): bool
    {
        foreach ($availablePaymentMethods as $method) {
            if ($method->getCode() === 'scheme') {
                return true;
            }
        }

        return false;
    }

    /**
     * Display tab link on order page.
     *
     * @param int $orderId
     *
     * @return string
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     */
    private function displayTabLink(int $orderId): string
    {
        $order = new Order($orderId);

        if ($order->module !== $this->name
            && !AdyenPayment\Classes\Services\OrderStatusHandler::shouldGeneratePaymentLinkForNonAdyenOrder($order)) {
            return '';
        }

        AdyenPayment\Classes\Bootstrap::init();

        $this->getContext()->smarty->assign(
            ['adyen_name' => $this->l('Adyen Payment')]
        );

        return $this->display(__FILE__, $this->getVersionHandler()->tabLink());
    }

    /**
     * Displays tab content on order page.
     *
     * @param int $orderId
     *
     * @return string
     *
     * @throws PrestaShopDatabaseException
     * @throws PrestaShopException
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     * @throws Exception
     */
    private function displayTabContent(int $orderId): string
    {
        $order = new Order($orderId);

        if ($order->module !== $this->name
            && !AdyenPayment\Classes\Services\OrderStatusHandler::shouldGeneratePaymentLinkForNonAdyenOrder($order)) {
            return $this->display(__FILE__, 'adyen-empty-tab.tpl');
        }

        /** @var Adyen\Core\BusinessLogic\Domain\TransactionHistory\Services\TransactionHistoryService $service */
        /** @var Adyen\Core\BusinessLogic\Domain\TransactionHistory\Services\TransactionHistoryService $service */
        $service = Adyen\Core\Infrastructure\ServiceRegister::getService(Adyen\Core\BusinessLogic\Domain\TransactionHistory\Services\TransactionHistoryService::class);
        /** @var Adyen\Core\BusinessLogic\Domain\TransactionHistory\Models\TransactionHistory $transactionHistory */
        $transactionHistory = Adyen\Core\BusinessLogic\Domain\Multistore\StoreContext::doWithStore(
            $order->id_shop ? (string) $order->id_shop : '',
            static function () use ($order, $service) {
                return $service->getTransactionHistory((string) $order->id_cart);
            }
        );

        $payByLink = $transactionHistory->collection()->filterAllByEventCode(Adyen\Core\BusinessLogic\Domain\ShopNotifications\Models\ShopEvents::PAYMENT_LINK_CREATED);
        $lastAuthorization = $transactionHistory->collection()->filterByEventCode(Adyen\Webhook\EventCodes::AUTHORISATION)->first();

        $currency = new Currency($order->id_currency);
        $transactionDetails = AdyenPayment\Classes\Services\TransactionDetailsHandler::getTransactionDetails($order);
        $result['history'] = [];
        $generalSettings = Adyen\Core\BusinessLogic\AdminAPI\AdminAPI::get()->generalSettings((string) Context::getContext()->shop->id)->getGeneralSettings();
        $paymentLinkEnabled = $generalSettings->isSuccessful() && $generalSettings->toArray()['enablePayByLink'];
        AdyenPayment\Classes\Bootstrap::init();
        $paymentLink = '';
        $capturableAmount = 0;
        $shouldDisplayPaymentLink = false;
        $shouldDisplayPaymentLinkForNonAdyenOrder = $paymentLinkEnabled;
        $statuses = [];
        $sorted = [];
        $authorizationAdjustment = true;

        foreach ($transactionDetails as $transactionDetail) {
            $authorisationDetail = $this->getAuthorisationDetail($transactionDetail);

            if (!$authorisationDetail) {
                continue;
            }

            if (!empty($authorisationDetail['eventCode']) && in_array(
                $authorisationDetail['eventCode'],
                [Adyen\Webhook\EventCodes::ORDER_CLOSED, Adyen\Webhook\EventCodes::ORDER_OPENED],
                true)
            ) {
                $result['history'][] = [
                    'transactionHistory' => [0 => $authorisationDetail],
                    'originalReference' => '',
                ];

                /** @noinspection SlowArrayOperationsInLoopInspection */
                $sorted = array_merge($sorted, [0 => $authorisationDetail]);

                continue;
            }

            if (
                $lastAuthorization
                && !$payByLink->isEmpty()
                && $authorisationDetail['authorizationPspReference'] !== $lastAuthorization->getPspReference()
            ) {
                $result['history'][] = [
                    'transactionHistory' => [0 => $transactionDetail],
                    'originalReference' => '',
                ];

                /** @noinspection SlowArrayOperationsInLoopInspection */
                $sorted = array_merge($sorted, $transactionDetail);

                continue;
            }

            $lastDetail = end($transactionDetail);
            $statuses[] = $lastDetail['paymentState'];

            $result['history'][] = [
                'transactionDate' => $authorisationDetail['date'] ?? '',
                'originalReference' => $authorisationDetail['pspReference'] ?? '',
                'paymentMethod' => $authorisationDetail['paymentMethodType'] ?? '',
                'methodLogo' => $authorisationDetail['paymentMethod'] ?? '',
                'orderAmount' => $authorisationDetail['paidAmount'] ?? '',
                'refundedAmount' => $authorisationDetail['refundAmount'] ?? '',
                'status' => ucfirst(strtolower($lastDetail['paymentState'] ?? '')),
                'statusDate' => $lastDetail['date'] ?? '',
                'riskScore' => $authorisationDetail['riskScore'] ?? '',
                'captureAvailable' => $lastDetail['captureSupported'] ?? '',
                'partialCapture' => $lastDetail['partialCapture'] ?? '',
                'capturableAmount' => $authorisationDetail['capturableAmount'] ?? '',
                'authorizationAdjustmentAmount' => $authorisationDetail['authorizationAdjustmentAmount'] ?? '0',
                'currency' => $currency->symbol !== '' ? $currency->symbol : ($currency->sign !== '' ? $currency->sign : ''),
                'currencyISO' => $currency->iso_code,
                'transactionHistory' => $transactionDetail,
                'captureURL' => $this->getAction('AdyenCapture', 'captureOrder', ['ajax' => true]),
                'orderId' => $orderId,
                'adyenLink' => $authorisationDetail['viewOnAdyenUrl'] ?? '',
                'refundSupported' => $authorisationDetail['refund'] ?? false,
            ];

            $authorizationAdjustment &= $lastDetail['authorizationAdjustmentAvailable'];

            /** @noinspection SlowArrayOperationsInLoopInspection */
            $sorted = array_merge($sorted, $transactionDetail);

            $capturableAmount += (int) $authorisationDetail['capturableAmount'];
            if (!$paymentLink) {
                $paymentLink = $authorisationDetail['paymentLink'] ?? '';
            }

            if (!$shouldDisplayPaymentLink) {
                $shouldDisplayPaymentLink = $authorisationDetail['displayPaymentLink'] ?? false;
            }

            if (!$shouldDisplayPaymentLinkForNonAdyenOrder) {
                $shouldDisplayPaymentLinkForNonAdyenOrder = $authorisationDetail['displayPaymentLink'] ?? $paymentLinkEnabled;
            }
        }

        $status = $lastDetail['paymentState'] ?? '';

        if (in_array('failed', $statuses, true)) {
            $status = 'failed';
        }

        if (in_array('cancelled', $statuses, true) && $generalSettings->toArray()['cancelledPartialPayment']) {
            $status = 'cancelled';
        }

        if (in_array('refunded', $statuses, true)) {
            if (in_array('paid', $statuses, true) || in_array('new', $statuses, true)) {
                $status = 'partially refunded';
            } else {
                $status = 'refunded';
            }
        }

        if (!$payByLink->isEmpty()) {
            foreach ($transactionDetails as $transactionDetail) {
                foreach ($transactionDetail as $detail) {
                    if (($detail['eventCode'] ?? '') !== Adyen\Core\BusinessLogic\Domain\ShopNotifications\Models\ShopEvents::PAYMENT_LINK_CREATED) {
                        continue;
                    }

                    if (!$paymentLink) {
                        $paymentLink = $detail['paymentLink'] ?? '';
                    }

                    if (!$shouldDisplayPaymentLink) {
                        $shouldDisplayPaymentLink = $detail['displayPaymentLink'] ?? false;
                    }
                }
            }
        }

        $result['adyenPaymentLink'] = $paymentLink;
        $result['adyenGeneratePaymentLink'] = $this->getAction('AdyenPaymentLink', 'generatePaymentLink', ['ajax' => true]);
        $result['shouldDisplayPaymentLink'] = $shouldDisplayPaymentLink;
        $result['capturableAmount'] = $capturableAmount > 0 ? $capturableAmount : '';
        $result['shouldDisplayPaymentLinkForNonAdyenOrder'] = $shouldDisplayPaymentLinkForNonAdyenOrder;
        $result['isAdyenOrder'] = $order->module === $this->name;
        $result['status'] = ucfirst(strtolower($status));
        $result['statusDate'] = $lastDetail['date'] ?? '';
        $result['merchantID'] = $lastDetail['merchantAccountCode'] ?? '';
        $result['riskScore'] = $authorisationDetail['riskScore'] ?? '';
        $result['authorizationAdjustmentDate'] = $lastDetail['authorizationAdjustmentDate'] ?? '';
        $result['extendAuthorizationURL'] = $this->getAction('AdyenAuthorizationAdjustment', 'extendAuthorization',
            ['ajax' => true]);
        $result['authorizationAdjustmentAmount'] = $lastDetail['authorizationAdjustmentAmount'] ?? '0';
        $result['displayAdjustmentButton'] = (bool) $lastAuthorization && $authorizationAdjustment;
        $result['orderId'] = $orderId;

        usort($sorted, static function ($a, $b) {
            return strtotime($a['date']) - strtotime($b['date']);
        });
        $result['transactionDetailsSorted'] = $sorted;

        $this->getContext()->smarty->assign($result);

        return $this->display(__FILE__, $this->getVersionHandler()->tabContent());
    }

    /**
     * Returns Version175 instance if PrestaShop version is < than 1.7.7.
     * Otherwise instance of Version177 is returned.
     *
     * @return AdyenPayment\Classes\Version\Contract\VersionHandler
     */
    private function getVersionHandler(): AdyenPayment\Classes\Version\Contract\VersionHandler
    {
        return Adyen\Core\Infrastructure\ServiceRegister::getService(
            AdyenPayment\Classes\Version\Contract\VersionHandler::class
        );
    }

    /**
     * Retrieves link to controller and it's appropriate method.
     *
     * @param string $controller Controller name
     * @param string $action Method name
     * @param array $params URL parameters
     *
     * @return string Action link
     *
     * @throws PrestaShopException
     */
    private function getAction(string $controller, string $action, array $params): string
    {
        $query = array_merge(['action' => $action], $params);

        return $this->getContext()->link->getAdminLink($controller) .
            '&' . http_build_query($query);
    }

    /**
     * @param $configUrl
     * @param $paymentUrl
     *
     * @return string
     *
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     * @throws PrestaShopDatabaseException
     */
    private function displayExpress($configUrl, $paymentUrl): string
    {
        $this->getContext()->smarty->assign([
            'adyenShowExpressCheckout' => $this->verifyIfExpressCheckoutShouldBeDisplayed(),
            'configURL' => $configUrl,
            'paymentActionURL' => $paymentUrl,
            'token' => Tools::getToken(false),
            'stateDataURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl('statedata'),
            'getStateDataURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl('statedataget'),
            'paymentRedirectActionURL' => AdyenPayment\Classes\Utility\Url::getFrontUrl('paymentredirect'),
            'paypalUpdateOrderUrl' => AdyenPayment\Classes\Utility\Url::getFrontUrl('paypalupdateorder'),
            'version' => _PS_VERSION_,
        ]);

        return $this->display(__FILE__, 'views/templates/front/express_checkout.tpl');
    }

    /**
     * Checks whether the current storefront page needs the Adyen Web SDK.
     *
     * @return bool
     */
    private function shouldLoadWebSdk(): bool
    {
        $controller = $this->context->controller ?? null;
        if (!$controller instanceof FrontController) {
            return false;
        }

        return in_array($controller->php_self ?? '', ['product', 'cart', 'order-confirmation', 'order'], true)
            || in_array(
                $controller->page_name ?? '',
                ['module-adyenofficial-payment', 'module-adyenofficial-clicktopay'],
                true
            );
    }

    /**
     * @return bool
     *
     * @throws Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException
     * @throws PrestaShopDatabaseException
     * @throws Exception
     */
    private function verifyIfExpressCheckoutShouldBeDisplayed(): bool
    {
        AdyenPayment\Classes\Bootstrap::init();
        $storeService = Adyen\Core\Infrastructure\ServiceRegister::getService(
            Adyen\Core\BusinessLogic\Domain\Integration\Store\StoreService::class
        );

        if (!$storeService->checkStoreConnection($this->context->shop->id)) {
            return false;
        }

        if (!$this->verifyIfCarrierNotRestricted()
            || !$this->verifyIfCurrencyNotRestricted()
            || !$this->verifyIfCountryNotRestricted()
            || !$this->verifyIfUserHasAddress()) {
            return false;
        }

        return Adyen\Core\BusinessLogic\CheckoutAPI\CheckoutAPI::get()
            ->checkoutConfig((string) $this->context->shop->id)
            ->hasEnabledExpressCheckoutPaymentMethods(!Context::getContext()->customer->id)->isEnabled();
    }

    /**
     * @return bool
     */
    private function verifyIfCurrencyNotRestricted(): bool
    {
        $activeCurrencies = $this->getCurrency();
        $currencyCodes = array_column($activeCurrencies, 'iso_code');
        $currentCurrency = $this->context->currency->iso_code;

        return in_array($currentCurrency, $currencyCodes, true);
    }

    /**
     * @return bool
     *
     * @throws PrestaShopDatabaseException
     */
    private function verifyIfCountryNotRestricted(): bool
    {
        $activeCountries = $this->getModuleCountries((int) $this->id, (int) $this->context->shop->id);
        $countryCodes = array_column($activeCountries, 'iso_code');
        $currentCountry = $this->context->country->iso_code;

        return in_array($currentCountry, $countryCodes, true);
    }

    /**
     * @return bool
     *
     * @throws PrestaShopDatabaseException
     */
    private function verifyIfUserHasAddress(): bool
    {
        $customer = $this->context->customer;

        if (!$customer->id) {
            return true;
        }

        return !(!$customer->isGuest() && empty($customer->getAddresses($this->context->language->id)));
    }

    /**
     * Returns module not restricted countries
     *
     * @param int $moduleId
     * @param int $shopId
     *
     * @return array|bool|mysqli_result|PDOStatement|resource|null
     *
     * @throws PrestaShopDatabaseException
     */
    private function getModuleCountries(int $moduleId, int $shopId)
    {
        $sql = 'SELECT c.*
				FROM `' . _DB_PREFIX_ . 'module_country` mc
				LEFT JOIN `' . _DB_PREFIX_ . 'country` c ON c.`id_country` = mc.`id_country`
				WHERE mc.`id_module` = ' . (int) $moduleId . '
					AND c.`active` = 1
					AND mc.id_shop = ' . (int) $shopId . '
				ORDER BY c.`iso_code` ASC';

        return Db::getInstance()->executeS($sql);
    }

    /**
     * @return bool
     *
     * @throws PrestaShopDatabaseException
     */
    private function verifyIfCarrierNotRestricted(): bool
    {
        $activeCarriers = $this->getModuleCarriers((int) $this->id, (int) $this->context->shop->id);

        if (count($activeCarriers) > 0) {
            return true;
        }

        $productId = Tools::getValue('id_product');
        if ($this->context->controller->php_self === 'product' && $productId) {
            return (new Product($productId))->is_virtual;
        }

        return $this->context->controller->php_self === 'cart' && $this->context->cart->isVirtualCart();
    }

    /**
     * Returns module not restricted carriers
     *
     * @param int $moduleId
     * @param int $shopId
     *
     * @return array|bool|mysqli_result|PDOStatement|resource|null
     *
     * @throws PrestaShopDatabaseException
     */
    private function getModuleCarriers(int $moduleId, int $shopId)
    {
        $sql = 'SELECT c.*
				FROM `' . _DB_PREFIX_ . 'module_carrier` mc
				LEFT JOIN `' . _DB_PREFIX_ . 'carrier` c ON c.`id_reference` = mc.`id_reference`
				WHERE mc.`id_module` = ' . (int) $moduleId . '
					AND c.`active` = 1
					AND mc.id_shop = ' . (int) $shopId . '
				ORDER BY c.`name` ASC';

        return Db::getInstance()->executeS($sql);
    }
}
