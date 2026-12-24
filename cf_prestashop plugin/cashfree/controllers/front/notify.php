<?php
class CashfreeNotifyModuleFrontController extends ModuleFrontController
{

  public $ssl = true;

    public $isLogged = false;

    public function __construct()
    {
		
        $this->controller_type = 'modulefront';
        
        $this->module = Module::getInstanceByName(Tools::getValue('module'));
        if (! $this->module->active) {
            Tools::redirect('index');
        }
        $this->page_name = 'module-' . $this->module->name . '-' . Dispatcher::getInstance()->getController();
		
        
        parent::__construct();
    }

    public function postProcess()
    {
        $cashfree = new Cashfree();
        $status = $cashfree->handleWebhook(
            (string)file_get_contents('php://input'),
            isset($_SERVER['HTTP_X_WEBHOOK_TIMESTAMP']) ? (string)$_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] : '',
            isset($_SERVER['HTTP_X_WEBHOOK_SIGNATURE']) ? (string)$_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] : ''
        );
        http_response_code($status);
        echo $status === 200 ? 'OK' : 'ERROR';
        exit;
    }

}
