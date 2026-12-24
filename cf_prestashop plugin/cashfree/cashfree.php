<?php
use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

if (!defined('_PS_VERSION_'))
    exit;


class Cashfree extends PaymentModule
{
    const API_VERSION_20230801 = '2023-08-01';
    const CASHFREE_V3_JS_URL = "https://sdk.cashfree.com/js/v3/cashfree.js";
    public function __construct()
    {
        $this->name = 'cashfree';
        $this->tab = 'payments_gateways';
        $this->version = '2.2.1';
        $this->author = 'Cashfree';
        $this->need_instance = 1;
        $this->bootstrap = true;       
		
		
        $this->ps_versions_compliancy = array(
            'min' => '1.7',
            'max' => _PS_VERSION_
        );


        parent::__construct();
		
		$this->meta_title = $this->l('Cashfree');
		$this->displayName = $this->l('Cashfree');		        
        $this->description = $this->l('Cashfree');	

    }

    public function install()
    {
		$this->addOrderState('Payment Failed');
        if (!parent::install() || !$this->registerHook('paymentOptions') || !$this->registerHook('adminOrder') || !$this->registerHook('hookPaymentReturn') || !$this->registerHook('orderConfirmation')           
        ) {
            return false;
        }
        return true;

    }
	
	public function addOrderState($name)
    {
        $state_exist = false;
        $states = OrderState::getOrderStates((int)$this->context->language->id);
 

        foreach ($states as $state) {
            if (in_array($name, $state)) {
                $state_exist = true;
                break;
            }
        }
 

        if (!$state_exist) {

			$order_state = new OrderState();
			$order_state->id_order_state = 21;
            $order_state->color = '#d30016';
            $order_state->send_email = false;
            $order_state->module_name = 'cashfree';
            $order_state->template = '';
            $order_state->name = array();
            $languages = Language::getLanguages(false);
            foreach ($languages as $language)
                $order_state->name[ $language['id_lang'] ] = $name;
 

            $order_state->add();
        }
 
        return true;
    }
	
    public function hookPaymentOptions($params)
    {
        return $this->cashfreePaymentOptions($params);
    }
	
    public function hookPaymentReturn($params)
    {		
		
        $this->cashfreePaymentReturnNew($params);
        return $this->display(dirname(__FILE__), '/tpl/order-confirmation.tpl');
    }	
	
		
    public static function setOrderStatus($oid, $status)
    {
        $order_history = new OrderHistory();
        $order_history->id_order = (int)$oid;
        $order_history->changeIdOrderState((int)$status, (int)$oid, true);
        $order_history->addWithemail(true);        
    }
	

	public function hookOrderConfirmation($params)
    {
		
		
		if ($params['order']->module != $this->name)
			return false;
		
		$errmsg = '';
		if (isset($_GET['errmsg'])) $errmsg = base64_decode($_GET['errmsg']);		
		
		if ($params['order'] && Validate::isLoadedObject($params['order']) && isset($params['order']->valid))
		{
			
		$pending = (int)$params['order']->getCurrentState() === (int)Configuration::get('CASHFREE_PENDING_OSID');
		$this->smarty->assign('cashfree_order', array('id' => $params['order']->id, 'valid' => $params['order']->valid, 'errmsg'=>$errmsg, 'pending' => $pending));

			return $this->display(__FILE__, '/tpl/order-confirmation.tpl');
		}
    }

    public function returnSuccess($params, $response_url){
        $orderId = isset($params['order_id']) && is_string($params['order_id']) ? $params['order_id'] : '';
        $cart = $this->loadCart($orderId);
        if (!$cart) {
            $this->rejectPayment('unknown order_id');
        }


        $visitor = $this->context->customer;
        $isOwner = (int)$visitor->id > 0 && (int)$visitor->id === (int)$cart->id_customer;

        $result = $this->processPayment($orderId, $cart, $isOwner);
        Logger::addLog('Cashfree return for cart#'.(int)$cart->id.': '.$result['status'].' Url: '.$response_url, 1);

        if ($result['status'] === 'paid' || $result['status'] === 'pending') {
            if (!$isOwner) {
                $this->redirectToCheckout('Your payment was received. Sign in or check your email for your order.');
            }
            $customer = new Customer($cart->id_customer);
            return 'index.php?' . http_build_query([
                'controller'    => 'order-confirmation',
                'id_cart'       => (int)$cart->id,
                'id_module'     => (int)$this->id,
                'id_order'      => (int)$result['id_order'],
                'key'           => $customer->secure_key,
            ], '', '&');
        }

        if ($result['status'] !== 'unpaid') {
            $this->rejectPayment('cart #'.(int)$cart->id.' '.$result['status']);
        }


        if ($result['created']) {
            $duplicate = $cart->duplicate();
            $this->context->cart = $duplicate['cart'];
            $this->context->cookie->id_cart = (int)$this->context->cart->id;
        }

        $messages = array(
            'CANCELLED' => 'Payment has been cancelled',
            'FAILED'    => 'Payment failed',
            'FLAGGED'   => 'Payment is under flagged',
        );
        $this->redirectToCheckout(isset($messages[$result['payment_status']]) ? $messages[$result['payment_status']] : 'Payment was not completed.');
    }

