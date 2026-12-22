<?php

use CodeIgniter\Router\RouteCollection;

/**
 * @var RouteCollection $routes
 *
 * Same URLs as the Node backend (backend/src/app.js), so the frontend works unchanged.
 */
$routes->group('api', ['namespace' => 'App\Controllers\Api'], static function (RouteCollection $routes) {
    // CORS preflight for every API route (answered by the cors filter, see Config\Filters::$filters).
    $routes->options('(:any)', static function () {});

    $routes->get('health', 'Health::index');

    $routes->group('auth', static function (RouteCollection $routes) {
        $routes->post('signup/code', 'Auth::signupCode');
        $routes->post('signup', 'Auth::signup');
        $routes->post('login', 'Auth::login');
        $routes->post('forgot-password', 'Auth::forgotPassword');
        $routes->post('reset-password', 'Auth::resetPassword');
        $routes->get('me', 'Auth::me', ['filter' => 'auth']);
        $routes->put('me', 'Auth::updateMe', ['filter' => 'auth']);
        $routes->post('me/email-code', 'Auth::emailCode', ['filter' => 'auth']);
        $routes->put('me/password', 'Auth::changePassword', ['filter' => 'auth']);
        $routes->post('logout', 'Auth::logout', ['filter' => 'auth']);
    });

    // The company's plan. No 'subscription' filter: every company can see its plan and choose one.
    $routes->group('subscription', ['filter' => 'auth'], static function (RouteCollection $routes) {
        $routes->get('/', 'Subscription::show');
        $routes->post('free', 'Subscription::startFree');
        $routes->post('checkout', 'Subscription::checkout');
        $routes->post('demo-pay', 'Subscription::demoPay');
    });
    // PayU posts payment results here: no login, the PayU hash is checked instead.
    $routes->post('subscription/payu/callback', 'Subscription::payuCallback');
    $routes->post('subscription/payu/webhook', 'Subscription::payuWebhook');

    $routes->group('company', ['filter' => ['auth', 'subscription']], static function (RouteCollection $routes) {
        $routes->get('/', 'Company::show');
        $routes->put('/', 'Company::update');
        $routes->put('signature', 'Company::saveSignature');
        $routes->delete('signature', 'Company::deleteSignature');
    });

    $routes->group('clients', ['filter' => ['auth', 'subscription']], static function (RouteCollection $routes) {
        $routes->get('/', 'Clients::index');
        $routes->get('(:segment)/ledger', 'Clients::ledger/$1', ['filter' => ['auth', 'subscription:paid']]);
        $routes->get('(:segment)', 'Clients::show/$1');
        $routes->post('/', 'Clients::create');
        $routes->put('(:segment)', 'Clients::update/$1');
        $routes->delete('(:segment)', 'Clients::delete/$1');
    });

    $routes->group('items', ['filter' => ['auth', 'subscription']], static function (RouteCollection $routes) {
        $routes->get('/', 'Items::index');
        $routes->get('(:segment)/ledger', 'Items::ledger/$1', ['filter' => ['auth', 'subscription:paid']]);
        $routes->post('/', 'Items::create');
        $routes->put('(:segment)', 'Items::update/$1');
        $routes->delete('(:segment)', 'Items::delete/$1');
    });

    $routes->group('invoices', ['filter' => ['auth', 'subscription']], static function (RouteCollection $routes) {
        $routes->get('/', 'Invoices::index');
        $routes->get('count', 'Invoices::count');
        $routes->get('next-number', 'Invoices::nextNumber');
        $routes->get('(:segment)', 'Invoices::show/$1');
        $routes->post('/', 'Invoices::create');
        $routes->put('(:segment)', 'Invoices::update/$1');
        $routes->patch('(:segment)/status', 'Invoices::setStatus/$1');
        $routes->delete('(:segment)', 'Invoices::delete/$1');
    });

    $routes->group('receipts', ['filter' => ['auth', 'subscription']], static function (RouteCollection $routes) {
        $routes->get('/', 'Receipts::index');
        $routes->get('next-number', 'Receipts::nextNumber');
        $routes->post('/', 'Receipts::create');
        $routes->put('(:segment)', 'Receipts::update/$1');
        $routes->delete('(:segment)', 'Receipts::delete/$1');
    });

    $routes->group('purchases', ['filter' => ['auth', 'subscription:paid']], static function (RouteCollection $routes) {
        $routes->get('/', 'Purchases::index');
        $routes->get('next-number', 'Purchases::nextNumber');
        $routes->get('vendors', 'Purchases::vendors');
        $routes->get('(:segment)', 'Purchases::show/$1');
        $routes->post('/', 'Purchases::create');
        $routes->put('(:segment)', 'Purchases::update/$1');
        $routes->delete('(:segment)', 'Purchases::delete/$1');
    });

    $routes->group('payments', ['filter' => ['auth', 'subscription:paid']], static function (RouteCollection $routes) {
        $routes->get('/', 'VendorPayments::index');
        $routes->get('next-number', 'VendorPayments::nextNumber');
        $routes->get('vendors', 'VendorPayments::vendors');
        $routes->post('/', 'VendorPayments::create');
        $routes->put('(:segment)', 'VendorPayments::update/$1');
        $routes->delete('(:segment)', 'VendorPayments::delete/$1');
    });

    // Cash deposited into / withdrawn from a bank, and bank-to-bank transfers (shown in the cash & bank books).
    $routes->group('cash-transfers', ['filter' => ['auth', 'subscription']], static function (RouteCollection $routes) {
        $routes->get('/', 'CashTransfers::index');
        $routes->get('next-number', 'CashTransfers::nextNumber');
        $routes->post('/', 'CashTransfers::create');
        $routes->put('(:segment)', 'CashTransfers::update/$1');
        $routes->delete('(:segment)', 'CashTransfers::delete/$1');
    });

    $routes->group('reports', ['filter' => ['auth', 'subscription']], static function (RouteCollection $routes) {
        $routes->get('dashboard', 'Reports::dashboard');
        $routes->get('sales', 'Reports::sales', ['filter' => ['auth', 'subscription:paid']]);
        $routes->get('sales/export', 'Reports::salesExport', ['filter' => ['auth', 'subscription:paid']]);
        $routes->get('purchases', 'Reports::purchases', ['filter' => ['auth', 'subscription:paid']]);
        // The summary (balances only) is on the Ledgers page for every plan; the books themselves list vendor
        // payments, a paid feature like the Payments page.
        $routes->get('cash-bank', 'Reports::cashBank');
        // Expenses & Income lives on the paid Reports page.
        $routes->get('heads', 'Reports::heads', ['filter' => ['auth', 'subscription:paid']]);
        $routes->get('cash-bank/(:segment)', 'Reports::cashBankLedger/$1', ['filter' => ['auth', 'subscription:paid']]);
    });

    $routes->group('admin', ['filter' => ['auth', 'admin']], static function (RouteCollection $routes) {
        $routes->get('users', 'Admin::users');
        $routes->get('users/(:segment)', 'Admin::user/$1');
        $routes->post('users/(:segment)/login-as', 'Admin::loginAs/$1');
        $routes->get('invoices/(:segment)', 'Admin::invoice/$1');
    });
});

/*
 * Angular frontend (built into public/angular/ by build-frontend.sh).
 * Real files (js/css/images) are served directly by the web server; every other
 * non-API URL returns the SPA's index.html so Angular routing works on refresh.
 * Keep this LAST so it never shadows an API route.
 */
$spa = static function () {
    $index = FCPATH . 'angular/index.html';
    if (! is_file($index)) {
        throw \CodeIgniter\Exceptions\PageNotFoundException::forPageNotFound('Frontend not built. Run build-frontend.sh');
    }

    return service('response')
        ->setContentType('text/html')
        ->setHeader('Cache-Control', 'no-cache')
        ->setBody(file_get_contents($index));
};
$routes->get('/', $spa);
$routes->get('^(?!api(/|$)).*', $spa);
