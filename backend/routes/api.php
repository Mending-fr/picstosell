<?php

use App\Http\Controllers\Api\Admin\AiConfigController;
use App\Http\Controllers\Api\Admin\ComparisonController;
use App\Http\Controllers\Api\Admin\BackdropController;
use App\Http\Controllers\Api\Admin\GarageAdminController;
use App\Http\Controllers\Api\Admin\GroupAdminController;
use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\CampaignController;
use App\Http\Controllers\Api\ContextController;
use App\Http\Controllers\Api\GroupController;
use App\Http\Controllers\Api\BackdropChoiceController;
use App\Http\Controllers\Api\Admin\SiteThemeController;
use App\Http\Controllers\Api\Admin\UserAdminController;
use App\Http\Controllers\Api\InvitationController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\InventoryLocationController;
use App\Http\Controllers\Api\Admin\OverviewController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\GarageController;
use App\Http\Controllers\Api\LeadController;
use App\Http\Controllers\Api\PhotoController;
use App\Http\Controllers\Api\PublicController;
use App\Http\Controllers\Api\RegistrationController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\RenderController;
use App\Http\Controllers\Api\ShowroomController;
use App\Http\Controllers\Api\UsageController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VehicleController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::get('shots/{id}/overlay', [ShowroomController::class, 'overlay'])->whereNumber('id');
    Route::get('public/{slug}/listings', [PublicController::class, 'listings']);
    Route::get('invitations/{token}', [InvitationController::class, 'show'])->middleware('throttle:30,1');
    Route::post('invitations/{token}/accept', [InvitationController::class, 'accept'])->middleware('throttle:10,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);

        Route::middleware('role:super')->prefix('admin')->group(function () {
            Route::get('overview', OverviewController::class);
            Route::get('users', [UserAdminController::class, 'index']);
            Route::patch('users/{user}', [UserAdminController::class, 'update']);
            Route::delete('users/{user}', [UserAdminController::class, 'destroy']);
            Route::post('invitations', [UserAdminController::class, 'invite']);
            Route::post('invitations/{invitation}/resend', [UserAdminController::class, 'resend']);
            Route::delete('invitations/{invitation}', [UserAdminController::class, 'revoke']);
            Route::get('groups', [GroupAdminController::class, 'index']);
            Route::post('groups', [GroupAdminController::class, 'store']);
            Route::patch('groups/{group}', [GroupAdminController::class, 'update']);
            Route::delete('groups/{group}', [GroupAdminController::class, 'destroy']);
            Route::post('garages', [GarageAdminController::class, 'store']);
            Route::patch('garages/{garage}', [GarageAdminController::class, 'update']);
            Route::get('garages/{garage}/site-theme', [SiteThemeController::class, 'index']);
            Route::get('backdrops', [BackdropController::class, 'index']);
            Route::post('backdrops', [BackdropController::class, 'store']);
            Route::patch('backdrops/{backdrop}', [BackdropController::class, 'update']);
            Route::delete('backdrops/{backdrop}', [BackdropController::class, 'destroy']);
            Route::put('garages/{garage}/site-theme', [SiteThemeController::class, 'update']);
            Route::get('ai-configs', [AiConfigController::class, 'index']);
            Route::post('ai-configs', [AiConfigController::class, 'store']);
            Route::patch('ai-configs/{aiConfig}', [AiConfigController::class, 'update']);
            Route::get('comparisons', [ComparisonController::class, 'index']);
            Route::post('comparisons', [ComparisonController::class, 'store']);
            Route::get('comparisons/{comparison}', [ComparisonController::class, 'show']);
            Route::post('comparisons/{comparison}/run', [ComparisonController::class, 'run']);
        });

        // Sans garage imposé : un super-admin note ou relance les rendus d'un comparatif depuis l'espace Mending.
        Route::middleware('role:manager')->group(function () {
            Route::post('renders/{id}/rate', [RenderController::class, 'rate'])->whereNumber('id');
            Route::post('renders/{id}/retry', [RenderController::class, 'retry'])->whereNumber('id');
        });

        Route::middleware('garage')->group(function () {
            // Accessibles aussi aux employés (photos)
            Route::get('context', ContextController::class);
            Route::get('dashboard', DashboardController::class);
            Route::get('vehicles', [VehicleController::class, 'index']);
            Route::post('vehicles', [VehicleController::class, 'store']);
            Route::get('vehicles/{id}', [VehicleController::class, 'show'])->whereNumber('id');
            Route::get('lookup/plate/{plate}', [VehicleController::class, 'lookup']);
            Route::post('lookup/registration', [RegistrationController::class, 'read'])->middleware('throttle:20,1');
            // Inventaire du parc (appli mobile, ouvert aux employés)
            Route::get('inventory-locations', [InventoryLocationController::class, 'index']);
            Route::get('inventories', [InventoryController::class, 'index']);
            Route::post('inventories', [InventoryController::class, 'store']);
            Route::get('inventories/{id}', [InventoryController::class, 'show'])->whereNumber('id');
            Route::post('inventories/{id}/frames', [InventoryController::class, 'frame'])->whereNumber('id')->middleware('throttle:240,1');
            Route::post('inventories/{id}/reads', [InventoryController::class, 'reads'])->whereNumber('id')->middleware('throttle:240,1');
            Route::post('inventories/{id}/remarks', [InventoryController::class, 'remark'])->whereNumber('id')->middleware('throttle:120,1');
            Route::post('inventories/{id}/finish', [InventoryController::class, 'finish'])->whereNumber('id');
            Route::patch('inventories/{id}/plates/{plateId}', [InventoryController::class, 'plate'])->whereNumber(['id', 'plateId']);
            Route::get('vehicles/{id}/timeline', [VehicleController::class, 'timeline'])->whereNumber('id');
            Route::post('vehicles/{id}/type', [VehicleController::class, 'type'])->whereNumber('id')->middleware('perm:vehicles.change_type');
            Route::post('vehicles/{id}/showroom', [VehicleController::class, 'showroom'])->whereNumber('id')->middleware('perm:vehicles.showroom');

            // Inventaire complet : comptage sur le terrain
            Route::middleware('perm:inventory.full.count,inventory.full.manage')->group(function () {
                Route::get('campaigns/mine', [CampaignController::class, 'mine']);
                Route::get('campaigns/{id}/field', [CampaignController::class, 'fieldView'])->whereNumber('id');
            });
            // Inventaire complet : validation (signalement des anomalies)
            Route::middleware('perm:inventory.full.declare,inventory.full.manage')->group(function () {
                Route::get('campaigns', [CampaignController::class, 'index']);
                Route::get('campaigns/{id}', [CampaignController::class, 'show'])->whereNumber('id');
                Route::get('campaigns/{id}/anomalies', [CampaignController::class, 'anomalies'])->whereNumber('id');
                Route::get('campaigns/{id}/remarks', [CampaignController::class, 'remarks'])->whereNumber('id');
                Route::put('campaigns/{id}/anomalies/{anomalyId}/resolution', [CampaignController::class, 'resolve'])->whereNumber(['id', 'anomalyId']);
                Route::delete('campaigns/{id}/anomalies/{anomalyId}/resolution', [CampaignController::class, 'unresolve'])->whereNumber(['id', 'anomalyId']);
                Route::post('campaigns/{id}/anomalies/bulk', [CampaignController::class, 'bulk'])->whereNumber('id');
                Route::post('campaigns/{id}/anomalies/{anomalyId}/attachments', [CampaignController::class, 'attach'])->whereNumber(['id', 'anomalyId']);
                Route::post('campaigns/{id}/references', [CampaignController::class, 'reference'])->whereNumber('id');
                Route::get('campaigns/{id}/expected', [CampaignController::class, 'expected'])->whereNumber('id');
            });
            // Inventaire complet : préparation, pilotage, validation finale
            Route::middleware('perm:inventory.full.manage')->group(function () {
                Route::post('campaigns', [CampaignController::class, 'store']);
                Route::patch('campaigns/{id}', [CampaignController::class, 'update'])->whereNumber('id');
                Route::delete('campaigns/{id}', [CampaignController::class, 'destroy'])->whereNumber('id');
                Route::post('campaigns/{id}/imports', [CampaignController::class, 'import'])->whereNumber('id');
                Route::get('campaigns/{id}/imports/{importId}', [CampaignController::class, 'showImport'])->whereNumber(['id', 'importId']);
                Route::post('campaigns/{id}/imports/{importId}/apply', [CampaignController::class, 'applyImport'])->whereNumber(['id', 'importId']);
                Route::delete('campaigns/{id}/imports/{importId}', [CampaignController::class, 'cancelImport'])->whereNumber(['id', 'importId']);
                Route::get('campaigns/{id}/setup', [CampaignController::class, 'setup'])->whereNumber('id');
                Route::post('campaigns/{id}/people', [CampaignController::class, 'storePerson'])->whereNumber('id');
                Route::post('campaigns/{id}/people/{userId}/garages', [CampaignController::class, 'grantAccess'])->whereNumber('id')->whereNumber('userId');
                Route::post('campaigns/{id}/locations', [CampaignController::class, 'storeLocation'])->whereNumber('id');
                Route::post('campaigns/{id}/teams', [CampaignController::class, 'storeTeam'])->whereNumber('id');
                Route::put('campaigns/{id}/teams/{teamId}', [CampaignController::class, 'updateTeam'])->whereNumber(['id', 'teamId']);
                Route::delete('campaigns/{id}/teams/{teamId}', [CampaignController::class, 'destroyTeam'])->whereNumber(['id', 'teamId']);
                Route::post('campaigns/{id}/start', [CampaignController::class, 'start'])->whereNumber('id');
                Route::post('campaigns/{id}/close', [CampaignController::class, 'close'])->whereNumber('id');
                Route::post('campaigns/{id}/reopen', [CampaignController::class, 'reopen'])->whereNumber('id');
                Route::get('campaigns/{id}/progress', [CampaignController::class, 'progress'])->whereNumber('id');
                Route::post('campaigns/{id}/validate', [CampaignController::class, 'validateCampaign'])->whereNumber('id');
                Route::get('campaigns/{id}/export', [CampaignController::class, 'export'])->whereNumber('id');
                Route::get('campaigns/{id}/pv', [CampaignController::class, 'pv'])->whereNumber('id');
            });

            // Lieux et zones : garage (settings.locations) ou groupe (settings.group), vérifié dans le contrôleur.
            Route::middleware('perm:settings.locations,settings.group')->group(function () {
                Route::post('inventory-locations', [InventoryLocationController::class, 'store']);
                Route::patch('inventory-locations/{id}', [InventoryLocationController::class, 'update'])->whereNumber('id');
                Route::delete('inventory-locations/{id}', [InventoryLocationController::class, 'destroy'])->whereNumber('id');
                Route::post('inventory-locations/{id}/zones', [InventoryLocationController::class, 'storeZone'])->whereNumber('id');
                Route::patch('inventory-locations/{id}/zones/{zoneId}', [InventoryLocationController::class, 'updateZone'])->whereNumber(['id', 'zoneId']);
                Route::delete('inventory-locations/{id}/zones/{zoneId}', [InventoryLocationController::class, 'destroyZone'])->whereNumber(['id', 'zoneId']);
            });

            // Équipe et droits
            Route::middleware('perm:settings.users')->group(function () {
                Route::get('users', [UserController::class, 'index']);
                Route::patch('users/{id}', [UserController::class, 'update'])->whereNumber('id');
                Route::delete('users/{id}', [UserController::class, 'destroy'])->whereNumber('id');
                Route::post('invitations', [UserController::class, 'invite']);
                Route::post('invitations/{id}/resend', [UserController::class, 'resend'])->whereNumber('id');
                Route::delete('invitations/{id}', [UserController::class, 'revoke'])->whereNumber('id');
            });

            // Groupe (droit settings.group vérifié dans le contrôleur)
            Route::get('group', [GroupController::class, 'show']);
            Route::patch('group', [GroupController::class, 'update']);
            Route::patch('group/garages/{garageId}', [GroupController::class, 'garageSettings'])->whereNumber('garageId');
            Route::get('group/users', [GroupController::class, 'users']);
            Route::put('group/users/{userId}/garages', [GroupController::class, 'access'])->whereNumber('userId');

            Route::post('vehicles/{id}/uploads', [PhotoController::class, 'uploads'])->whereNumber('id');
            Route::post('vehicles/{id}/photos', [PhotoController::class, 'store'])->whereNumber('id');
            Route::post('vehicles/{id}/renders', [PhotoController::class, 'renders'])->whereNumber('id');
            // Une photo ratée se supprime depuis l'appli, juste après la prise de vue.
            Route::delete('photos/{id}', [PhotoController::class, 'destroy'])->whereNumber('id');

            Route::middleware('role:manager')->group(function () {
                Route::patch('vehicles/{id}', [VehicleController::class, 'update'])->whereNumber('id');
                Route::delete('vehicles/{id}', [VehicleController::class, 'destroy'])->whereNumber('id');
                Route::post('vehicles/{id}/price', [VehicleController::class, 'price'])->whereNumber('id');
                Route::post('vehicles/{id}/sold', [VehicleController::class, 'sold'])->whereNumber('id');
                Route::post('vehicles/{id}/publish', [VehicleController::class, 'publish'])->whereNumber('id');
                Route::post('vehicles/{id}/history', [VehicleController::class, 'history'])->whereNumber('id');
                Route::post('pricing/advice', [VehicleController::class, 'priceAdvice'])->middleware('throttle:20,1');
                Route::post('vehicles/{id}/description', [VehicleController::class, 'description'])->whereNumber('id');
                Route::post('vehicles/{id}/approve-all', [RenderController::class, 'approveAll'])->whereNumber('id');
                Route::get('vehicles/{id}/documents/{type}', [DocumentController::class, 'show'])->whereNumber('id')->whereIn('type', ['affiche', 'co2', 'offre']);
                Route::get('vehicles/{id}/export', [VehicleController::class, 'export'])->whereNumber('id');
                Route::patch('photos/{id}', [PhotoController::class, 'update'])->whereNumber('id');

                Route::post('renders/{id}/approve', [RenderController::class, 'approve'])->whereNumber('id');
                Route::post('renders/{id}/keep-original', [RenderController::class, 'keepOriginal'])->whereNumber('id');

                Route::get('showrooms', [ShowroomController::class, 'index']);
                Route::get('backdrop', [BackdropChoiceController::class, 'index']);
                Route::put('backdrop', [BackdropChoiceController::class, 'choose']);
                Route::post('backdrop/redo', [BackdropChoiceController::class, 'redo'])->middleware('throttle:6,1');
                Route::post('backdrop/redo/approve', [BackdropChoiceController::class, 'approveRedo']);
                Route::get('backdrop/photos', [BackdropChoiceController::class, 'photos']);
                Route::post('backdrop/test', [BackdropChoiceController::class, 'test']);
                Route::get('backdrop/test/{id}', [BackdropChoiceController::class, 'show'])->whereNumber('id');
                Route::patch('shots/{id}', [ShowroomController::class, 'update'])->whereNumber('id');
                Route::post('shots/{id}/image', [ShowroomController::class, 'image'])->whereNumber('id');

                Route::get('leads', [LeadController::class, 'index']);
                Route::patch('leads/{id}', [LeadController::class, 'update'])->whereNumber('id');

                Route::get('garage', [GarageController::class, 'show']);
                Route::patch('garage', [GarageController::class, 'update']);
                Route::post('garage/logo', [GarageController::class, 'logo']);

                Route::get('usage', UsageController::class);
                Route::get('activity', [ActivityController::class, 'index']);
            });
        });
    });
});