    public function handleWebhook($body, $timestamp, $signature)
    {
        $secret = (string)Configuration::get('CASHFREE_SKEY');
        $expected = base64_encode(hash_hmac('sha256', $timestamp.$body, $secret, true));
        if ($secret === '' || $timestamp === '' || !hash_equals($expected, $signature)) {
            Logger::addLog('Cashfree webhook rejected: bad signature', 3);
            return 401;
        }

        $data = json_decode($body);
        $orderId = isset($data->data->order->order_id) && is_string($data->data->order->order_id) ? $data->data->order->order_id : '';
        $cart = $this->loadCart($orderId);
        if (!$cart) {
            return 200;
        }

        $result = $this->processPayment($orderId, $cart, false);
        Logger::addLog('Cashfree webhook for cart#'.(int)$cart->id.': '.$result['status'], 1);


        return $result['status'] === 'error' ? 500 : 200;
    }

    protected function loadCart($orderId)
    {
        if (!preg_match('/^(\d+)_\d+$/D', $orderId, $matches)) {
            return null;
        }
        $cart = new Cart((int)$matches[1]);
        return Validate::isLoadedObject($cart) && $cart->id_customer ? $cart : null;
    }

    protected function processPayment($orderId, $cart, $recordUnpaid)
    {
        $lock = 'cashfree_cart_'.(int)$cart->id;
        if (!Db::getInstance()->getValue("SELECT GET_LOCK('".$lock."', 30)", false)) {
            return $this->result('error');
        }
        try {
            return $this->syncOrder($orderId, $cart, $recordUnpaid);
        } finally {
            Db::getInstance()->getValue("SELECT RELEASE_LOCK('".$lock."')", false);
        }
    }

    private function result($status, $idOrder = 0, $paymentStatus = '', $created = false)
    {
        return array('status' => $status, 'id_order' => (int)$idOrder, 'payment_status' => $paymentStatus, 'created' => $created);
    }

