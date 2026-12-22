<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
// SPA + API (?action=...). Rute dashboard dirender SPA yang sama (routing di sisi klien).
$routes->match(['GET', 'POST'], '/', 'AppController::index');
$routes->match(['GET', 'POST'], 'dashboard', 'AppController::index');
$routes->match(['GET', 'POST'], 'dashboard/(:segment)', 'AppController::index');
// Halaman masuk & daftar: /auth dan /auth/daftar. URL lama /masuk & /daftar dialihkan permanen (fragmen #verify/#reset ikut).
$routes->match(['GET', 'POST'], 'auth', 'AppController::index');
$routes->match(['GET', 'POST'], 'auth/daftar', 'AppController::index');
$routes->addRedirect('masuk', 'auth', 301);
$routes->addRedirect('daftar', 'auth/daftar', 301);
$routes->get('manifest.webmanifest', 'AppController::manifest');
$routes->get('s/(:segment)', 'Share::view/$1');
$routes->get('(syarat|privasi|refund)', 'Pages::legal/$1');
$routes->get('status', 'Pages::status');
$routes->get('docs/api', 'Pages::apiGuide');
$routes->get('panduan-api', static fn () => redirect()->to('/docs/api', 301));
$routes->get('auth/google', 'GoogleLogin::start');
$routes->get('auth/google/callback', 'GoogleLogin::callback');
$routes->post('webhooks/payment/(:segment)', 'Webhook::payment/$1');
$routes->get('metrics', 'MetricsController::index');
// Layanan API AI OpenAI-compatible (autentikasi Bearer API key, tanpa sesi/CSRF).
$routes->get('v1/models', 'V1::models');
$routes->get('v1/models/(:any)', 'V1::model/$1');
$routes->post('v1/chat/completions', 'V1::chatCompletions');
$routes->post('v1/completions', 'V1::completions');
$routes->post('v1/responses', 'V1::responses');
$routes->post('v1/embeddings', 'V1::embeddings');
$routes->post('v1/images/generations', 'V1::imagesGenerations');
$routes->options('v1/(:any)', 'V1::options');
$routes->match(['GET', 'POST'], 'v1/(:any)', 'V1::notFound');
$routes->post('webhooks/midtrans', 'Webhook::midtrans');
// Finish Notify DANA (QRIS otomatis), diverifikasi dengan kunci publik DANA.
$routes->post('v1.0/debit/notify', 'DanaNotify::index');
$routes->get('preview/doc/(:num)', 'Preview::doc/$1');
