<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** @var list<array{n:int, modulo:string, titulo:string, detalle:string, tipo:string, costo:float, notas?:string}> */
$items = [
    [
        'n' => 1,
        'modulo' => 'Calendario de observaciones',
        'titulo' => 'Filtros por estado (desaprobado / aprobado con observaciones)',
        'detalle' => 'Filtros en el calendario de levantamientos para ver solo desaprobados, aprobados con observaciones y estados relacionados, alineados al flujo operativo del coordinador e inspector.',
        'tipo' => 'Mejora',
        'costo' => 55.00,
    ],
    [
        'n' => 2,
        'modulo' => 'Calendario de observaciones',
        'titulo' => 'Validación de cierre en verde',
        'detalle' => 'Ajuste de reglas: el indicador verde / aprobación no se muestra como válido hasta que las observaciones requeridas estén verificadas; evita falsos positivos de cumplimiento.',
        'tipo' => 'Mejora',
        'costo' => 50.00,
    ],
    [
        'n' => 3,
        'modulo' => 'Unidades / reportes',
        'titulo' => 'Reporte de unidades sin inspección',
        'detalle' => 'Vista o indicadores de unidades que aún no tienen inspección en el periodo; apoya seguimiento de cobertura de flota.',
        'tipo' => 'Nuevo',
        'costo' => 60.00,
    ],
    [
        'n' => 4,
        'modulo' => 'Calendario de observaciones',
        'titulo' => 'Antigüedad de observaciones en 3 vistas',
        'detalle' => 'Campo pending_days / pending_label (desde la fecha de inspección) calculado en ObservationCalendar y mostrado en: (1) vista Calendario — panel del día al elegir una fecha; (2) vista Lista (obs. / desap.) — columna «Sin levantar» con chip semáforo (0–2 / 3–6 / 7+ días); (3) exportación Excel del calendario — columnas de etiqueta y días. No aplica a aprobados puros.',
        'tipo' => 'Nuevo',
        'costo' => 65.00,
        'notas' => 'Backend: pendingLift() · Excel: ObservationListExcel',
    ],
    [
        'n' => 5,
        'modulo' => 'Levantamiento de observaciones',
        'titulo' => 'Check del inspector con posibilidad de desaprobar',
        'detalle' => 'Los inspectores pueden marcar verificación parcial (check) en levantamientos y el flujo sigue permitiendo desaprobación cuando corresponde; permisos y UI diferenciados por rol.',
        'tipo' => 'Mejora',
        'costo' => 65.00,
    ],
    [
        'n' => 6,
        'modulo' => 'Levantamiento de observaciones',
        'titulo' => 'Reenvío por coordinador en estado enviado',
        'detalle' => 'El coordinador puede reenviar observaciones mientras están en estado submitted; registro de eventos (enviado / reenviado) con fecha y hora; inspector con recorded_at en verificación.',
        'tipo' => 'Mejora',
        'costo' => 50.00,
    ],
    [
        'n' => 7,
        'modulo' => 'Levantamiento de observaciones',
        'titulo' => 'Rondas ilimitadas e historial',
        'detalle' => 'Soporte de múltiples rondas de subsanación y historial completo en listado y detalle; tabla rediseñada con chips y detalle al hacer clic.',
        'tipo' => 'Mejora',
        'costo' => 70.00,
    ],
    [
        'n' => 8,
        'modulo' => 'Inspecciones',
        'titulo' => 'Carga de más inspecciones / observaciones en el mismo flujo',
        'detalle' => 'Ampliación del flujo para registrar inspecciones adicionales y más líneas de observación cuando ya existe una observación abierta, sin perder trazabilidad.',
        'tipo' => 'Mejora',
        'costo' => 55.00,
    ],
    [
        'n' => 9,
        'modulo' => 'Inspecciones',
        'titulo' => 'Traslado de evidencias a 2.ª inspección',
        'detalle' => 'Las fotos y evidencias asociadas pueden continuar en segunda inspección (u otras pasadas) según reglas de pass; coherencia entre rondas.',
        'tipo' => 'Mejora',
        'costo' => 60.00,
    ],
    [
        'n' => 10,
        'modulo' => 'Tablero SST',
        'titulo' => 'Reporte solo ítems activos (sin % cumplimiento)',
        'detalle' => 'El reporte SST toma únicamente ítems activos del checklist; se retira el peso de cumplimiento agregado que distorsionaba la lectura operativa.',
        'tipo' => 'Corrección',
        'costo' => 55.00,
    ],
    [
        'n' => 11,
        'modulo' => 'Auditoría',
        'titulo' => 'Módulo de auditoría (actividad, usuarios, mapa)',
        'detalle' => 'Nuevo módulo: bitácora de acciones, usuarios activos, jornada, mapa de ubicaciones, resumen por módulo, filtros por fecha y exportación Excel de actividad.',
        'tipo' => 'Nuevo',
        'costo' => 120.00,
    ],
    [
        'n' => 12,
        'modulo' => 'Reportes / consolidados',
        'titulo' => 'Reportes capacitaciones, inducciones y base',
        'detalle' => 'Mejoras y unificación en reportes de capacitaciones, inducciones y reporte en base; filtros de rango de fechas y salidas acordes a operación.',
        'tipo' => 'Mejora',
        'costo' => 55.00,
    ],
    [
        'n' => 13,
        'modulo' => 'Reportes',
        'titulo' => 'Reporte aprobados y desaprobados',
        'detalle' => 'Reporte consolidado de aprobados / desaprobados con filtros de periodo y segmentación por plantilla o estado.',
        'tipo' => 'Mejora',
        'costo' => 50.00,
    ],
    [
        'n' => 14,
        'modulo' => 'Reportes',
        'titulo' => 'Descarga Excel en reportes',
        'detalle' => 'Botones y rutas de exportación Excel en módulos de reportes (inspecciones, consolidados, seguridad según alcance).',
        'tipo' => 'Mejora',
        'costo' => 45.00,
    ],
    [
        'n' => 15,
        'modulo' => 'Reportes PDF',
        'titulo' => 'Límite de volumen en PDF consolidado',
        'detalle' => 'Protección ante exportaciones masivas (~1200 inspecciones / ~400 inducciones) con mensaje claro y alternativa de acotar fechas o correo.',
        'tipo' => 'Nuevo',
        'costo' => 50.00,
    ],
    [
        'n' => 16,
        'modulo' => 'Inspecciones',
        'titulo' => 'Export Excel con límite y mensajes',
        'detalle' => 'Tope de filas por archivo (700), aviso en modal y página de error en español si el volumen tumba el servidor; evita pantalla genérica del navegador.',
        'tipo' => 'Nuevo',
        'costo' => 50.00,
    ],
    [
        'n' => 17,
        'modulo' => 'Unidades',
        'titulo' => 'Importación Excel y cruce de reconciliación',
        'detalle' => 'Pestaña cruce Excel, sincronización de presencia importada y corrección cuando el lote no tiene unidades.',
        'tipo' => 'Mejora',
        'costo' => 65.00,
    ],
    [
        'n' => 18,
        'modulo' => 'Unidades',
        'titulo' => 'Eliminar última carga de importación',
        'detalle' => 'Acción para revertir la importación más reciente por periodo/alcance desde Archivos de unidades.',
        'tipo' => 'Nuevo',
        'costo' => 45.00,
    ],
    [
        'n' => 19,
        'modulo' => 'Unidades',
        'titulo' => 'KPIs dinámicos en cabecera',
        'detalle' => 'Ocho indicadores en hero filtrados según criterios activos del listado (con/sin inspección, etc.).',
        'tipo' => 'Mejora',
        'costo' => 50.00,
    ],
    [
        'n' => 20,
        'modulo' => 'Integraciones',
        'titulo' => 'Integración de cuotas',
        'detalle' => 'Ajustes de integración o registro de cuotas según requerimiento operativo del cliente (datos de flota / periodo).',
        'tipo' => 'Mejora',
        'costo' => 55.00,
    ],
    [
        'n' => 21,
        'modulo' => 'Inspecciones / paquetes',
        'titulo' => 'Seguimiento de días sin inspección y firmas',
        'detalle' => 'Metadatos de última inspección, días transcurridos; validación de firma del conductor en flujo de inspección / paquetes.',
        'tipo' => 'Mejora',
        'costo' => 50.00,
    ],
    [
        'n' => 22,
        'modulo' => 'Documentos / vencimientos',
        'titulo' => 'Alertas por vencer (fecha y hora)',
        'detalle' => 'Alertas cuando licencias, SOAT, ITV u otros documentos están por vencer; tema visual aprobado/desaprobado en listados.',
        'tipo' => 'Mejora',
        'costo' => 55.00,
    ],
    [
        'n' => 23,
        'modulo' => 'Inspecciones UI',
        'titulo' => 'Simplificación de formulario (acordeón)',
        'detalle' => 'Retiro o reorganización del acordeón en edición de inspecciones para flujo más lineal; corrección de ítems y subida de evidencias.',
        'tipo' => 'Mejora',
        'costo' => 45.00,
    ],
    [
        'n' => 24,
        'modulo' => 'Inspecciones',
        'titulo' => 'Edición condicionada y permisos',
        'detalle' => 'Editar solo cuando el estado lo permite; solicitudes de edición con aprobación; huella y firma del conductor en validación.',
        'tipo' => 'Mejora',
        'costo' => 60.00,
    ],
    [
        'n' => 25,
        'modulo' => 'Inspecciones',
        'titulo' => 'Modal y check de ítems en inspección',
        'detalle' => 'Modales de confirmación y marcado de ítems en checklist; conteo de inspecciones por usuario o periodo en panel.',
        'tipo' => 'Mejora',
        'costo' => 45.00,
    ],
    [
        'n' => 26,
        'modulo' => 'Calendario / notificaciones',
        'titulo' => 'Calendario de observaciones y notificaciones',
        'detalle' => 'Vista calendario, listado de observaciones, evidencias fotográficas y mejoras en notificaciones del flujo de levantamiento.',
        'tipo' => 'Nuevo',
        'costo' => 85.00,
    ],
    [
        'n' => 27,
        'modulo' => 'UX global',
        'titulo' => 'Unificación de términos y vistas de creación',
        'detalle' => 'Unificar nomenclatura entre pantallas; vistas de creación alineadas al diseño de plataforma; campos adicionales en formularios.',
        'tipo' => 'Mejora',
        'costo' => 40.00,
    ],
    [
        'n' => 28,
        'modulo' => 'Sistema',
        'titulo' => 'Páginas de error y mensajes en español',
        'detalle' => 'Errores 401–503 con diseño Agrovisión (tema flota/carretera); mensajes en español sin textos técnicos de Laravel en pantalla.',
        'tipo' => 'Mejora',
        'costo' => 50.00,
    ],
    [
        'n' => 29,
        'modulo' => 'Permisos',
        'titulo' => 'Permisos en levantamiento de observaciones',
        'detalle' => 'Solo coordinador con observation_remediations.submit puede enviar; inspector solo verifica; flags can_submit en calendario y UI.',
        'tipo' => 'Mejora',
        'costo' => 45.00,
    ],
    [
        'n' => 30,
        'modulo' => 'Levantamiento',
        'titulo' => 'Cierre de modal y UX al enviar',
        'detalle' => 'El modal de levantamiento se cierra al enviar con éxito; reducción de fricción en campo.',
        'tipo' => 'Corrección',
        'costo' => 35.00,
    ],
    [
        'n' => 31,
        'modulo' => 'Calendario de observaciones',
        'titulo' => 'Filtros sede, proveedor y responsable TDP',
        'detalle' => 'Combos de sede, proveedor (SearchableCombobox) y responsable en calendario/lista; persisten en URL y export Excel.',
        'tipo' => 'Mejora',
        'costo' => 50.00,
    ],
    [
        'n' => 32,
        'modulo' => 'Calendario de observaciones',
        'titulo' => 'Exportación Excel del calendario',
        'detalle' => 'Ruta calendario-observaciones/exportar con mismos filtros (mes, estado, sede, etc.) e incluye días sin levantar.',
        'tipo' => 'Mejora',
        'costo' => 45.00,
    ],
    [
        'n' => 33,
        'modulo' => 'Calendario de observaciones',
        'titulo' => 'Buzón en header (observation inbox)',
        'detalle' => 'Dropdown en cabecera con pendientes de verificar/rechazados; recarga cada 15 s y toast al llegar mensajes nuevos.',
        'tipo' => 'Nuevo',
        'costo' => 55.00,
    ],
    [
        'n' => 34,
        'modulo' => 'Calendario de observaciones',
        'titulo' => 'Modal de detalle con evidencias y rondas',
        'detalle' => 'RemediationDetailModal: ítems NO, fotos por respuesta, historial de eventos (enviado, reenviado, verificado) con recorded_at.',
        'tipo' => 'Mejora',
        'costo' => 60.00,
    ],
    [
        'n' => 35,
        'modulo' => 'Reportes',
        'titulo' => 'Reporte índice de observaciones',
        'detalle' => 'Módulo reporte-observaciones con gráficos y listado para seguimiento agregado de observaciones en flota.',
        'tipo' => 'Nuevo',
        'costo' => 65.00,
    ],
    [
        'n' => 36,
        'modulo' => 'Reportes',
        'titulo' => 'Reporte de placas',
        'detalle' => 'Consulta por placa con historial de inspecciones, estado de subsanación y exportación Excel.',
        'tipo' => 'Mejora',
        'costo' => 55.00,
    ],
    [
        'n' => 37,
        'modulo' => 'Reportes',
        'titulo' => 'Cumplimiento de flota y proveedores',
        'detalle' => 'Reportes reporte-flota y reporte-proveedores con barras y filtros de periodo.',
        'tipo' => 'Mejora',
        'costo' => 50.00,
    ],
    [
        'n' => 38,
        'modulo' => 'Conductores',
        'titulo' => 'Tablero de conductores',
        'detalle' => 'Vista tablero-conductores con métricas operativas y descarga Excel.',
        'tipo' => 'Mejora',
        'costo' => 55.00,
    ],
    [
        'n' => 39,
        'modulo' => 'Inducciones',
        'titulo' => 'Consulta de conductores y archivo ZIP',
        'detalle' => 'Consulta conductores por búsqueda, documentos, completar inducción, Excel y archivo consolidado.',
        'tipo' => 'Mejora',
        'costo' => 60.00,
    ],
    [
        'n' => 40,
        'modulo' => 'Conductores',
        'titulo' => 'Lista negra de conductores',
        'detalle' => 'Alta, listado, levantamiento de restricción y modal de registro con búsqueda.',
        'tipo' => 'Mejora',
        'costo' => 50.00,
    ],
    [
        'n' => 41,
        'modulo' => 'Inspecciones',
        'titulo' => 'Paquetes de inspección (lotes)',
        'detalle' => 'Crear paquetes, vista previa, firma coordinador, PDF y Excel por lote; enlace desde inspección.',
        'tipo' => 'Nuevo',
        'costo' => 85.00,
    ],
    [
        'n' => 42,
        'modulo' => 'Inspecciones',
        'titulo' => 'Inspección por día (múltiples placas)',
        'detalle' => 'Endpoint inspecciones/dia para armar jornada con varias unidades del mismo coordinador.',
        'tipo' => 'Mejora',
        'costo' => 55.00,
    ],
    [
        'n' => 43,
        'modulo' => 'Inspecciones',
        'titulo' => 'Solicitudes de edición con aprobación',
        'detalle' => 'Flujo solicitar-edición / aprobar / rechazar; bandeja inspection-edit-approvals en UI.',
        'tipo' => 'Mejora',
        'costo' => 50.00,
    ],
    [
        'n' => 44,
        'modulo' => 'Inspecciones',
        'titulo' => 'Traspaso de inspección entre unidades',
        'detalle' => 'Acción traspasar con registro de movimiento entre placas del periodo.',
        'tipo' => 'Mejora',
        'costo' => 45.00,
    ],
    [
        'n' => 45,
        'modulo' => 'Inspecciones',
        'titulo' => 'Modo offline y cola de sincronización',
        'detalle' => 'Borradores en IndexedDB, banner offline, sync al volver red; captura de checklist sin conexión.',
        'tipo' => 'Nuevo',
        'costo' => 95.00,
    ],
    [
        'n' => 46,
        'modulo' => 'Biometría',
        'titulo' => 'Huella y firma del conductor',
        'detalle' => 'FingerprintCameraCapture + SignaturePad; padrón driver_biometrics para reutilizar en inducciones/inspecciones.',
        'tipo' => 'Mejora',
        'costo' => 70.00,
    ],
    [
        'n' => 47,
        'modulo' => 'Pareto',
        'titulo' => 'Plantillas e ítems Pareto',
        'detalle' => 'Gestión de plantillas, pesos, redistribución y sincronización con checklist activo.',
        'tipo' => 'Mejora',
        'costo' => 55.00,
    ],
    [
        'n' => 48,
        'modulo' => 'Tablero SST',
        'titulo' => 'Detalle por ítem con gráficos y Excel',
        'detalle' => 'tablero-sst/detalle/{item} con charts, modal de unidades y export Excel por ítem.',
        'tipo' => 'Mejora',
        'costo' => 60.00,
    ],
    [
        'n' => 49,
        'modulo' => 'Reporte SST / seguridad',
        'titulo' => 'Reporte seguridad Excel y PDF',
        'detalle' => 'reporte-sst con vistas, export Excel coloreado y PDF con límites de volumen.',
        'tipo' => 'Mejora',
        'costo' => 55.00,
    ],
    [
        'n' => 50,
        'modulo' => 'Consolidados',
        'titulo' => 'Bandeja de respuesta a consolidados',
        'detalle' => 'Listado consolidados y flujo responder por checklist vinculado.',
        'tipo' => 'Mejora',
        'costo' => 50.00,
    ],
    [
        'n' => 51,
        'modulo' => 'Datos flota',
        'titulo' => 'Importación/export RC y GPS',
        'detalle' => 'Plantillas, import y export de datos RC/GPS; KPI días desde última carga.',
        'tipo' => 'Mejora',
        'costo' => 55.00,
    ],
    [
        'n' => 52,
        'modulo' => 'Unidades',
        'titulo' => 'Documentos por unidad y vencimientos',
        'detalle' => 'Carga de documentos, progreso de carpeta, descarga y alertas de vigencia en tabla.',
        'tipo' => 'Mejora',
        'costo' => 50.00,
    ],
    [
        'n' => 53,
        'modulo' => 'Unidades',
        'titulo' => 'Consultas RUC y DNI',
        'detalle' => 'Endpoints consultas/ruc y consultas/dni en formularios de unidades.',
        'tipo' => 'Mejora',
        'costo' => 40.00,
    ],
    [
        'n' => 54,
        'modulo' => 'Alcoholímetro',
        'titulo' => 'Paquetes y pruebas de alcohol',
        'detalle' => 'Gestión de paquetes alcoholímetro, registro de tests y modal de respuesta.',
        'tipo' => 'Mejora',
        'costo' => 55.00,
    ],
    [
        'n' => 55,
        'modulo' => 'Inducciones',
        'titulo' => 'Asistencia, formatos y correo',
        'detalle' => 'Catálogo de tipos, asistencia en vivo, paneles de correo y certificación asociada.',
        'tipo' => 'Mejora',
        'costo' => 60.00,
    ],
    [
        'n' => 56,
        'modulo' => 'Certificados',
        'titulo' => 'Plantillas PDF con QR público',
        'detalle' => 'Generación PDF, verificación pública por token y descarga masiva ZIP.',
        'tipo' => 'Mejora',
        'costo' => 65.00,
    ],
    [
        'n' => 57,
        'modulo' => 'Notificaciones',
        'titulo' => 'Push web en levantamientos',
        'detalle' => 'PushNotificationService y suscripción push; avisos tag por checklist/pass.',
        'tipo' => 'Nuevo',
        'costo' => 55.00,
    ],
    [
        'n' => 58,
        'modulo' => 'Auditoría',
        'titulo' => 'Jornada, mapa y reporte de sincronización offline',
        'detalle' => 'Pestañas jornada y mapa con pings GPS; endpoint sincronizacion para reportar fallos de cola offline.',
        'tipo' => 'Mejora',
        'costo' => 55.00,
    ],
    [
        'n' => 59,
        'modulo' => 'Dashboard',
        'titulo' => 'Panel con gráficos y semáforos',
        'detalle' => 'KPIs, donut/bar charts, alertas y comparativas en dashboard tenant.',
        'tipo' => 'Mejora',
        'costo' => 50.00,
    ],
    [
        'n' => 60,
        'modulo' => 'Reportes empresa',
        'titulo' => 'Pestaña cuotas en consolidados dueño',
        'detalle' => 'Integración de cuotas en reportes de empresa / consolidado multi-tab.',
        'tipo' => 'Mejora',
        'costo' => 55.00,
    ],
    [
        'n' => 61,
        'modulo' => 'Plataforma',
        'titulo' => 'Shell, hero y chips de filtros',
        'detalle' => 'PlatformPageShell, PlatformHero, FilterChips y DateRangeFilter reutilizables en módulos.',
        'tipo' => 'Mejora',
        'costo' => 45.00,
    ],
    [
        'n' => 62,
        'modulo' => 'Seguridad / acceso',
        'titulo' => 'Passkeys y modo soporte (impersonación)',
        'detalle' => 'Login con passkeys; impersonate/salir para soporte en tenant cliente.',
        'tipo' => 'Mejora',
        'costo' => 60.00,
    ],
    [
        'n' => 63,
        'modulo' => 'Roles y permisos',
        'titulo' => 'Catálogo de permisos por módulo',
        'detalle' => 'PermissionCatalog, roles granulares (checklists, audit.view, observation_remediations, etc.).',
        'tipo' => 'Mejora',
        'costo' => 50.00,
    ],
    [
        'n' => 64,
        'modulo' => 'Multi-tenant',
        'titulo' => 'Tenancy por dominio y módulos',
        'detalle' => 'IdentifyTenantByDomain, TenantModules y almacenamiento public/tenants/{id}.',
        'tipo' => 'Infraestructura',
        'costo' => 70.00,
    ],
    [
        'n' => 65,
        'modulo' => 'Trazabilidad',
        'titulo' => 'ActivityLogger en acciones críticas',
        'detalle' => 'Registro de login/logout y cambios en auditoría vía ActivityLogger y activity_logs.',
        'tipo' => 'Mejora',
        'costo' => 45.00,
    ],
];

