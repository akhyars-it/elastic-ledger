<?php

declare(strict_types=1);

use App\Http\Controllers\AdditionalIncomeController;
use App\Http\Controllers\AllocationRuleController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RecurringExpenseController;
use App\Http\Controllers\SalaryIncomeController;
use App\Http\Controllers\SalarySettingController;
use App\Http\Controllers\ShockAbsorberController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DashboardController::class, 'home'])->name('home');
Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

Route::post('/salary-settings', [SalarySettingController::class, 'update'])->name('salary-settings.update');
Route::post('/salary-incomes', [SalaryIncomeController::class, 'store'])->name('salary-incomes.store');
Route::post('/salary-incomes/auto-allocate', [SalaryIncomeController::class, 'autoAllocate'])->name('salary-incomes.auto-allocate');
Route::delete('/salary-incomes/{salaryIncome}', [SalaryIncomeController::class, 'destroy'])->name('salary-incomes.destroy');
Route::post('/additional-incomes', [AdditionalIncomeController::class, 'store'])->name('additional-incomes.store');
Route::delete('/additional-incomes/{additionalIncome}', [AdditionalIncomeController::class, 'destroy'])->name('additional-incomes.destroy');
Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');
Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy'])->name('expenses.destroy');
Route::post('/shock-absorber/resolve', [ShockAbsorberController::class, 'store'])->name('shock-absorber.resolve');
Route::delete('/shock-absorber/{shockAbsorberLog}', [ShockAbsorberController::class, 'destroy'])->name('shock-absorber.destroy');
Route::post('/allocation-rules/activate', [AllocationRuleController::class, 'activate'])->name('allocation-rules.activate');
Route::post('/recurring-expenses', [RecurringExpenseController::class, 'store'])->name('recurring-expenses.store');
Route::patch('/recurring-expenses/{recurringExpense}', [RecurringExpenseController::class, 'update'])->name('recurring-expenses.update');
Route::patch('/recurring-expenses/{recurringExpense}/toggle', [RecurringExpenseController::class, 'toggle'])->name('recurring-expenses.toggle');
Route::delete('/recurring-expenses/{recurringExpense}', [RecurringExpenseController::class, 'destroy'])->name('recurring-expenses.destroy');
Route::post('/recurring-expenses/sync', [RecurringExpenseController::class, 'sync'])->name('recurring-expenses.sync');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
