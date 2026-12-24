<?php

class OrderController extends OrderControllerCore
{
    public function initContent()
    {
        parent::initContent();


        $messages = array(
            'Payment has been cancelled',
            'Payment failed',
            'Payment is under flagged',
            'Payment was not completed.',
            'Your payment was received. Sign in or check your email for your order.',
            'We could not verify your payment. If money was debited, please contact the seller.',
        );
        if (in_array(Tools::getValue('error_msg'), $messages, true)) {
            $this->errors[] = Tools::getValue('error_msg');
        }
    }
}