    private function syncOrder($orderId, $cart, $recordUnpaid)
    {
        $idOrder = (int)Db::getInstance()->getValue('SELECT `id_order` FROM `'._DB_PREFIX_.'orders` WHERE `id_cart` = '.(int)$cart->id, false);
        $order = $idOrder ? new Order($idOrder) : null;
        if ($order && $order->module !== $this->name) {
            return $this->result('was already ordered with another payment method');
        }
        $paidState = (int)(Configuration::get('CASHFREE_OSID') ?: Configuration::get('PS_OS_PAYMENT'));
        if ($order && $this->hasBeenIn($idOrder, $paidState)) {
            return $this->result('paid', $idOrder);
        }

        $payments = $this->cashfreeGet('/pg/orders/'.$orderId.'/payments');
        if (!is_array($payments)) {
            return $this->result('error');
        }

        $payment = null;
        foreach (array('SUCCESS', 'PENDING') as $wanted) {
            foreach ($payments as $attempt) {
                if (!$payment && isset($attempt->payment_status) && $attempt->payment_status === $wanted) {
                    $payment = $attempt;
                }
            }
        }
        if (!$payment && isset($payments[0])) {
            $payment = $payments[0];
        }
        $status = isset($payment->payment_status) ? $payment->payment_status : '';
        $transactionId = isset($payment->cf_payment_id) ? (string)$payment->cf_payment_id : '';
        $this->prepareContext($cart);

        if ($status === 'SUCCESS' || $status === 'PENDING') {
            $cfOrder = $this->cashfreeGet('/pg/orders/'.$orderId);
            if (!is_object($cfOrder) || !isset($cfOrder->order_status, $cfOrder->order_amount, $cfOrder->order_currency)) {
                return $this->result('error');
            }

            $total = $order ? $order->total_paid : $cart->getOrderTotal(true, Cart::BOTH);
            $currency = new Currency($order ? $order->id_currency : $cart->id_currency);
            if ($cfOrder->order_currency !== $currency->iso_code
                || number_format((float)$cfOrder->order_amount, 2, '.', '') !== number_format(round((float)$total, 2), 2, '.', '')
            ) {
                Logger::addLog('Cashfree order '.$orderId.' does not match cart #'.(int)$cart->id.'. Cashfree reference id: '.$transactionId, 3);
                return $this->result('does not match the amount paid');
            }
        }

        if ($status === 'SUCCESS') {
            if ($cfOrder->order_status !== 'PAID') {
                return $this->result('error');
            }
            if (!$order) {
                return $this->result('paid', $this->createOrder($cart, $paidState, $transactionId), $status, true);
            }

            $awaitingPayment = array(
                (int)Configuration::get('CASHFREE_PENDING_OSID'),
                (int)Configuration::get('PS_OS_CANCELED'),
                (int)Configuration::get('PS_OS_ERROR'),
                $this->failedState(),
            );
            if (!in_array((int)$order->getCurrentState(), $awaitingPayment, true)) {
                return $this->result('paid', $idOrder, $status);
            }
            $this->changeState($order, $paidState);
            Db::getInstance()->update('order_payment', array('transaction_id' => pSQL($transactionId)),
                "`order_reference` = '".pSQL($order->reference)."' AND (`transaction_id` IS NULL OR `transaction_id` = '')");
            return $this->result('paid', $idOrder, $status);
        }

        if ($status === 'PENDING') {
            if ($order) {
                return $this->result('pending', $idOrder, $status);
            }
            return $this->result('pending', $this->createOrder($cart, $this->pendingState(), $transactionId), $status, true);
        }

        $isFailed = $status === 'FAILED';
        $unpaidState = $isFailed ? $this->failedState() : (int)Configuration::get('PS_OS_CANCELED');
        if ($order) {
            if ($status !== '' && (int)$order->getCurrentState() === (int)Configuration::get('CASHFREE_PENDING_OSID')) {
                $this->changeState($order, $unpaidState);
            }
            return $this->result('unpaid', $idOrder, $status);
        }
        if (!$recordUnpaid) {
            return $this->result('unpaid and not recorded', 0, $status);
        }
        return $this->result('unpaid', $this->createOrder($cart, $unpaidState, $transactionId), $status, true);
    }

    private function prepareContext($cart)
    {
        $this->context->cart = $cart;
        $this->context->customer = new Customer($cart->id_customer);
        $this->context->currency = new Currency($cart->id_currency);
        $this->context->language = new Language($cart->id_lang);
    }

    private function createOrder($cart, $state, $transactionId)
    {
        $this->validateOrder(
            (int)$cart->id,
            (int)$state,
            $cart->getOrderTotal(true, Cart::BOTH),
            $this->displayName,
            null,
            array('transaction_id' => $transactionId),
            (int)$cart->id_currency,
            false,
            $this->context->customer->secure_key
        );
        return (int)$this->currentOrder;
    }

    private function changeState($order, $state)
    {
        if ((int)$order->getCurrentState() === (int)$state) {
            return;
        }
        $history = new OrderHistory();
        $history->id_order = (int)$order->id;
        $history->changeIdOrderState((int)$state, $order);
        $history->addWithemail(true);
    }