foreach ($items as $i => &$row) {
    $row['n'] = $i + 1;
}
unset($row);

$spreadsheet = new Spreadsheet;
$spreadsheet->getProperties()
    ->setCreator('Agrovisión')
    ->setTitle('Reporte de actualizaciones')
    ->setSubject('Entregables y costos estimados');

$resumen = $spreadsheet->getActiveSheet();
$resumen->setTitle('Resumen');

$detalle = new Worksheet($spreadsheet, 'Detalle');
$spreadsheet->addSheet($detalle, 1);

/** @var list<array{modulo:string, ruta:string, descripcion:string}> */
$modulosSistema = [
    ['modulo' => 'Dashboard', 'ruta' => '/dashboard', 'descripcion' => 'Panel principal tenant'],
    ['modulo' => 'Usuarios y roles', 'ruta' => '/usuarios · /roles', 'descripcion' => 'Gestión de acceso'],
    ['modulo' => 'Auditoría', 'ruta' => '/auditoria', 'descripcion' => 'Actividad, mapa, Excel'],
    ['modulo' => 'Periodos', 'ruta' => '/periodos', 'descripcion' => 'Ciclos operativos'],
    ['modulo' => 'Lugares / sedes', 'ruta' => '/lugares', 'descripcion' => 'Sedes y garitas'],
    ['modulo' => 'Unidades', 'ruta' => '/unidades', 'descripcion' => 'Flota, import, KPIs'],
    ['modulo' => 'Datos flota', 'ruta' => '/datos-flota', 'descripcion' => 'RC y GPS'],
    ['modulo' => 'Inspecciones', 'ruta' => '/inspecciones', 'descripcion' => 'Checklist, offline, export'],
    ['modulo' => 'Calendario observaciones', 'ruta' => '/calendario-observaciones', 'descripcion' => 'Calendario, lista, levantamiento'],
    ['modulo' => 'Paquetes inspección', 'ruta' => '/paquetes-inspeccion', 'descripcion' => 'Lotes firmados'],
    ['modulo' => 'Pareto', 'ruta' => '/pareto', 'descripcion' => 'Plantillas y pesos'],
    ['modulo' => 'Inducciones', 'ruta' => '/inducciones', 'descripcion' => 'Capacitaciones y asistencia'],
    ['modulo' => 'Consolidados', 'ruta' => '/consolidados', 'descripcion' => 'Respuestas dueño'],
    ['modulo' => 'Reportes empresa', 'ruta' => '/reportes-empresa', 'descripcion' => 'Tabs inspecciones/inducciones/cuotas'],
    ['modulo' => 'Tablero SST', 'ruta' => '/tablero-sst', 'descripcion' => 'Cumplimiento por ítem'],
    ['modulo' => 'Reporte SST', 'ruta' => '/reporte-sst', 'descripcion' => 'Seguridad Excel/PDF'],
    ['modulo' => 'Reporte placas', 'ruta' => '/reporte-placas', 'descripcion' => 'Historial por placa'],
    ['modulo' => 'Reporte observaciones', 'ruta' => '/reporte-observaciones', 'descripcion' => 'Índice agregado'],
    ['modulo' => 'Cumplimiento flota', 'ruta' => '/reporte-flota', 'descripcion' => 'Compliance flota'],
    ['modulo' => 'Cumplimiento proveedores', 'ruta' => '/reporte-proveedores', 'descripcion' => 'Por proveedor'],
    ['modulo' => 'Conductores', 'ruta' => '/tablero-conductores', 'descripcion' => 'Tablero + Excel'],
    ['modulo' => 'Consulta conductores', 'ruta' => '/consulta-conductores', 'descripcion' => 'Inducciones por conductor'],
    ['modulo' => 'Lista negra', 'ruta' => '/lista-negra-conductores', 'descripcion' => 'Restricciones'],
    ['modulo' => 'Alcoholímetro', 'ruta' => '/alcoholimetro', 'descripcion' => 'Paquetes y tests'],
    ['modulo' => 'Certificados', 'ruta' => '/certificados', 'descripcion' => 'Plantillas y verificación'],
];

