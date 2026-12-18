<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
// SPA + API (?action=...). Rute dashboard dirender SPA yang sama (routing di sisi klien).
$routes->match(['GET', 'POST'], '/', 'AppController::index');
$routes->match(['GET', 'POST'], 'dashboard', 'AppController::index');
$routes->match(['GET', 'POST'], 'dashboard/(:segment)', 'AppController::index');
$routes->match(['GET', 'POST'], 'masuk', 'AppController::index');
$routes->match(['GET', 'POST'], 'daftar', 'AppController::index');
$routes->get('s/(:segment)', 'Share::view/$1');
$routes->get('auth/google', 'GoogleLogin::start');
$routes->get('auth/google/callback', 'GoogleLogin::callback');
$routes->post('webhooks/payment/(:segment)', 'Webhook::payment/$1');
$routes->get('metrics', 'MetricsController::index');
$routes->post('webhooks/midtrans', 'Webhook::midtrans');
$routes->get('preview/doc/(:num)', 'Preview::doc/$1');
