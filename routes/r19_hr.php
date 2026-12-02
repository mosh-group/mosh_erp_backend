<?php
// Included by routes/web.php inside its existing api.session group.
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\{ExternalContactController,FieldLocationController,R19HrController};

Route::get('r19/hr', [R19HrController::class, 'index']);
Route::get('r19/hr/presence', [R19HrController::class, 'presence']);
Route::get('r19/hr/attendance-calendar', [R19HrController::class, 'attendanceCalendar']);
Route::get('r19/hr/field-locations', [FieldLocationController::class, 'hrRows'])->middleware('throttle:30,1');
Route::get('r19/hr/advance-limit', [R19HrController::class, 'advanceLimit']);
Route::get('r19/hr/official-holidays', [R19HrController::class, 'officialHolidays']);
Route::post('r19/hr/official-holidays', [R19HrController::class, 'addOfficialHoliday']);
Route::get('r19/hr/external-contacts', [ExternalContactController::class, 'index']);
Route::post('r19/hr/external-contacts', [ExternalContactController::class, 'store']);
Route::put('r19/hr/external-contacts/{id}', [ExternalContactController::class, 'update'])->whereUlid('id');
Route::get('r19/hr/compensation', [R19HrController::class, 'compensation']);
Route::put('r19/hr/compensation', [R19HrController::class, 'saveCompensation']);
Route::get('r19/hr/employees/{id}/compensation', [R19HrController::class, 'compensation']);
Route::put('r19/hr/employees/{id}/compensation', [R19HrController::class, 'saveCompensation']);
Route::post('r19/hr/disciplinary', [R19HrController::class, 'store']);
Route::get('r19/hr/disciplinary/{id}', [R19HrController::class, 'show']);
Route::post('r19/hr/disciplinary/{id}/decision', [R19HrController::class, 'decide']);
Route::post('r19/hr/overtime/{id}/decision', [R19HrController::class, 'overtime']);
Route::put('r19/hr/policy', [R19HrController::class, 'policy']);