$inventario = new Worksheet($spreadsheet, 'Inventario módulos');
$spreadsheet->addSheet($inventario, 2);

$total = array_sum(array_column($items, 'costo'));
$count = count($items);

styleHeaderRow($resumen, 'A1', 'E1', 'AGROVISIÓN — REPORTE DE ACTUALIZACIONES DEL SISTEMA');
$resumen->mergeCells('A2:E2');
$resumen->setCellValue('A2', 'Moneda: Soles peruanos (PEN) · Documento de entregables en el camino del proyecto');
$resumen->getStyle('A2')->getFont()->setItalic(true)->setSize(10);

$resumen->setCellValue('A4', 'Fecha del reporte');
$resumen->setCellValue('B4', date('d/m/Y'));
$resumen->setCellValue('A5', 'Cantidad de entregables');
$resumen->setCellValue('B5', $count);
$resumen->setCellValue('A6', 'Costo total estimado');
$resumen->setCellValue('B6', $total);
$resumen->getStyle('B6')->getNumberFormat()->setFormatCode('"S/ "#,##0.00');
$resumen->getStyle('B6')->getFont()->setBold(true)->setSize(12);

$resumen->setCellValue('A8', 'Módulo');
$resumen->setCellValue('B8', 'Ítems');
$resumen->setCellValue('C8', 'Subtotal (S/)');
styleHeaderRow($resumen, 'A8', 'C8', null, true);

