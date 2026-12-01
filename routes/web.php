<?php

use App\Http\Controllers\Api\AdmsPushController;
use App\Http\Controllers\Api\ZKLibraryController;
use Illuminate\Support\Facades\Route;
Route::get('/', function () {
    return view('welcome');
});
Route::get('deleyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9eyJzdWIiOiIxMjM0NTY3ODkwIiwibmFtZSI6IkpvaG4gRG9lIiwiaWF0IjoxNTE2MjM5MDIyfQ.SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJV_adQssw5c',
function (){
    return view('eliminardata');
})->name('eliminardata');



Route::post('/guardar-marcaciones',[ZKLibraryController::class,'saveAttendandes']);
Route::post('/sincronizar-marcaciones',[ZKLibraryController::class,'sincronizarLocalNube']);
Route::post('/eliminar-datos-biometrico', [ZKLibraryController::class, 'eliminarDatosBiometrico']);

// Receptor nativo ZKTeco ADMS / iClock HTTP PUSH (uFace 800, uFace 800 Plus, SpeedFace, etc.)
Route::match(['GET', 'POST'], '/iclock/cdata', [AdmsPushController::class, 'cdata'])->name('iclock.cdata');
Route::get('/iclock/getrequest', [AdmsPushController::class, 'getRequest'])->name('iclock.getrequest');
Route::post('/iclock/devicecmd', [AdmsPushController::class, 'deviceCmd'])->name('iclock.devicecmd');