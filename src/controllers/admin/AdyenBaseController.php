<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

use Adyen\Core\Infrastructure\ORM\Exceptions\RepositoryClassException;
use AdyenPayment\Classes\Bootstrap;
use AdyenPayment\Classes\Utility\AdyenPrestaShopUtility;

require_once rtrim(_PS_MODULE_DIR_, '/') . '/adyenofficial/vendor/autoload.php';

/**
 * Class AdyenBaseController
 */
class AdyenBaseController extends ModuleAdminController
{
    /**
     * @throws PrestaShopException
     * @throws RepositoryClassException
     */
    public function __construct()
    {
        parent::__construct();

        Bootstrap::init();

        $this->bootstrap = true;
    }

    /**
     * PrestaShop's own check only validates the admin token and runs displayAjax* actions even without view access,
     * so every Adyen action is additionally authorized here, before any action runs.
     *
     * @return bool
     */
    public function checkAccess()
    {
        if (!parent::checkAccess()) {
            return false;
        }

        $this->authorizeRequest();

        return true;
    }

    /**
     * Authorizes a request of the module configuration page: the employee must be allowed to configure the module
     * and to manage the shop named by the storeId parameter. Controllers of other pages override this.
     *
     * @return void
     */
    protected function authorizeRequest(): void
    {
        if (!Module::getPermissionStatic((int) $this->module->id, 'configure', $this->context->employee)) {
            AdyenPrestaShopUtility::die403(['message' => 'Access denied.']);
        }

        if (Tools::getIsset('storeId')) {
            $this->authorizeStore((string) Tools::getValue('storeId'));
        }
    }

    /**
     * Authorizes a request of the back office order page: the employee must be allowed to edit orders and to manage
     * the shop of the order named by the orderId parameter.
     *
     * @return void
     */
    protected function authorizeOrderEdit(): void
    {
        $access = Profile::getProfileAccess(
            (int) $this->context->employee->id_profile,
            (int) Tab::getIdFromClassName('AdminOrders')
        );
        $order = new Order((int) Tools::getValue('orderId'));

        if (empty($access['edit'])
            || !Validate::isLoadedObject($order)
            || !$this->context->employee->hasAuthOnShop((int) $order->id_shop)
        ) {
            AdyenPrestaShopUtility::die403(['message' => 'Access denied.']);
        }
    }

    /**
     * @param string $storeId
     *
     * @return void
     */
    private function authorizeStore(string $storeId): void
    {
        if (!ctype_digit($storeId)
            || !Shop::getShop((int) $storeId)
            || !$this->context->employee->hasAuthOnShop((int) $storeId)
        ) {
            AdyenPrestaShopUtility::die403(['message' => 'Access denied.']);
        }
    }
}
