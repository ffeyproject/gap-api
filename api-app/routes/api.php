<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

// Route::middleware('auth:api')->get('/user', function (Request $request) {
//     return $request->user();
// });



Route::prefix('v1')->group(function () {
    Route::prefix('auth')->group(function () {
        Route::get('math-challenge', 'AuthController@mathChallenge');
        Route::post('marketing-login', 'AuthController@marketingLogin');
        Route::post('login', 'AuthController@login');
        Route::post('update-fcm-token', 'AuthController@UpdateFCMToken');
        Route::post('logout', ['middleware' => 'api', 'uses' => 'AuthController@logout']);
        Route::post('role-user', 'AuthController@GetRoleUser');
        Route::post('change-password', 'AuthController@changePassword');
        Route::get('profile', 'AuthController@profile');
    });

    Route::group(['prefix' => 'dashboard', 'middleware' => 'api'], function () {
        Route::get('index', 'DashboardController@index');
        Route::get('profile', 'DashboardController@profile');
        Route::get('grafik', 'DashboardController@grafik');
        Route::get('get-kartu-dyeing', 'DashboardController@kartuDyeing');
        Route::get('get-kartu-printing', 'DashboardController@kartuPrinting');
    });

     // Master Defect Routes (Authenticated)
    Route::group(['prefix' => 'master-defect', 'middleware' => 'api'], function () {
        Route::get('get-master-defect', 'MstKodeDefectController@index');
    });

    Route::group(['prefix' => 'customer', 'middleware' => 'api'], function () {
        Route::get('get-customer', 'CustomerController@index');
    });

    // Defect Inspecting Item Routes (Authenticated)
    Route::group(['prefix' => 'defect-item', 'middleware' => 'api'], function () {
        Route::get('get-defect-item', 'DefectItemController@countByNoUrut');
        Route::get('get-defect-tgl-kirim', 'DefectItemController@getDefectWithTglKirim');
        Route::get('get-defect-meter-tgl-kirim', 'DefectItemController@getDefectMeterWithTglKirim');
        Route::get('get-defect-meter-tgl-kirim-printing', 'DefectItemController@getDefectMeterWithTglKirimPrinting');
        Route::get('rekap-dyeing', 'KartuProsesDyeingController@rekapDyeing');
        Route::get('rekap-printing', 'KartuProsesDyeingController@rekapPrinting');
    });

    // Work Order (WO) Routes (Authenticated)
    Route::group(['prefix' => 'wo', 'middleware' => 'api'], function () {
        Route::get('get-wo', 'KartuProsesDyeingController@getWo');
        Route::get('search-wo', 'KartuProsesDyeingController@searchGetWo');
        Route::put('ganti-wo/{id}', 'DashboardController@updateKartuProsesDyeing');
    });

    // Kartu Proses Dyeing Routes (Authenticated)
    Route::group(['prefix' => 'kartu-proses-dyeing', 'middleware' => 'api' ], function () {
        Route::get('get-kartu-proses-dyeing/{id}', 'KartuProsesDyeingController@getKartuProsesDyeingById');
        Route::get('rekap-dyeing', 'KartuProsesDyeingController@rekapDyeing');
    });

    // Kartu Proses Printing Routes (Authenticated)
    Route::group(['prefix' => 'kartu-proses-printing', 'middleware' => 'api'], function () {
        Route::get('get-kartu-proses-printing/{id}', 'KartuProsesDyeingController@getKartuProsesPrintingById');
        Route::get('rekap-printing', 'KartuProsesDyeingController@rekapPrinting');
    });

    // Inspecting Routes (Authenticated)
    Route::group(['prefix' => 'inspecting', 'middleware' => 'api'], function () {
        Route::get('search-inspecting', 'InspectingController@search');
        Route::get('get-inspecting/{id}', 'InspectingController@index');
        Route::get('get-inspecting-mkl-bj/{id}', 'InspectingController@indexMklbj');
        Route::put('get-inspecting/update/{id}', 'InspectingController@update');
        Route::put('kalkukasi/{id}', 'InspectingController@kalkulasi');
        Route::put('kalkukasi/mkl-bj/{id}', 'InspectingController@kalkulasiMklbj');
        Route::put('update-inspecting/{id}', 'InspectingController@updateInspecting');
        Route::put('update-inspecting-mklbj/{id}', 'InspectingController@updateInspectingMklbj');
        Route::put('update-inspecting-mklbj/item/{id}', 'InspectingController@updateInspectingMklbjItem');
        Route::delete('delete-inspecting-item/{id}', 'InspectingController@destroy');
        Route::delete('delete-inspecting-item-mklbj/{id}', 'InspectingController@destroyMklbj');
        Route::delete('delete-all-defects/{id}', 'InspectingController@destroyAllDefectsByInspecting');
        Route::delete('delete-all-defects-mklbj/{id}', 'InspectingController@destroyAllDefectsByInspectingMklbj');
    });

    // Inspecting Store & Update Routes (Authenticated)
    Route::group(['prefix' => 'inspecting', 'middleware' => 'api'], function () {
        Route::post('store-inspecting', 'DashboardController@store');
        Route::post('store-mkl-bj-inspecting', 'DashboardController@storeMklbj');
        Route::put('inspecting-item/update/{id}', 'DashboardController@updateInspectingItem');
        Route::post('store-printing-inspecting', 'DashboardController@storePrinting');
        Route::post('add-inspect-result', 'DashboardController@storeItem');
        Route::post('add-inspect-mklbj-result', 'DashboardController@storeItemMklbj');
    });

    Route::group(['prefix' => 'greige', 'middleware' => 'api'], function () {
        Route::get('rekap-stock-greige', 'GreigeController@rekapStockGreige');
        Route::get('rekap-stock-greige-opname', 'GreigeController@rekapStockGreigeOpname');
        Route::post('save-daily-stock', 'GreigeController@saveDailyStock');
        Route::get('get-daily-stock', 'GreigeController@getDailyStock');
    });

    // Stock Greige Daily Tracking & Matrix Routes (Authenticated)
    Route::group(['prefix' => 'stock-greige-daily', 'middleware' => 'api'], function () {
        Route::get('index', 'StockGreigeDailyController@index');
        Route::get('matrix', 'StockGreigeDailyController@matrix');
        Route::post('save-snapshot', 'StockGreigeDailyController@saveSnapshot');
        Route::get('export-excel', 'StockGreigeDailyController@exportExcel');
        Route::get('detail/{id}', 'StockGreigeDailyController@show');
        Route::get('incoming-summary', 'StockGreigeDailyController@incomingSummary');
        Route::delete('delete/{id}', 'StockGreigeDailyController@destroy');
    });

    Route::group(['prefix' => 'verpacking', 'middleware' => 'api'], function () {
        Route::get('daftar-pengiriman-produksi', 'VerpackingController@daftarPengirimanProduksi');
        Route::get('daftar-pengiriman-produksi-mklbj', 'VerpackingController@daftarPengirimanProduksiMklbj');
        Route::get('rekap-pengiriman-produksi', 'VerpackingController@rekapPengirimanProduksi');
        Route::get('analisa-pengiriman-produksi', 'VerpackingController@analisaPengirimanProduksi');
        Route::get('analisa-pengiriman-produksi-mklbj', 'VerpackingController@analisaPengirimanProduksiMklbj');
        Route::get('rekap-pengiriman-harian', 'VerpackingController@rekapPengirimanHarian');
        Route::get('rekap-pengiriman-produksi-bulan', 'VerpackingController@rekapPengirimanProduksiBulan');
    });

    Route::group(['prefix' => 'marketing', 'middleware' => 'api'], function () {
        Route::get('get-marketing', 'MarketingController@getMarketing');
        Route::get('outstanding', 'MarketingController@outstanding');
        Route::get('outstanding-printing', 'MarketingController@outstandingPrinting');
        Route::get('follow-sc', 'MarketingController@followSc');
        Route::get('kirim-buyer', 'MarketingController@kirimBuyer');
        Route::get('sales-contract', 'MarketingController@salesContract');
        Route::get('marketing-order', 'MarketingController@marketingOrder');
        Route::get('marketing-baru/statistik', 'MarketingController@marketingBaruStatistik');
        Route::post('close-mo', 'MarketingController@closeMo');
        Route::post('reopen-mo', 'MarketingController@reopenMo');
    });

    Route::group(['prefix' => 'stock-opname-gudang-jadi', 'middleware' => 'api'], function () {
        Route::get('locations', 'StockOpnameGudangJadiController@locations');
        Route::get('rekap', 'StockOpnameGudangJadiController@rekap');
        Route::get('index', 'StockOpnameGudangJadiController@index');
    });


});