$byModule = [];
foreach ($items as $row) {
    $byModule[$row['modulo']] = ($byModule[$row['modulo']] ?? 0) + $row['costo'];
}
ksort($byModule);

$r = 9;
$itemCounts = [];
foreach ($items as $row) {
    $itemCounts[$row['modulo']] = ($itemCounts[$row['modulo']] ?? 0) + 1;
}
foreach ($byModule as $mod => $sub) {
    $resumen->setCellValue("A{$r}", $mod);
    $resumen->setCellValue("B{$r}", $itemCounts[$mod] ?? 0);
    $resumen->setCellValue("C{$r}", $sub);
    $resumen->getStyle("C{$r}")->getNumberFormat()->setFormatCode('"S/ "#,##0.00');
    $r++;
}
$resumen->setCellValue("A{$r}", 'TOTAL');
$resumen->setCellValue("B{$r}", $count);
$resumen->setCellValue("C{$r}", $total);
$resumen->getStyle("A{$r}:C{$r}")->getFont()->setBold(true);
$resumen->getStyle("C{$r}")->getNumberFormat()->setFormatCode('"S/ "#,##0.00');

$resumen->setCellValue('A'.($r + 2), 'Nota');
$resumen->mergeCells('A'.($r + 2).':E'.($r + 4));
$resumen->setCellValue(
    'A'.($r + 2),
    'Los montos son estimaciones de esfuerzo de desarrollo (referencia ~50 PEN por ítem simple; módulos mayores entre 85 y 120 PEN). '
    .'Ajustables según contrato o facturación por hitos.'
);
$resumen->getStyle('A'.($r + 2))->getAlignment()->setWrapText(true);

