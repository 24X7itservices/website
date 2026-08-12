<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->get('/', 'Home::index');

// Automatically set prefix: empty string in production, 'api/customer' in development
$apiPrefix = (ENVIRONMENT === 'production') ? '' : 'api/customer';

$routes->group($apiPrefix, [
    'namespace' => 'App\Controllers\CustomerPanel',
    'filter'    => 'cors'
], static function ($routes) {

    // --- Public Authentication & Utilities ---
    $routes->post('login', 'Auth::login', ['filter' => 'throttle']);
    $routes->post('encrypt', 'Auth::encode');
    $routes->post('decrypt', 'Auth::decode');

    // --- Data Listings ---
    $routes->get('jobs', 'Api::getJobopening');
    $routes->get('training', 'Api::getTraining');

    // --- Public Form Submissions ---
    $routes->post('contactFormsubmit', 'Api::contactformsubmit', ['filter' => 'throttle']);
    $routes->post('addCustomer', 'Api::addCustomer');
    $routes->post('quotation_request', 'Api::quotationRequestsubmit');
    $routes->post('training-request', 'Api::addtrainingrequest');
    $routes->post('job-request', 'Api::addjobsrequest');

    // --- Protected Routes (JWT Required) ---
    $routes->group('', ['filter' => 'jwt'], static function ($routes) {
        $routes->get('profile', 'Api::getProfile');
    });

});