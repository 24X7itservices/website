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
    $routes->post('getQuotation', 'Api::getQuotationDataByEmployee');
    $routes->post('getBills', 'Api::getCompletedBillsByEmployee');
    $routes->post('getEngineer', 'Api::getClientProjectsWithEngineers');

    $routes->post('createGrievance', 'Api::createGrievance');
    $routes->post('getGrievances', 'Api::getGrievances');
    $routes->post('getGrievanceDetails', 'Api::getGrievanceDetails');
    $routes->post('replyGrievance', 'Api::replyGrievance');

    $routes->post('createServiceRequest', 'Api::createServiceRequest');
    $routes->post('getServiceRequests', 'Api::getServiceRequests');
    $routes->post('getServiceRequestDetails', 'Api::getServiceRequestDetails');
    $routes->post('addServiceRequestNote', 'Api::addServiceRequestNote');
    $routes->post('getNotifications', 'Api::getNotifications');
    $routes->get('streamNotifications', 'Api::streamNotifications');
    $routes->post('markNotificationAsRead', 'Api::markNotificationAsRead');
    $routes->post('updateProfile', 'Api::updateProfile');
    $routes->post('changePassword', 'Api::changePassword');

    $routes->get('public_projects', 'Api::getProjects');
    $routes->get('all_public_projects', 'Api::getAllProjects');

    // Profile fetch (supporting both getProfile and profile endpoints)
    $routes->post('getProfile', 'Api::getUserProfile');

    // --- Protected Routes (JWT Required) ---
    $routes->group('', ['filter' => 'jwt'], static function ($routes) {
        $routes->match(['GET', 'POST'], 'profile', 'Api::getProfile');
    });

});