foreach (['A', 'B', 'C', 'D', 'E'] as $col) {
    $resumen->getColumnDimension($col)->setAutoSize(true);
}

$headers = ['N°', 'Módulo', 'Entregable', 'Descripción detallada', 'Tipo', 'Costo (S/)', 'Notas'];
foreach ($headers as $i => $h) {
    $detalle->setCellValue([$i + 1, 1], $h);
}
styleHeaderRow($detalle, 'A1', 'G1', null, true);

$rowNum = 2;
foreach ($items as $row) {
    $detalle->setCellValueExplicit([1, $rowNum], (string) $row['n'], DataType::TYPE_NUMERIC);
    $detalle->setCellValue([2, $rowNum], $row['modulo']);
    $detalle->setCellValue([3, $rowNum], $row['titulo']);
    $detalle->setCellValue([4, $rowNum], $row['detalle']);
    $detalle->setCellValue([5, $rowNum], $row['tipo']);
    $detalle->setCellValue([6, $rowNum], $row['costo']);
    $detalle->getStyle([6, $rowNum])->getNumberFormat()->setFormatCode('"S/ "#,##0.00');
    $detalle->setCellValue([7, $rowNum], $row['notas'] ?? '');
    $detalle->getStyle([4, $rowNum])->getAlignment()->setWrapText(true);
    $rowNum++;
}

