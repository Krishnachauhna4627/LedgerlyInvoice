<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * PayU (India) Hosted Checkout, for buying plans. From .env:
 * PAYU_KEY and PAYU_SALT (PayU dashboard → Payment Gateway → Key & Salt), PAYU_MODE = test | live.
 * Without a key and salt online payment is off: the plans page shows "coming soon".
 */
class Payu extends BaseConfig
{
    public string $key  = '';
    public string $salt = '';
    public bool $live   = false;

    public function __construct()
    {
        parent::__construct();

        $this->key  = trim((string) env('PAYU_KEY', ''));
        $this->salt = trim((string) env('PAYU_SALT', ''));
        $this->live = strtolower(trim((string) env('PAYU_MODE', 'test'))) === 'live';
    }

    public function enabled(): bool
    {
        return $this->key !== '' && $this->salt !== '';
    }

    /**
     * Where the browser posts the payment form.
     */
    public function paymentUrl(): string
    {
        return $this->live ? 'https://secure.payu.in/_payment' : 'https://test.payu.in/_payment';
    }
}
