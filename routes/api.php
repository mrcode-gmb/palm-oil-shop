<?php

use App\Http\Controllers\Api\AssignmentController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CreditorController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\PurchaseController;
use App\Http\Controllers\Api\RebateController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SalesController;
use App\Http\Controllers\Api\StaffController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

Route::prefix('v1')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login']);

    Route::middleware(['auth:sanctum', 'mobile.access'])->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/dashboard', [DashboardController::class, 'index']);

        // Inventory & Products
        Route::get('/inventory', [InventoryController::class, 'index']);
        Route::get('/inventory/{id}', [InventoryController::class, 'show'])->whereNumber('id');
        Route::post('/inventory/products', [InventoryController::class, 'storeProduct']);
        Route::put('/inventory/products/{product}', [InventoryController::class, 'updateProduct']);
        Route::delete('/inventory/products/{product}', [InventoryController::class, 'deleteProduct']);
        Route::post('/inventory/{purchase}/adjust-stock', [InventoryController::class, 'adjustStock']);
        Route::delete('/inventory/adjustments/{adjustment}', [InventoryController::class, 'deleteAdjustment']);

        // Rebates
        Route::get('/rebates', [RebateController::class, 'index']);
        Route::post('/rebates', [RebateController::class, 'store']);
        Route::delete('/rebates/{rebate}', [RebateController::class, 'destroy']);

        // Purchases & Restock
        Route::get('/purchases', [PurchaseController::class, 'index']);
        Route::post('/purchases', [PurchaseController::class, 'store']);
        Route::get('/purchases/{purchase}', [PurchaseController::class, 'show']);
        Route::post('/purchases/{purchase}/restock', [PurchaseController::class, 'restock']);
        Route::put('/purchases/{purchase}', [PurchaseController::class, 'update']);
        Route::delete('/purchases/{purchase}', [PurchaseController::class, 'destroy']);

        // Product Assignments & Return Collection (disabled: sales recorded directly from purchases)
        // Route::get('/assignments', [AssignmentController::class, 'index']);
        // Route::get('/assignments/form-data', [AssignmentController::class, 'formData']);
        // Route::post('/assignments', [AssignmentController::class, 'store']);
        // Route::get('/assignments/{assignment}', [AssignmentController::class, 'show']);
        // Route::post('/assignments/{assignment}/collect-return', [AssignmentController::class, 'collectReturn']);

        // Sales & POS
        Route::get('/sales', [SalesController::class, 'index']);
        Route::get('/sales/form-data', [SalesController::class, 'formData']);
        Route::post('/sales', [SalesController::class, 'store']);
        Route::get('/sales/{sale}', [SalesController::class, 'show']);
        Route::put('/sales/{sale}', [SalesController::class, 'update']);
        Route::delete('/sales/{sale}', [SalesController::class, 'destroy']);

        // Creditors (Admin & Salesperson)
        Route::get('/creditors', [CreditorController::class, 'index']);
        Route::post('/creditors', [CreditorController::class, 'store']);
        Route::get('/creditors/{creditor}', [CreditorController::class, 'show']);
        Route::post('/creditors/{creditor}/payments', [CreditorController::class, 'recordPayment']);

        // Expenses (Admin)
        Route::get('/expenses', [ExpenseController::class, 'index']);
        Route::post('/expenses', [ExpenseController::class, 'store']);
        Route::put('/expenses/{expense}', [ExpenseController::class, 'update']);
        Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy']);

        // Staff Management (Admin)
        Route::get('/staff', [StaffController::class, 'index']);
        Route::post('/staff', [StaffController::class, 'store']);
        Route::put('/staff/{user}', [StaffController::class, 'update']);
        Route::patch('/staff/{user}/toggle-status', [StaffController::class, 'toggleStatus']);

        // Reports (Admin)
        Route::get('/reports/overview', [ReportController::class, 'overview']);
        Route::get('/reports/sales', [ReportController::class, 'sales']);
        Route::get('/reports/profit', [ReportController::class, 'profit']);
        Route::get('/reports/inventory', [ReportController::class, 'inventory']);

        // Profile (All Mobile Users)
        Route::put('/profile', [ProfileController::class, 'update']);
        Route::put('/profile/password', [ProfileController::class, 'updatePassword']);
    });
});