$detalle->setCellValue([5, $rowNum], 'TOTAL');
$detalle->setCellValue([6, $rowNum], $total);
$detalle->getStyle([5, $rowNum, 6, $rowNum])->getFont()->setBold(true);
$detalle->getStyle([6, $rowNum])->getNumberFormat()->setFormatCode('"S/ "#,##0.00');

$detalle->getColumnDimension('A')->setWidth(6);
$detalle->getColumnDimension('B')->setWidth(28);
$detalle->getColumnDimension('C')->setWidth(36);
$detalle->getColumnDimension('D')->setWidth(58);
$detalle->getColumnDimension('E')->setWidth(12);
$detalle->getColumnDimension('F')->setWidth(14);
$detalle->getColumnDimension('G')->setWidth(24);
$detalle->freezePane('A2');

styleHeaderRow($inventario, 'A1', 'C1', 'INVENTARIO DE MÓDULOS (escaneo rutas tenant)');
$inventario->setCellValue('A2', 'Módulo');
$inventario->setCellValue('B2', 'Ruta(s)');
$inventario->setCellValue('C2', 'Descripción');
styleHeaderRow($inventario, 'A2', 'C2', null, true);
$invRow = 3;
foreach ($modulosSistema as $mod) {
    $inventario->setCellValue("A{$invRow}", $mod['modulo']);
    $inventario->setCellValue("B{$invRow}", $mod['ruta']);
    $inventario->setCellValue("C{$invRow}", $mod['descripcion']);
    $invRow++;
}
$inventario->getColumnDimension('A')->setWidth(28);
$inventario->getColumnDimension('B')->setWidth(36);
$inventario->getColumnDimension('C')->setWidth(42);

