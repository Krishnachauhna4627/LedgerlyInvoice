<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * PayU (India) Hosted Checkout, for buying plans. From .env:
 * PAYU_KEY and PAYU_SALT (PayU dashboard → Payment Gateway → Key & Salt), PAYU_MODE = test | live.
 * Without a key and salt PayU is off. Then PAYMENT_DEMO decides whether plans can be "bought" in demo mode
 * (a card form that charges nothing, to try subscriptions before PayU is set up). PAYMENT_DEMO defaults to on
 * outside production; set PAYMENT_DEMO=false to show "coming soon" instead. Never turn it on for real customers.
 */
class Payu extends BaseConfig
{
    public string $key  = '';
    public string $salt = '';
    public bool $live   = false;
    public bool $demo   = false;

    public function __construct()
    {
        parent::__construct();

        $this->key  = trim((string) env('PAYU_KEY', ''));
        $this->salt = trim((string) env('PAYU_SALT', ''));
        $this->live = strtolower(trim((string) env('PAYU_MODE', 'test'))) === 'live';

        // Off unless asked for: a deploy that forgets CI_ENVIRONMENT=production must not give plans away.
        $this->demo = in_array(strtolower(trim((string) env('PAYMENT_DEMO', ''))), ['1', 'true', 'yes', 'on'], true);
    }

    public function enabled(): bool
    {
        return $this->key !== '' && $this->salt !== '';
    }

    /**
     * Demo payments: only while PayU is not set up, so a configured gateway always takes over.
     */
    public function demoEnabled(): bool
    {
        return ! $this->enabled() && $this->demo;
    }

    /**
     * Where the browser posts the payment form.
     */
    public function paymentUrl(): string
    {
        return $this->live ? 'https://secure.payu.in/_payment' : 'https://test.payu.in/_payment';
    }
}
