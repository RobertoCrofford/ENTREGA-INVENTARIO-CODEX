<?php

use App\Http\Controllers\AssetController;
use App\Http\Controllers\AssetDisposalController;
use App\Http\Controllers\AssetImportController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\AdminRecoveryController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\InitialSetupController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\CalendarEventController;
use App\Http\Controllers\DashboardReportController;
use App\Http\Controllers\InventoryMovementController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PanolCirculationController;
use App\Http\Controllers\PanolAdministrationController;
use App\Http\Controllers\PanolCatalogOperationController;
use App\Http\Controllers\PanolController;
use App\Http\Controllers\PanolStudentController;
use App\Http\Middleware\EnsurePanolContext;
use App\Http\Controllers\PhysicalInventoryController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\RepairController;
use App\Http\Controllers\ScanController;
use App\Http\Controllers\SystemStatusController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WarehouseController;
use App\Models\Role;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

Route::redirect('/', '/dashboard');
Route::get('/ready', function () {
    try {
        DB::select('select 1');

        return response()->json(['status' => 'ok']);
    } catch (Throwable) {
        return response()->json(['status' => 'unavailable'], 503);
    }
})->name('health.ready');
// La administración manual de ubicaciones se retiró. Conservamos esta redirección
// para que enlaces o pestañas antiguas no muestren un error 404.
Route::redirect('/locations', '/dashboard');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:login')->name('login.store');
    Route::get('/setup', [InitialSetupController::class, 'create'])->name('setup.create');
    Route::post('/setup', [InitialSetupController::class, 'store'])->middleware('throttle:3,1')->name('setup.store');
    Route::get('/recover-admin', [AdminRecoveryController::class, 'create'])->name('admin-recovery.create');
    Route::post('/recover-admin', [AdminRecoveryController::class, 'store'])->middleware('throttle:3,1')->name('admin-recovery.store');
    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])->middleware('throttle:6,1')->name('password.email');
    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'store'])->middleware('throttle:6,1')->name('password.store');
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('/password', [PasswordController::class, 'update'])->name('password.update');
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

    Route::middleware('password.changed')->group(function () {
        Route::get('/panoles', [PanolController::class, 'choose'])->name('panoles.index');
        Route::get('/administracion/panoles', [PanolAdministrationController::class, 'index'])->name('panoles.admin.index');
        Route::post('/administracion/panoles', [PanolAdministrationController::class, 'storePanol'])->name('panoles.admin.store');
        Route::post('/administracion/panoles/{panol}/accesos', [PanolAdministrationController::class, 'assignProfile'])->name('panoles.admin.access.assign');
        Route::delete('/administracion/panoles/{panol}/accesos/{user}', [PanolAdministrationController::class, 'revokeProfile'])->name('panoles.admin.access.revoke');
        Route::post('/administracion/panoles/{panol}/archivar', [PanolAdministrationController::class, 'archive'])->name('panoles.admin.archive');
        Route::post('/panoles/contexto', [PanolController::class, 'selectContext'])->name('panoles.context.select');
        Route::prefix('panoles/{panol:slug}')->name('panoles.')->middleware(EnsurePanolContext::class)->group(function (): void {
            Route::get('/', [PanolController::class, 'catalog'])->name('catalog');
            Route::get('/catalogo/buscar', [PanolController::class, 'searchCatalog'])->name('catalog.search');
            Route::get('/catalogo/exportar', [PanolController::class, 'exportCatalog'])->name('catalog.export');
            Route::post('/catalogo/operaciones/preview', [PanolCatalogOperationController::class, 'preview'])->name('catalog.operations.preview');
            Route::post('/catalogo/operaciones/{uuid}/confirm', [PanolCatalogOperationController::class, 'confirm'])->name('catalog.operations.confirm');
            Route::get('/mostrador', [PanolCirculationController::class, 'index'])->name('circulation.index');
            Route::get('/alumnos', [PanolStudentController::class, 'index'])->name('students.index');
            Route::post('/alumnos/consulta', [PanolStudentController::class, 'search'])->name('students.search');
            Route::post('/alumnos/buscar', [PanolCirculationController::class, 'lookupStudent'])->name('circulation.students.lookup');
            Route::post('/devoluciones/buscar', [PanolCirculationController::class, 'lookupOpenLoans'])->name('circulation.returns.lookup');
            Route::post('/alumnos', [PanolCirculationController::class, 'registerStudent'])->name('circulation.students.store');
            Route::post('/prestamos', [PanolCirculationController::class, 'checkout'])->name('circulation.loans.store');
            Route::get('/historial', [PanolCirculationController::class, 'history'])->name('circulation.history');
            Route::post('/historial/alumno', [PanolCirculationController::class, 'historyByRut'])->name('circulation.history.student');
            Route::post('/historial/material', [PanolCirculationController::class, 'historyByMaterial'])->name('circulation.history.material');
            Route::post('/prestamos/{loan}/devolucion', [PanolCirculationController::class, 'returnLoan'])->name('circulation.returns.store');
            Route::post('/incidencias/{incident}/resolver', [PanolCirculationController::class, 'resolveIncident'])->name('circulation.incidents.resolve');
            Route::get('/imports', [PanolController::class, 'imports'])->name('imports.index');
            Route::post('/imports/preview', [PanolController::class, 'preview'])->name('imports.preview');
            Route::get('/imports/{uuid}', [PanolController::class, 'showImport'])->name('imports.show');
            Route::post('/imports/{uuid}/rows/{row}/resolve', [PanolController::class, 'resolve'])->name('imports.resolve');
            Route::post('/imports/{uuid}/confirm', [PanolController::class, 'confirm'])->name('imports.confirm');
            Route::get('/imports/{uuid}/original', [PanolController::class, 'download'])->name('imports.original');
        });
        Route::get('/mobile', [ScanController::class, 'mobile'])->name('mobile.index');
        Route::get('/mobile/lookup', [ScanController::class, 'mobileLookup'])->name('mobile.lookup');
        Route::get('/mobile/rooms', [PhysicalInventoryController::class, 'mobileIndex'])->name('mobile.rooms');
        Route::get('/mobile/inventories/{physicalInventory}', [PhysicalInventoryController::class, 'mobileShow'])->name('mobile.inventory.show');
        Route::get('/mobile/inventories/{physicalInventory}/lookup', [PhysicalInventoryController::class, 'mobileLookup'])->name('mobile.inventory.lookup');
        Route::get('/mobile/inventories/{physicalInventory}/state', [PhysicalInventoryController::class, 'mobileState'])->name('mobile.inventory.state');
        Route::get('/dashboard', function () {
            $isTechnicalSupport = auth()->user()->tieneRol(Role::APOYO_TECNICO);
            $assetStates = Schema::hasTable('estados_activo') ? DB::table('activos')
                ->join('estados_activo', 'activos.estado_activo_id', '=', 'estados_activo.id')
                ->selectRaw('estados_activo.codigo, COUNT(*) as total')->groupBy('estados_activo.codigo')->pluck('total', 'codigo') : collect();
            $repairStates = Schema::hasTable('reparaciones') ? DB::table('reparaciones')
                ->selectRaw('estado, COUNT(*) as total')->groupBy('estado')->pluck('total', 'estado') : collect();
            $physicalStates = Schema::hasTable('inventarios_fisicos') ? DB::table('inventarios_fisicos')
                ->selectRaw('estado, COUNT(*) as total')->groupBy('estado')->pluck('total', 'estado') : collect();
            $months = collect(range(5, 0))->map(fn ($offset) => now()->subMonths($offset)->format('Y-m'));
            $eventPeriod = DB::getDriverName() === 'sqlite' ? "strftime('%Y-%m', inicio_at)" : "DATE_FORMAT(inicio_at, '%Y-%m')";
            $movementPeriod = DB::getDriverName() === 'sqlite' ? "strftime('%Y-%m', publicado_at)" : "DATE_FORMAT(publicado_at, '%Y-%m')";
            $eventRows = Schema::hasTable('eventos_calendario') ? DB::table('eventos_calendario')
                ->where('estado', '!=', 'cancelado')->where('inicio_at', '>=', now()->subMonths(5)->startOfMonth())
                ->selectRaw("{$eventPeriod} as periodo, COUNT(*) as total")->groupBy('periodo')->pluck('total', 'periodo') : collect();
            $movementRows = Schema::hasTable('movimientos_inventario') ? DB::table('movimientos_inventario')
                ->where('estado', 'publicado')->where('publicado_at', '>=', now()->subMonths(5)->startOfMonth())
                ->selectRaw("{$movementPeriod} as periodo, COUNT(*) as total")->groupBy('periodo')->pluck('total', 'periodo') : collect();
            $eventMonths = $months->map(fn ($month) => ['label' => Carbon::createFromFormat('Y-m', $month)->translatedFormat('M'), 'total' => (int) ($eventRows[$month] ?? 0)]);
            $movementMonths = $months->map(fn ($month) => ['label' => Carbon::createFromFormat('Y-m', $month)->translatedFormat('M'), 'total' => (int) ($movementRows[$month] ?? 0)]);
            $eventsThisWeek = Schema::hasTable('eventos_calendario') ? DB::table('eventos_calendario')->where('estado', '!=', 'cancelado')->whereBetween('inicio_at', [now()->startOfWeek(), now()->endOfWeek()])->count() : 0;
            $eventsThisYear = Schema::hasTable('eventos_calendario') ? DB::table('eventos_calendario')->where('estado', '!=', 'cancelado')->whereYear('inicio_at', now()->year)->count() : 0;
            $physicalTotal = (int) $physicalStates->sum();

            return view('dashboard', [
                'isTechnicalSupport' => $isTechnicalSupport,
                'stockAgotado' => Schema::hasTable('existencias') ? DB::table('productos as producto')->where('producto.activo', true)
                    ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('existencias as existencia')
                        ->whereColumn('existencia.producto_id', 'producto.id')->where('existencia.activo', true)->where('existencia.cantidad', '>', 0))->count() : 0,
                'totalActivos' => Schema::hasTable('activos') ? DB::table('activos')->count() : 0,
                'activosOperativos' => Schema::hasTable('activos') && Schema::hasTable('estados_activo') ? DB::table('activos')->join('estados_activo', 'activos.estado_activo_id', '=', 'estados_activo.id')->where('estados_activo.codigo', 'operativo')->count() : 0,
                'activosSinClasificar' => Schema::hasTable('activos') ? DB::table('activos')->where('uso', 'sin_definir')->count() : 0,
                'activosReparacion' => Schema::hasTable('activos') && Schema::hasTable('estados_activo') ? DB::table('activos')->join('estados_activo', 'activos.estado_activo_id', '=', 'estados_activo.id')->where('estados_activo.codigo', 'en_reparacion')->count() : 0,
                'solicitudesPendientes' => Schema::hasTable('solicitudes_baja_activo') ? DB::table('solicitudes_baja_activo')->where('estado', 'pendiente')->when($isTechnicalSupport, fn ($query) => $query->where('solicitado_por', auth()->id()))->count() : 0,
                'movimientosRecientes' => Schema::hasTable('movimientos_inventario') ? DB::table('movimientos_inventario')->where('estado', 'publicado')->orderByDesc('publicado_at')->limit(5)->get() : collect(),
                'assetChart' => [
                    ['label' => 'Operativos', 'count' => (int) ($assetStates['operativo'] ?? 0), 'color' => '#52c888'],
                    ['label' => 'En reparación', 'count' => (int) ($assetStates['en_reparacion'] ?? 0), 'color' => '#f2c14e'],
                    ['label' => 'Dado de baja', 'count' => (int) ($assetStates['dado_baja'] ?? 0), 'color' => '#e4778b'],
                    ['label' => 'Otros', 'count' => max(0, (int) (Schema::hasTable('activos') ? DB::table('activos')->count() : 0) - (int) $assetStates->sum()), 'color' => '#9f8bb1'],
                ],
                'repairChart' => [
                    ['label' => 'Abiertas', 'count' => (int) ($repairStates['abierta'] ?? 0), 'color' => '#e4778b'],
                    ['label' => 'En proceso', 'count' => (int) ($repairStates['en_proceso'] ?? 0), 'color' => '#f2c14e'],
                    ['label' => 'Resueltas', 'count' => (int) ($repairStates['resuelta'] ?? 0), 'color' => '#52c888'],
                ],
                'physicalTotal' => $physicalTotal,
                'physicalFinished' => (int) ($physicalStates['finalizado'] ?? 0),
                'eventMonths' => $eventMonths,
                'movementMonths' => $movementMonths,
                'eventsThisWeek' => $eventsThisWeek,
                'eventsThisYear' => $eventsThisYear,
            ]);
        })->name('dashboard');
        Route::get('/dashboard/report', [DashboardReportController::class, 'download'])->name('dashboard.report');
        Route::resource('users', UserController::class)->except('show', 'destroy');
        Route::put('users/{user}/reset-password', [UserController::class, 'resetPassword'])->name('users.reset-password');
        Route::get('notifications/summary', [NotificationController::class, 'summary'])->name('notifications.summary');
        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::get('notifications/{notificationId}/open', [NotificationController::class, 'open'])->name('notifications.open');
        Route::get('system-status', [SystemStatusController::class, 'index'])->name('system-status.index');
        Route::post('system-status/backup', [SystemStatusController::class, 'requestBackup'])->name('system-status.backup');
        Route::post('notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
        Route::post('notifications/{notificationId}/attend', [NotificationController::class, 'attend'])->name('notifications.attend');
        Route::get('audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
        Route::get('audit-logs/generate', [AuditLogController::class, 'generateForm'])->name('audit-logs.generate.form');
        Route::post('audit-logs/generate', [AuditLogController::class, 'generate'])->name('audit-logs.generate');
        Route::get('audit-logs/{archiveId}/download', [AuditLogController::class, 'download'])->name('audit-logs.download');
        Route::get('scan', [ScanController::class, 'index'])->name('scan.index');
        Route::post('scan', [ScanController::class, 'search'])->name('scan.search');
        Route::view('help', 'help.index')->name('help.index');
        Route::get('warehouses', [WarehouseController::class, 'index'])->name('warehouses.index');
        Route::get('events', [CalendarEventController::class, 'index'])->name('events.index');
        Route::post('events', [CalendarEventController::class, 'store'])->name('events.store');
        Route::post('events/import', [CalendarEventController::class, 'import'])->name('events.import');
        Route::post('events/{event}/cancel', [CalendarEventController::class, 'cancel'])->name('events.cancel');
        Route::resource('products', ProductController::class);
        Route::resource('movements', InventoryMovementController::class)->only('index', 'create', 'store');
        Route::get('movements/group/create', [InventoryMovementController::class, 'groupCreate'])->name('movements.group.create');
        Route::post('movements/group', [InventoryMovementController::class, 'groupStore'])->name('movements.group.store');
        Route::get('movements/group/draft', [InventoryMovementController::class, 'groupDraft'])->name('movements.group.draft');
        Route::put('movements/group/draft', [InventoryMovementController::class, 'saveGroupDraft'])->name('movements.group.draft.save');
        Route::post('movements/{movement}/confirm-receipt', [InventoryMovementController::class, 'confirmReceipt'])->name('movements.confirm-receipt');
        Route::get('physical-inventories', [PhysicalInventoryController::class, 'index'])->name('physical-inventories.index');
        Route::post('physical-inventories', [PhysicalInventoryController::class, 'store'])->name('physical-inventories.store');
        Route::get('physical-inventories/{physicalInventory}', [PhysicalInventoryController::class, 'show'])->name('physical-inventories.show');
        Route::get('physical-inventories/{physicalInventory}/print', [PhysicalInventoryController::class, 'print'])->name('physical-inventories.print');
        Route::post('physical-inventories/{physicalInventory}/scan', [PhysicalInventoryController::class, 'scan'])->name('physical-inventories.scan');
        Route::delete('physical-inventories/{physicalInventory}/scans/{asset}', [PhysicalInventoryController::class, 'removeScan'])->name('physical-inventories.scans.destroy');
        Route::post('physical-inventories/{physicalInventory}/complete', [PhysicalInventoryController::class, 'complete'])->name('physical-inventories.complete');
        Route::get('assets/{asset}/classify', [AssetController::class, 'classify'])->name('assets.classify');
        Route::patch('assets/{asset}/usage', [AssetController::class, 'updateUsage'])->name('assets.update-usage');
        Route::resource('assets', AssetController::class)->except('destroy');
        Route::get('assets/{asset}/print', [AssetController::class, 'print'])->name('assets.print');
        Route::get('imports/assets', [AssetImportController::class, 'index'])->name('imports.assets.index');
        Route::get('imports/assets/export', [AssetImportController::class, 'export'])->name('imports.assets.export');
        Route::get('imports/assets/template', [AssetImportController::class, 'template'])->name('imports.assets.template');
        Route::post('imports/assets/preview', [AssetImportController::class, 'preview'])->name('imports.assets.preview');
        Route::get('imports/assets/{import}/original', [AssetImportController::class, 'original'])->name('imports.assets.original');
        Route::get('imports/assets/{import}', [AssetImportController::class, 'show'])->name('imports.assets.show');
        Route::post('imports/assets/{import}/confirm', [AssetImportController::class, 'confirm'])->name('imports.assets.confirm');
        Route::get('imports/assets/{import}/rejected', [AssetImportController::class, 'rejected'])->name('imports.assets.rejected');
        Route::post('assets/{asset}/status', [AssetController::class, 'changeStatus'])->name('assets.status');
        Route::post('assets/{asset}/reincorporate', [AssetController::class, 'reincorporate'])->name('assets.reincorporate');
        Route::get('asset-disposals', [AssetDisposalController::class, 'index'])->name('asset-disposals.index');
        Route::post('asset-disposals', [AssetDisposalController::class, 'store'])->name('asset-disposals.store');
        Route::post('asset-disposals/{disposal}/approve', [AssetDisposalController::class, 'approve'])->name('asset-disposals.approve');
        Route::post('asset-disposals/{disposal}/reject', [AssetDisposalController::class, 'reject'])->name('asset-disposals.reject');
        Route::get('asset-disposals/{disposal}/download', [AssetDisposalController::class, 'download'])->name('asset-disposals.download');
        Route::resource('repairs', RepairController::class)->only('index', 'create', 'store');
        Route::get('repairs/{repair}/evidences/{evidence}', [RepairController::class, 'evidence'])->name('repairs.evidence');
        Route::put('repairs/{repair}/evidences/{evidence}', [RepairController::class, 'replaceEvidence'])->name('repairs.evidences.replace');
        Route::post('repairs/{repair}/complete', [RepairController::class, 'complete'])->name('repairs.complete');
        Route::post('repairs/{repair}/cancel', [RepairController::class, 'cancel'])->name('repairs.cancel');
    });
});