    private function hasBeenIn($idOrder, $state)
    {
        return (bool)Db::getInstance()->getValue('SELECT COUNT(*) FROM `'._DB_PREFIX_.'order_history`
            WHERE `id_order` = '.(int)$idOrder.' AND `id_order_state` = '.(int)$state, false);
    }

    private function failedState()
    {
        foreach (OrderState::getOrderStates((int)$this->context->language->id) as $state) {
            if (in_array('Payment Failed', $state)) {
                return (int)$state['id_order_state'];
            }
        }
        return (int)Configuration::get('PS_OS_ERROR');
    }

    private function pendingState()
    {
        $id = (int)Configuration::get('CASHFREE_PENDING_OSID');
        if ($id && Validate::isLoadedObject(new OrderState($id))) {
            return $id;
        }
        $state = new OrderState();
        $state->color = '#ff9800';
        $state->module_name = $this->name;
        $state->send_email = false;
        $state->logable = false;
        $state->invoice = false;
        $state->paid = false;
        $state->name = array();
        foreach (Language::getLanguages(false) as $language) {
            $state->name[$language['id_lang']] = 'Awaiting Cashfree payment';
        }
        $state->add();
        Configuration::updateValue('CASHFREE_PENDING_OSID', (int)$state->id);
        return (int)$state->id;
    }

    protected function redirectToCheckout($message)
    {
        Tools::redirectLink($this->context->link->getPageLink('order', null, null, array('error_msg' => $message)));
        exit;
    }

    protected function rejectPayment($reason)
    {
        Logger::addLog('Cashfree payment rejected: '.$reason, 3);
        $this->redirectToCheckout('We could not verify your payment. If money was debited, please contact the seller.');
    }

    protected function cashfreeGet($path)
    {
        $apiEndpoint = (Configuration::get('CASHFREE_MODE') == 'N') ? 'https://api.cashfree.com' : 'https://sandbox.cashfree.com';
        $header = array(
            'Content-Type: application/json',
            'x-client-id:'.Configuration::get('CASHFREE_APP_ID'),
            'x-client-secret:'.Configuration::get('CASHFREE_SKEY'),
            'x-api-version:'.$this::API_VERSION_20230801
        );

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $apiEndpoint.$path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        $curl_result = curl_exec($ch);
        curl_close($ch);

        return json_decode($curl_result);
    }

    public function uninstall()
    {
        parent::uninstall();

        Db::getInstance()->Execute('DELETE FROM `'._DB_PREFIX_.'module_country` WHERE `id_module` = '.(int)$this->id);

        return (true);
    }

	
    public function getContent()
    {
        if (Tools::isSubmit('submit' . $this->name)) {
			
			$cashfree_name = Tools::getValue('cashfree_name');
			$saveOpt = false;
			$err_msg = '';
			if (empty(Tools::getValue('cashfree_app_id'))) $err_msg = 'App ID must have value';
			if (empty(Tools::getValue('cashfree_secret_key'))) $err_msg = 'Secret Key must have value';			
		
			
			if (empty($err_msg)) $saveOpt = true;
			
        	if ($saveOpt) {
				Configuration::updateValue('CASHFREE_APP_ID', pSQL(Tools::getValue('cashfree_app_id')));
				Configuration::updateValue('CASHFREE_SKEY', pSQL(Tools::getValue('cashfree_secret_key')));			
				Configuration::updateValue('CASHFREE_OSID', pSQL(Tools::getValue('cashfree_order_status')));
				Configuration::updateValue('CASHFREE_MODE', pSQL(Tools::getValue('cashfree_mode')));			
																		
				$html = '<div class="alert alert-success">'.$this->l('Configuration updated successfully').'</div>';			
			}
			else {
				$html = '<div class="alert alert-danger">'.$this->l($err_msg).'</div>';	
			}
        }

		$states = 	OrderState::getOrderStates((int) Configuration::get('PS_LANG_DEFAULT'));
		foreach ($states as $state)		
		{
			$OrderStates[$state['id_order_state']] = $state['name'];
		}
		$orderstatusid = Configuration::get('CASHFREE_OSID');			
		if (empty($orderstatusid)) 	$orderstatusid = '2';
		
        $data    = array(
            'base_url'    => _PS_BASE_URL_ . __PS_BASE_URI__,
            'module_name' => $this->name,            
			'cashfree_form' => isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '',				
			'cashfree_app_id' => Configuration::get('CASHFREE_APP_ID'),				
			'cashfree_secret_key' => Configuration::get('CASHFREE_SKEY'),		        
            'cashfree_mode' => Configuration::get('CASHFREE_MODE'),			
            'cashfree_order_status' => $orderstatusid,			
			'cashfree_confirmation' => isset($html) ? $html : '',			
            'orderstates' => $OrderStates,
        );

        $this->context->smarty->assign($data);	
        $output = $this->display(__FILE__, 'tpl/admin.tpl');

        return $output;
    }

	


    public function cashfreePaymentOptions($params)
    {

        if (!$this->active) {
            return;
        }
        if (!$this->checkCurrency($params['cart'])) {
            return;
        }
        $payment_options = [
            $this->cashfreeExternalPaymentOption(),
        ];
        return $payment_options;
    }

    public function checkCurrency($cart)
    {
        $currency_order = new Currency($cart->id_currency);
        $currencies_module = $this->getCurrency($cart->id_currency);

        if (is_array($currencies_module)) {
            foreach ($currencies_module as $currency_module) {
                if ($currency_order->id == $currency_module['id_currency']) {
                    return true;
                }
            }
        }
        return false;
    }

    public function cashfreeExternalPaymentOption()
    {
		$url = $this->context->link->getModuleLink('cashfree', 'payment');
		
        $newOption = new PaymentOption();
        $newOption->setCallToActionText($this->l('Pay with Cashfree'))
			->setAction($url)
            ->setAdditionalInformation($this->context->smarty->fetch('module:cashfree/tpl/payment_infos.tpl'));

        return $newOption;
    }

    public function cashfreePaymentReturnNew($params)
    {

        if ($this->active == false) {
            return;
        }
        $order = $params['order'];
        if ($order->getCurrentOrderState()->id != Configuration::get('PS_OS_ERROR')) {
            $this->smarty->assign('status', 'ok');
        }	
		
        $this->smarty->assign(array(
            'id_order' => $order->id,
            'reference' => $order->reference,					
            'params' => $params,
            'total_to_pay' => Tools::displayPrice($order->total_paid, null, false),
            'shop_name' => $this->context->shop->name,
        ));
        return $this->fetch('module:' . $this->name . '/tpl/order-confirmation.tpl');
    }
	
	public function getUrl()
    {        				
		$cart = $this->context->cart;
		$customer = new Customer($cart->id_customer);
		
		$order_id = $cart->id;
				
		$customerAddress = new Address($cart->id_address_invoice);
		$total = ($cart->getOrderTotal());
		$currency = $this->context->currency;
		
		$returnURL = $this->context->link->getModuleLink('cashfree', 'validation');
        $returnURL = $returnURL.'?order_id={order_id}';
		$notifyURL  = $this->context->link->getModuleLink('cashfree', 'notify');

        $apiEndpoint = "https://sandbox.cashfree.com";
        $environment = "sandbox";
        if(Configuration::get('CASHFREE_MODE') == 'N') {
            $apiEndpoint = "https://api.cashfree.com";
            $environment = "production";
        }

		$opUrl = $apiEndpoint."/pg/orders";

        $cf_request_array = array(
            "order_id" => $order_id.'_'.time(),
            "order_amount" => round($total, 2),
            "order_note" => "Order No: ".$order_id,
            "order_currency" => $currency->iso_code,
            "customer_details" => array(
                "customer_id" => strval($cart->id_customer),
                "customer_email" => $customer->email,
                "customer_phone" => $customerAddress->phone
            ),
            "order_meta" => array(
                "return_url" => $returnURL,
                "notify_url" => $notifyURL
            )

        );

		$timeout = 30;
        $header = array(
            'Content-Type: application/json',
            'x-client-id:'.Configuration::get('CASHFREE_APP_ID'),
            'x-client-secret:'.Configuration::get('CASHFREE_SKEY'),
            'x-api-version:'.$this::API_VERSION_20230801
        );

        $cf_request = json_encode($cf_request_array);


        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL,$opUrl);
        curl_setopt($ch,CURLOPT_POSTFIELDS, $cf_request);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        $curl_result=curl_exec ($ch);
        curl_close ($ch);

        $cfOrder = json_decode($curl_result);

        if (null !== $cfOrder && !empty($cfOrder->{"payment_session_id"}))
        {
            $paymentSessionId = $cfOrder->{"payment_session_id"};
            $cashfreeV3JsUrl = $this::CASHFREE_V3_JS_URL;
            $html_output = <<<EOT
                    <!DOCTYPE html>
                    <html lang="en">
                    <head>
                        <meta charset="UTF-8">
                        <meta name="viewport" content="width=device-width, initial-scale=1.0">
                        <title>Cashfree Checkout Integration</title>
                       <script src="{$cashfreeV3JsUrl}"></script>
                    </head>
                    <body>
                    </body>
                    <script>
                        const cashfree = Cashfree({
                            mode: "$environment"
                        });
                         window.addEventListener("DOMContentLoaded", function () {
                            cashfree.checkout({
                                paymentSessionId: "$paymentSessionId",
                                redirectTarget: "_self",
                                platformName: "ps"
                            });
                        });
                    </script>
                    </html>
                    EOT;
            echo $html_output;
            exit;
        } else {
            $error = $cfOrder->{"message"};
            Logger::addLog("Order creation failed. Please contact the seller directly for assistance. Error: ". $error, 4);
            $checkout_type = Configuration::get('PS_ORDER_PROCESS_TYPE') ? 'order-opc' : 'order';
            $url = (_PS_VERSION_ >= '1.5' ? 'index.php?controller='.$checkout_type.'&' : $checkout_type.'.php?').'step=3&cgv=1&cashfreeerror='.$error.'#cashfree-anchor';
            Tools::redirect($url);

            exit;
        }

    }
}
