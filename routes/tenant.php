<?php

use App\Http\Controllers\AlcoholTestController;
use App\Http\Controllers\CertificateTemplateController;
use App\Http\Controllers\ChecklistController;
use App\Http\Controllers\ConsolidationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DriverBlacklistController;
use App\Http\Controllers\DriverBoardController;
use App\Http\Controllers\DriverInductionReportController;
use App\Http\Controllers\FleetComplianceReportController;
use App\Http\Controllers\FleetDataController;
use App\Http\Controllers\ObservationRemediationController;
use App\Http\Controllers\ObservationsIndexReportController;
use App\Http\Controllers\ProviderComplianceReportController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\ImpersonationLeaveController;
use App\Http\Controllers\InductionController;
use App\Http\Controllers\InductionQuickCompleteController;
use App\Http\Controllers\InspectionBatchController;
use App\Http\Controllers\LookupController;
use App\Http\Controllers\ParetoController;
use App\Http\Controllers\PeriodController;
use App\Http\Controllers\PlaceController;
use App\Http\Controllers\PlateReportController;
use App\Http\Controllers\PublicFileController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SecurityReportController;
use App\Http\Controllers\SstBoardController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UnitDocumentController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\EnsureTenantContext;
use App\Http\Middleware\EnsureTenantModule;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', EnsureTenantContext::class])->group(function () {
    Route::get('storage/{path}', [PublicFileController::class, 'show'])
        ->where('path', '.*')
        ->name('tenant.storage');

    Route::get('impersonate/{token}', ImpersonationController::class)
        ->name('tenants.impersonate');
    Route::post('impersonate/salir', ImpersonationLeaveController::class)
        ->middleware('auth')
        ->name('tenants.impersonate.leave');

    Route::get('certificados/verificar/{token}/pdf', [CertificateTemplateController::class, 'verifyPdf'])
        ->name('certificates.verify.pdf');
    Route::get('certificados/verificar/{token}', [CertificateTemplateController::class, 'verify'])
        ->name('certificates.verify');

    Route::middleware(['auth', 'verified', EnsureTenantModule::class])->group(function () {
        Route::post('push/subscribe', [PushSubscriptionController::class, 'store'])
            ->name('push.subscribe');
        Route::delete('push/subscribe', [PushSubscriptionController::class, 'destroy'])
            ->name('push.unsubscribe');

        Route::get('dashboard', DashboardController::class)
            ->middleware('permission:dashboard.view')
            ->name('dashboard');

        Route::get('usuarios', [UserController::class, 'index'])
            ->middleware('permission:users.view')
            ->name('users.index');

        Route::post('usuarios', [UserController::class, 'store'])
            ->middleware('permission:users.create')
            ->name('users.store');

        Route::put('usuarios/{user}', [UserController::class, 'update'])
            ->middleware('permission:users.update')
            ->name('users.update');

        Route::put('usuarios/{user}/roles', [UserController::class, 'syncRoles'])
            ->middleware('permission:users.update')
            ->name('users.roles.sync');

        Route::delete('usuarios/{user}', [UserController::class, 'destroy'])
            ->middleware('permission:users.delete')
            ->name('users.destroy');

        Route::post('usuarios/{user}/reactivar', [UserController::class, 'reactivate'])
            ->middleware('permission:users.update')
            ->name('users.reactivate');

        Route::get('auditoria', [\App\Http\Controllers\AuditController::class, 'index'])
            ->middleware('permission:audit.view')
            ->name('audit.index');
        Route::get('auditoria/en-vivo', [\App\Http\Controllers\AuditController::class, 'live'])
            ->middleware('permission:audit.view')
            ->name('audit.live');
        Route::get('auditoria/excel', [\App\Http\Controllers\AuditController::class, 'export'])
            ->middleware('permission:audit.view')
            ->name('audit.export');
        Route::post('auditoria/presencia', [\App\Http\Controllers\AuditController::class, 'presence'])
            ->name('audit.presence');
        Route::post('auditoria/sincronizacion', [\App\Http\Controllers\AuditController::class, 'syncReport'])
            ->name('audit.sync');

        Route::get('roles', [RoleController::class, 'index'])
            ->middleware('permission:roles.view')
            ->name('roles.index');

        Route::post('roles', [RoleController::class, 'store'])
            ->middleware('permission:roles.create')
            ->name('roles.store');

        Route::put('roles/{role}', [RoleController::class, 'update'])
            ->middleware('permission:roles.update')
            ->name('roles.update');

        Route::put('roles/{role}/permissions', [RoleController::class, 'syncPermissions'])
            ->middleware('permission:roles.assign')
            ->name('roles.permissions.sync');

        Route::delete('roles/{role}', [RoleController::class, 'destroy'])
            ->middleware('permission:roles.delete')
            ->name('roles.destroy');

        Route::get('pareto', [ParetoController::class, 'index'])
            ->middleware('permission:pareto.view')
            ->name('pareto.index');

        Route::post('pareto/plantillas', [ParetoController::class, 'storeTemplate'])
            ->middleware('permission:pareto.create')
            ->name('pareto.templates.store');

        Route::put('pareto/plantillas/{template}', [ParetoController::class, 'updateTemplate'])
            ->middleware('permission:pareto.update')
            ->name('pareto.templates.update');

        Route::delete('pareto/plantillas/{template}', [ParetoController::class, 'destroyTemplate'])
            ->middleware('permission:pareto.delete')
            ->name('pareto.templates.destroy');

        Route::put('pareto/tipos-vehiculo', [ParetoController::class, 'syncVehicleTypes'])
            ->middleware('permission:pareto.update')
            ->name('pareto.vehicle-types.sync');

        Route::post('pareto', [ParetoController::class, 'store'])
            ->middleware('permission:pareto.create')
            ->name('pareto.store');

        Route::put('pareto/{pareto}', [ParetoController::class, 'update'])
            ->middleware('permission:pareto.update')
            ->name('pareto.update');

        Route::delete('pareto/{pareto}', [ParetoController::class, 'destroy'])
            ->middleware('permission:pareto.delete')
            ->name('pareto.destroy');

        Route::post('pareto/redistribuir', [ParetoController::class, 'redistribute'])
            ->middleware('permission:pareto.update')
            ->name('pareto.redistribute');

        Route::get('periodos', [PeriodController::class, 'index'])
            ->middleware('permission:periods.view')
            ->name('periods.index');

        Route::post('periodos', [PeriodController::class, 'store'])
            ->middleware('permission:periods.create')
            ->name('periods.store');

        Route::put('periodos/{period}', [PeriodController::class, 'update'])
            ->middleware('permission:periods.update')
            ->name('periods.update');

        Route::delete('periodos/{period}', [PeriodController::class, 'destroy'])
            ->middleware('permission:periods.delete')
            ->name('periods.destroy');

        Route::get('lugares', [PlaceController::class, 'index'])
            ->middleware('permission:places.view')
            ->name('places.index');

        Route::post('sedes', [PlaceController::class, 'storeSite'])
            ->middleware('permission:places.create')
            ->name('sites.store');

        Route::put('sedes/{site}', [PlaceController::class, 'updateSite'])
            ->middleware('permission:places.update')
            ->whereNumber('site')
            ->name('sites.update');

        Route::delete('sedes/{site}', [PlaceController::class, 'destroySite'])
            ->middleware('permission:places.delete')
            ->whereNumber('site')
            ->name('sites.destroy');

        Route::post('lugares', [PlaceController::class, 'store'])
            ->middleware('permission:places.create')
            ->name('places.store');

        Route::put('lugares/{place}', [PlaceController::class, 'update'])
            ->middleware('permission:places.update')
            ->name('places.update');

        Route::delete('lugares/{place}', [PlaceController::class, 'destroy'])
            ->middleware('permission:places.delete')
            ->name('places.destroy');

        Route::get('unidades', [UnitController::class, 'index'])
            ->middleware('permission:units.view')
            ->name('units.index');

        Route::post('consultas/ruc', [LookupController::class, 'ruc'])
            ->middleware('permission:units.create|units.update')
            ->name('lookups.ruc');

        Route::post('consultas/dni', [LookupController::class, 'dni'])
            ->middleware('permission:units.create|units.update')
            ->name('lookups.dni');

        Route::get('unidades/exportar', [UnitController::class, 'export'])
            ->middleware('permission:units.view')
            ->name('units.export');

        Route::get('unidades/plantilla', [UnitController::class, 'downloadTemplate'])
            ->middleware('permission:units.create')
            ->name('units.template');

        Route::post('unidades/importar', [UnitController::class, 'import'])
            ->middleware('permission:units.create')
            ->name('units.import');

        Route::get('unidades/importaciones/{unitImport}/archivo', [UnitController::class, 'downloadImport'])
            ->middleware('permission:units.view')
            ->name('units.import-file');

        Route::delete('unidades/importaciones/{unitImport}', [UnitController::class, 'destroyImport'])
            ->middleware('permission:units.create')
            ->name('units.import-destroy');

        Route::post('unidades/tipos-vehiculo', [UnitController::class, 'storeVehicleType'])
            ->middleware('permission:units.create|units.update')
            ->name('units.vehicle-types.store');

        Route::post('unidades/categorias-licencia', [UnitController::class, 'storeLicenseCategory'])
            ->middleware('permission:units.create|units.update')
            ->name('units.license-categories.store');

        Route::post('unidades/tipos-servicio', [UnitController::class, 'storeServiceType'])
            ->middleware('permission:units.create|units.update')
            ->name('units.service-types.store');

        Route::post('unidades/responsables', [UnitController::class, 'storeResponsiblePerson'])
            ->middleware('permission:units.create|units.update')
            ->name('units.responsible-persons.store');

        Route::post('unidades', [UnitController::class, 'store'])
            ->middleware('permission:units.create')
            ->name('units.store');

        Route::put('unidades/{unit}', [UnitController::class, 'update'])
            ->middleware('permission:units.update')
            ->name('units.update');

        Route::delete('unidades/{unit}', [UnitController::class, 'destroy'])
            ->middleware('permission:units.delete')
            ->name('units.destroy');

        Route::get('datos-flota', [FleetDataController::class, 'index'])
            ->middleware('permission:fleet_data.view')
            ->name('fleet-data.index');

        Route::get('datos-flota/rc/plantilla', [FleetDataController::class, 'downloadRcTemplate'])
            ->middleware('permission:fleet_data.import')
            ->name('fleet-data.rc.template');

        Route::get('datos-flota/gps/plantilla', [FleetDataController::class, 'downloadGpsTemplate'])
            ->middleware('permission:fleet_data.import')
            ->name('fleet-data.gps.template');

        Route::get('datos-flota/rc/exportar', [FleetDataController::class, 'exportRc'])
            ->middleware('permission:fleet_data.view')
            ->name('fleet-data.rc.export');

        Route::get('datos-flota/gps/exportar', [FleetDataController::class, 'exportGps'])
            ->middleware('permission:fleet_data.view')
            ->name('fleet-data.gps.export');

        Route::post('datos-flota/rc/importar', [FleetDataController::class, 'importRc'])
            ->middleware('permission:fleet_data.import')
            ->name('fleet-data.rc.import');

        Route::post('datos-flota/gps/importar', [FleetDataController::class, 'importGps'])
            ->middleware('permission:fleet_data.import')
            ->name('fleet-data.gps.import');

        Route::post('unidades/{unit}/documentos', [UnitDocumentController::class, 'store'])
            ->middleware('permission:units.update')
            ->name('units.documents.store');

        Route::get('unidades/{unit}/documentos/{document}/descargar', [UnitDocumentController::class, 'download'])
            ->middleware('permission:units.view')
            ->name('units.documents.download');

        Route::delete('unidades/{unit}/documentos/{document}', [UnitDocumentController::class, 'destroy'])
            ->middleware('permission:units.update')
            ->name('units.documents.destroy');

        Route::get('reporte-flota', FleetComplianceReportController::class)
            ->middleware('permission:fleet_data.view')
            ->name('fleet-compliance.report');

        Route::get('reporte-proveedores', ProviderComplianceReportController::class)
            ->middleware('permission:checklists.view')
            ->name('provider-compliance.report');

        Route::get('reporte-observaciones', ObservationsIndexReportController::class)
            ->middleware('permission:checklists.view')
            ->name('observations-index.report');

        Route::get('tablero-sst', SstBoardController::class)
            ->middleware('permission:checklists.view')
            ->name('sst-board');

        Route::get('tablero-sst/detalle/{item}', [SstBoardController::class, 'itemDetail'])
            ->middleware('permission:checklists.view')
            ->name('sst-board.item-detail');

        Route::get('tablero-sst/detalle/{item}/excel', [SstBoardController::class, 'itemDetailExcel'])
            ->middleware('permission:checklists.view')
            ->name('sst-board.item-detail.excel');

        Route::get('reporte-sst/excel', [SecurityReportController::class, 'excel'])
            ->middleware('permission:checklists.view')
            ->name('checklists.security-report.excel');

        Route::get('reporte-sst/pdf', [SecurityReportController::class, 'pdf'])
            ->middleware('permission:checklists.view')
            ->name('checklists.security-report.pdf');

        Route::get('reporte-sst', SecurityReportController::class)
            ->middleware('permission:checklists.view')
            ->name('checklists.security-report');

        Route::get('reporte-placas', [PlateReportController::class, 'index'])
            ->middleware('permission:checklists.view')
            ->name('plate-report.index');

        Route::post('reporte-placas', [PlateReportController::class, 'search'])
            ->middleware('permission:checklists.view')
            ->name('plate-report.search');

        Route::post('reporte-placas/excel', [PlateReportController::class, 'excel'])
            ->middleware('permission:checklists.view')
            ->name('plate-report.excel');

        Route::get('tablero-conductores/excel', [DriverBoardController::class, 'excel'])
            ->middleware('permission:inductions.view')
            ->name('inductions.board.excel');

        Route::get('tablero-conductores', DriverBoardController::class)
            ->middleware('permission:inductions.view')
            ->name('inductions.board');

        Route::get('consulta-conductores', [DriverInductionReportController::class, 'index'])
            ->middleware('permission:inductions.view')
            ->name('driver-induction-report.index');

        Route::post('consulta-conductores', [DriverInductionReportController::class, 'search'])
            ->middleware('permission:inductions.view')
            ->name('driver-induction-report.search');

        Route::get('consulta-conductores/documento', [DriverInductionReportController::class, 'document'])
            ->middleware('permission:inductions.view')
            ->name('driver-induction-report.document');

        Route::post('consulta-conductores/archivo', [DriverInductionReportController::class, 'archive'])
            ->middleware('permission:inductions.view')
            ->name('driver-induction-report.archive');

        Route::post('consulta-conductores/excel', [DriverInductionReportController::class, 'excel'])
            ->middleware('permission:inductions.view')
            ->name('driver-induction-report.excel');

        Route::post('consulta-conductores/completar', [DriverInductionReportController::class, 'complete'])
            ->middleware('permission:inductions.create')
            ->name('driver-induction-report.complete');

        Route::get('inspecciones/dia', [ChecklistController::class, 'day'])
            ->middleware('permission:checklists.create')
            ->name('checklists.day');

        Route::post('inspecciones/dia', [ChecklistController::class, 'storeDay'])
            ->middleware('permission:checklists.create')
            ->name('checklists.day.store');

        Route::get('inspecciones/paquetes/pendientes', [InspectionBatchController::class, 'pending'])
            ->middleware('permission:checklists.update')
            ->name('inspection-batches.pending');

        Route::get('inspecciones/paquetes/vista', [InspectionBatchController::class, 'preview'])
            ->middleware('permission:checklists.update')
            ->name('inspection-batches.preview');

        Route::post('inspecciones/paquetes', [InspectionBatchController::class, 'store'])
            ->middleware('permission:checklists.update')
            ->name('inspection-batches.store');

        Route::get('calendario-observaciones', [ObservationRemediationController::class, 'index'])
            ->middleware('permission:observation_remediations.view')
            ->name('observation-remediations.index');

        Route::get('calendario-observaciones/exportar', [ObservationRemediationController::class, 'export'])
            ->middleware('permission:observation_remediations.view')
            ->name('observation-remediations.export');

        Route::post('calendario-observaciones/{checklist}/enviar', [ObservationRemediationController::class, 'submit'])
            ->middleware('permission:observation_remediations.submit')
            ->name('observation-remediations.submit');

        Route::post('calendario-observaciones/{checklist}/verificar', [ObservationRemediationController::class, 'verify'])
            ->middleware('permission:observation_remediations.verify')
            ->name('observation-remediations.verify');

        Route::delete('calendario-observaciones/fotos/{photo}', [ObservationRemediationController::class, 'destroyPhoto'])
            ->middleware('permission:observation_remediations.submit')
            ->name('observation-remediations.photos.destroy');

        Route::get('paquetes-inspeccion', [InspectionBatchController::class, 'index'])
            ->middleware('permission:checklists.view')
            ->name('inspection-batches.index');

        Route::get('paquetes-inspeccion/{batch}', [InspectionBatchController::class, 'show'])
            ->middleware('permission:checklists.view')
            ->name('inspection-batches.show');

        Route::post('paquetes-inspeccion/{batch}/firmar', [InspectionBatchController::class, 'sign'])
            ->middleware('permission:consolidations.respond')
            ->name('inspection-batches.sign');

        Route::get('paquetes-inspeccion/{batch}/excel', [InspectionBatchController::class, 'export'])
            ->middleware('permission:checklists.view')
            ->name('inspection-batches.export');

        Route::get('paquetes-inspeccion/{batch}/pdf', [InspectionBatchController::class, 'pdf'])
            ->middleware('permission:checklists.view')
            ->name('inspection-batches.pdf');

        Route::get('inspecciones', [ChecklistController::class, 'index'])
            ->middleware('permission:checklists.view')
            ->name('checklists.index');

        Route::get('inspecciones/exportar', [ChecklistController::class, 'export'])
            ->middleware('permission:checklists.view')
            ->name('checklists.export');

        Route::post('inspecciones', [ChecklistController::class, 'store'])
            ->middleware('permission:checklists.create')
            ->name('checklists.store');

        Route::get('inspecciones/{checklist}/editar', [ChecklistController::class, 'edit'])
            ->middleware('permission:checklists.update')
            ->name('checklists.edit');

        // Alias: algunos clientes / redirecciones llegan con PUT a /editar.
        Route::match(['put', 'patch'], 'inspecciones/{checklist}/editar', [ChecklistController::class, 'update'])
            ->middleware('permission:checklists.update')
            ->name('checklists.update.edit-alias');

        Route::match(['put', 'patch'], 'inspecciones/{checklist}', [ChecklistController::class, 'update'])
            ->middleware('permission:checklists.update')
            ->name('checklists.update');

        Route::post('inspecciones/{checklist}/traspasar', [ChecklistController::class, 'transfer'])
            ->middleware('permission:checklists.transfer')
            ->name('checklists.transfer');

        Route::post('inspecciones/{checklist}/solicitar-edicion', [ChecklistController::class, 'requestEdit'])
            ->middleware('permission:checklists.update')
            ->name('checklists.request-edit');

        Route::post('inspecciones/solicitudes/{editRequest}/aprobar', [ChecklistController::class, 'approveEdit'])
            ->middleware('permission:checklists.authorize_edit')
            ->name('checklists.approve-edit');

        Route::post('inspecciones/solicitudes/{editRequest}/rechazar', [ChecklistController::class, 'rejectEdit'])
            ->middleware('permission:checklists.authorize_edit')
            ->name('checklists.reject-edit');

        Route::post('inspecciones/{checklist}/fotos', [ChecklistController::class, 'storePhoto'])
            ->middleware('permission:checklists.update')
            ->name('checklists.photos.store');

        Route::delete('inspecciones/{checklist}/fotos/{photo}', [ChecklistController::class, 'destroyPhoto'])
            ->middleware('permission:checklists.update')
            ->name('checklists.photos.destroy');

        Route::get('inspecciones/{checklist}/pdf', [ChecklistController::class, 'pdf'])
            ->middleware('permission:checklists.view')
            ->name('checklists.pdf');

        Route::post('inspecciones/{checklist}/enviar-coordinador', [ChecklistController::class, 'sendToCoordinator'])
            ->middleware('permission:checklists.update')
            ->name('checklists.send-to-coordinator');

        Route::delete('inspecciones/{checklist}', [ChecklistController::class, 'destroy'])
            ->middleware('permission:checklists.delete')
            ->name('checklists.destroy');

        Route::get('consolidados', [ConsolidationController::class, 'index'])
            ->middleware('permission:consolidations.view')
            ->name('consolidations.index');

        Route::get('consolidados/{checklist}', [ConsolidationController::class, 'show'])
            ->middleware('permission:consolidations.view')
            ->name('consolidations.show');

        Route::post('consolidados/{checklist}/responder', [ConsolidationController::class, 'respond'])
            ->middleware('permission:consolidations.respond')
            ->name('consolidations.respond');

        Route::get('lista-negra-conductores', [DriverBlacklistController::class, 'index'])
            ->middleware('permission:driver_blacklists.view')
            ->name('driver-blacklists.index');

        Route::post('lista-negra-conductores', [DriverBlacklistController::class, 'store'])
            ->middleware('permission:driver_blacklists.create')
            ->name('driver-blacklists.store');

        Route::post('lista-negra-conductores/{entry}/levantar', [DriverBlacklistController::class, 'lift'])
            ->middleware('permission:driver_blacklists.update')
            ->name('driver-blacklists.lift');

        Route::get('alcoholimetro', [AlcoholTestController::class, 'index'])
            ->middleware('permission:alcoholtests.view')
            ->name('alcohol-tests.index');

        Route::post('alcoholimetro', [AlcoholTestController::class, 'storePackage'])
            ->middleware('permission:alcoholtests.create')
            ->name('alcohol-tests.packages.store');

        Route::get('alcoholimetro/tests/{test}', [AlcoholTestController::class, 'showTest'])
            ->middleware('permission:alcoholtests.view')
            ->name('alcohol-tests.tests.show');

        Route::post('alcoholimetro/tests/{test}/responder', [AlcoholTestController::class, 'respond'])
            ->middleware('permission:alcoholtests.respond')
            ->name('alcohol-tests.respond');

        Route::get('alcoholimetro/tests/{test}/pdf', [AlcoholTestController::class, 'testPdf'])
            ->middleware('permission:alcoholtests.view')
            ->name('alcohol-tests.tests.pdf');

        Route::get('alcoholimetro/{alcoholimetro}', [AlcoholTestController::class, 'show'])
            ->middleware('permission:alcoholtests.view')
            ->whereNumber('alcoholimetro')
            ->name('alcohol-tests.show');

        Route::post('alcoholimetro/{alcoholimetro}/tests', [AlcoholTestController::class, 'storeTest'])
            ->middleware('permission:alcoholtests.create')
            ->whereNumber('alcoholimetro')
            ->name('alcohol-tests.tests.store');

        Route::post('alcoholimetro/{alcoholimetro}/enviar-coordinadores', [AlcoholTestController::class, 'sendToCoordinators'])
            ->middleware('permission:alcoholtests.create')
            ->whereNumber('alcoholimetro')
            ->name('alcohol-tests.packages.send');

        Route::post('alcoholimetro/{alcoholimetro}/cerrar', [AlcoholTestController::class, 'closePackage'])
            ->middleware('permission:alcoholtests.create')
            ->whereNumber('alcoholimetro')
            ->name('alcohol-tests.packages.close');

        Route::delete('alcoholimetro/{alcoholimetro}', [AlcoholTestController::class, 'destroyPackage'])
            ->middleware('permission:alcoholtests.create')
            ->whereNumber('alcoholimetro')
            ->name('alcohol-tests.packages.destroy');

        Route::get('alcoholimetro/{alcoholimetro}/pdf', [AlcoholTestController::class, 'packagePdf'])
            ->middleware('permission:alcoholtests.view')
            ->whereNumber('alcoholimetro')
            ->name('alcohol-tests.packages.pdf');

        Route::get('certificados', [CertificateTemplateController::class, 'index'])
            ->middleware('permission:certificates.view')
            ->name('inductions.certificates.index');

        Route::get('certificados/plantillas/nueva', [CertificateTemplateController::class, 'create'])
            ->middleware('permission:certificates.create')
            ->name('inductions.certificates.create');

        Route::post('certificados/plantillas', [CertificateTemplateController::class, 'store'])
            ->middleware('permission:certificates.create')
            ->name('inductions.certificates.store');

        Route::get('certificados/plantillas/{template}', [CertificateTemplateController::class, 'edit'])
            ->middleware('permission:certificates.view')
            ->name('inductions.certificates.edit');

        Route::put('certificados/plantillas/{template}', [CertificateTemplateController::class, 'update'])
            ->middleware('permission:certificates.update')
            ->name('inductions.certificates.update');

        Route::delete('certificados/plantillas/{template}', [CertificateTemplateController::class, 'destroy'])
            ->middleware('permission:certificates.delete')
            ->name('inductions.certificates.destroy');

        Route::post('certificados/plantillas/{template}/emitir', [CertificateTemplateController::class, 'issue'])
            ->middleware('permission:certificates.create')
            ->name('inductions.certificates.issue');

        Route::post('certificados/plantillas/{template}/enviar', [CertificateTemplateController::class, 'emailDrivers'])
            ->middleware('permission:certificates.create')
            ->name('inductions.certificates.email');

        Route::get('certificados/plantillas/{template}/previsualizar', [CertificateTemplateController::class, 'preview'])
            ->middleware('permission:certificates.view')
            ->name('inductions.certificates.preview');

        Route::get('certificados/{certificate}/pdf', [CertificateTemplateController::class, 'pdf'])
            ->middleware('permission:certificates.view')
            ->name('inductions.certificates.pdf');

        Route::get('inducciones', [InductionController::class, 'index'])
            ->middleware('permission:inductions.view')
            ->name('inductions.index');

        Route::get('inducciones/cierre-rapido', [InductionQuickCompleteController::class, 'index'])
            ->middleware('permission:inductions.quick_complete')
            ->name('inductions.quick-complete');

        Route::post('inducciones/cierre-rapido', [InductionQuickCompleteController::class, 'store'])
            ->middleware('permission:inductions.quick_complete')
            ->name('inductions.quick-complete.store');

        Route::post('inducciones/tipos', [InductionController::class, 'storeType'])
            ->middleware('permission:inductions.create')
            ->name('inductions.types.store');

        Route::put('inducciones/tipos/{type}', [InductionController::class, 'updateType'])
            ->middleware('permission:inductions.update')
            ->name('inductions.types.update');

        Route::delete('inducciones/tipos/{type}', [InductionController::class, 'destroyType'])
            ->middleware('permission:inductions.delete')
            ->name('inductions.types.destroy');

        Route::get('inducciones/tipos/{type}', [InductionController::class, 'packages'])
            ->middleware('permission:inductions.view')
            ->name('inductions.packages');

        Route::get('inducciones/exportar', [InductionController::class, 'export'])
            ->middleware('permission:inductions.view')
            ->name('inductions.export');

        Route::put('inducciones/formatos', [InductionController::class, 'updateFormats'])
            ->middleware('permission:inductions.update')
            ->name('inductions.formats.update');

        Route::post('inducciones', [InductionController::class, 'store'])
            ->middleware('permission:inductions.create')
            ->name('inductions.store');

        Route::post('inducciones/{induction}/copiar', [InductionController::class, 'duplicate'])
            ->middleware('permission:inductions.duplicate')
            ->name('inductions.duplicate');

        Route::get('inducciones/{induction}', [InductionController::class, 'show'])
            ->middleware('permission:inductions.view')
            ->name('inductions.show');

        Route::put('inducciones/{induction}', [InductionController::class, 'update'])
            ->middleware('permission:inductions.update')
            ->name('inductions.update');

        Route::patch('inducciones/{induction}/estado', [InductionController::class, 'updateStatus'])
            ->middleware('permission:inductions.update')
            ->name('inductions.status');

        Route::delete('inducciones/{induction}', [InductionController::class, 'destroy'])
            ->middleware('permission:inductions.delete')
            ->name('inductions.destroy');

        Route::post('inducciones/{induction}/asistentes', [InductionController::class, 'pullAttendees'])
            ->middleware('permission:inductions.update')
            ->name('inductions.attendees.pull');

        Route::post('inducciones/{induction}/reglamentos', [InductionController::class, 'storeRegulations'])
            ->middleware('permission:inductions.update')
            ->name('inductions.regulations.store');

        Route::post('inducciones/{induction}/reglamentos/enviar', [InductionController::class, 'sendRegulations'])
            ->middleware('permission:inductions.update')
            ->name('inductions.regulations.send');

        Route::delete('inducciones/{induction}/reglamentos/{regulation}', [InductionController::class, 'destroyRegulation'])
            ->middleware('permission:inductions.update')
            ->name('inductions.regulations.destroy');

        Route::patch('inducciones/{induction}/asistentes/{attendee}', [InductionController::class, 'updateAttendee'])
            ->middleware('permission:inductions.update')
            ->name('inductions.attendees.update');

        Route::patch('inducciones/{induction}/asistentes-estado', [InductionController::class, 'bulkUpdateAttendeeStatus'])
            ->middleware('permission:inductions.update')
            ->name('inductions.attendees.bulk-status');

        Route::post('inducciones/{induction}/asistentes/{attendee}/firma', [InductionController::class, 'signAttendee'])
            ->middleware('permission:inductions.update')
            ->name('inductions.attendees.sign');

        Route::post('inducciones/{induction}/firma-expositor', [InductionController::class, 'signSpeaker'])
            ->middleware('permission:inductions.update')
            ->name('inductions.speaker.sign');

        Route::post('inducciones/{induction}/foto-verificacion', [InductionController::class, 'storeVerificationPhoto'])
            ->middleware('permission:inductions.update')
            ->name('inductions.verification-photo');

        Route::delete('inducciones/{induction}/foto-verificacion', [InductionController::class, 'destroyVerificationPhoto'])
            ->middleware('permission:inductions.update')
            ->name('inductions.verification-photo.destroy');

        Route::get('inducciones/{induction}/pdf', [InductionController::class, 'pdf'])
            ->middleware('permission:inductions.view')
            ->name('inductions.pdf');

        Route::delete('inducciones/{induction}/asistentes/{attendee}', [InductionController::class, 'destroyAttendee'])
            ->middleware('permission:inductions.update')
            ->name('inductions.attendees.destroy');
    });
});
