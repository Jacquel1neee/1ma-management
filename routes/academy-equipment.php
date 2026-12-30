<?php

use App\Http\Controllers\AcademyEquipmentCatalogController;
use App\Http\Controllers\AcademyEquipmentManagementController;
use App\Http\Controllers\AcademyEquipmentStoreController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])
    ->prefix('academy/equipment')
    ->name('academy.equipment.')
    ->group(function () {
        $controller = AcademyEquipmentManagementController::class;

        Route::get('/', [$controller, 'index'])
            ->name('index');

        Route::post('/orders/{order}/invoice', [$controller, 'issue'])
            ->whereNumber('order')
            ->middleware('throttle:20,1')
            ->name('invoice');

        Route::post('/orders/{order}/advance', [$controller, 'advance'])
            ->whereNumber('order')
            ->middleware('throttle:30,1')
            ->name('advance');
    });

Route::middleware(['auth'])
    ->prefix('academy/equipment/catalog')
    ->name('academy.equipment.')
    ->group(function () {
        $controller = AcademyEquipmentCatalogController::class;

        Route::get('/', [$controller, 'index'])
            ->name('catalog');

        Route::post('/categories', [$controller, 'category'])
            ->middleware('throttle:20,1')
            ->name('category');

        Route::post('/products', [$controller, 'product'])
            ->middleware('throttle:20,1')
            ->name('product');

        Route::post('/products/{product}/variants', [$controller, 'variant'])
            ->whereNumber('product')
            ->middleware('throttle:40,1')
            ->name('variant');

        Route::post('/variants/{variant}/pricing', [$controller, 'pricing'])
            ->whereNumber('variant')
            ->middleware('throttle:30,1')
            ->name('pricing');

        Route::post('/products/{product}/publish', [$controller, 'publish'])
            ->whereNumber('product')
            ->middleware('throttle:20,1')
            ->name('publish');

        Route::post('/products/{product}/archive', [$controller, 'archive'])
            ->whereNumber('product')
            ->middleware('throttle:20,1')
            ->name('archive');

        Route::post('/products/{product}/image', [$controller, 'upload'])
            ->whereNumber('product')
            ->middleware('throttle:15,1')
            ->name('upload');

        Route::get('/products/{product}/image', [$controller, 'image'])
            ->whereNumber('product')
            ->name('image');
    });

Route::middleware(['auth'])
    ->prefix('academy/equipment/store')
    ->name('academy.equipment.')
    ->group(function () {
        $controller = AcademyEquipmentStoreController::class;

        Route::get('/', [$controller, 'index'])->name('store');

        Route::get('/products/{product}/image', [$controller, 'image'])
            ->whereNumber('product')
            ->name('store.image');

        Route::post('/preview', [$controller, 'preview'])
            ->middleware('throttle:30,1')
            ->name('store.preview');

        Route::post('/checkout', [$controller, 'place'])
            ->middleware('throttle:15,1')
            ->name('store.place');

        Route::post('/orders/{order}/cancel', [$controller, 'cancel'])
            ->whereNumber('order')
            ->middleware('throttle:15,1')
            ->name('store.cancel');
    });

Route::post(
    '/academy/equipment/store/orders/{order}/payment',
    [AcademyEquipmentStoreController::class, 'payment']
)->middleware(['auth', 'throttle:10,1'])
    ->whereNumber('order')
    ->name('academy.equipment.store.payment');