$out = dirname(__DIR__).'/docs/reporte-actualizaciones-agrovision-2026.xlsx';
if (! is_dir(dirname($out))) {
    mkdir(dirname($out), 0755, true);
}

$writer = new Xlsx($spreadsheet);
$writer->save($out);

echo "Generado: {$out}\n";
echo "Ítems: {$count} · Total: S/ ".number_format($total, 2)."\n";

function styleHeaderRow(Worksheet $sheet, string $from, string $to, ?string $mergeTitle = null, bool $table = false): void
{
    if ($mergeTitle !== null) {
        $sheet->mergeCells("{$from}:{$to}");
        $sheet->setCellValue($from, $mergeTitle);
        $sheet->getStyle("{$from}:{$to}")->getFont()->setBold(true)->setSize(14)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle("{$from}:{$to}")->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB('1A2B4C');
        $sheet->getStyle("{$from}:{$to}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        return;
    }

    $sheet->getStyle("{$from}:{$to}")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
    $sheet->getStyle("{$from}:{$to}")->getFill()
        ->setFillType(Fill::FILL_SOLID)
        ->getStartColor()->setRGB($table ? '243A5C' : '1A2B4C');
    $sheet->getStyle("{$from}:{$to}")->getBorders()->getAllBorders()
        ->setBorderStyle(Border::BORDER_THIN);
}