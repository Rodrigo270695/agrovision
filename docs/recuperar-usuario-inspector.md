# Recuperar inspector y enlazar inspecciones (tenant agrovisio)

## Datos que necesitas para recrear el usuario

| Campo | Ejemplo |
|-------|---------|
| Nombre completo | Juan Pérez |
| Correo (único) | inspector@empresa.com |
| Contraseña temporal | (la defines tú) |
| Tipo documento | dni |
| Número documento | 12345678 |
| Celular | opcional |
| Rol | inspector |
| Lugares / sedes | los que tenía |

**Opcional pero útil:** en **Auditoría** busca la eliminación del usuario (`record_code` = email, `record_id` = id antiguo).

## Crear usuario en la app

**Usuarios → Nuevo** → asignar rol **Inspector**.

## Enlazar las 102 inspecciones huérfanas (tinker)

Solo si **ese inspector era el único borrado** y todas las filas `created_by = NULL` son suyas:

```php
$tenant = \App\Models\Tenant::on('central')->find('agrovisio');
tenancy()->initialize($tenant);

use App\Models\User;
use App\Models\UnitChecklist;
use App\Models\Induction;

$nuevoId = 0; // id del usuario recién creado en Usuarios

UnitChecklist::whereNull('created_by')->update(['created_by' => $nuevoId]);
Induction::whereNull('created_by')->update(['created_by' => $nuevoId]);
```

Verifica antes:

```php
echo UnitChecklist::whereNull('created_by')->count();
```

Después del `update`, debería ser **0** (si solo había un inspector eliminado).

## Después del deploy (desactivar en lugar de borrar)

- **Desactivar** deja `is_active = false`: no ingresa, pero el usuario sigue en BD y **no** se pone `created_by` en NULL.
- **Reactivar** en el menú de acciones del listado de usuarios.

Migra tenant:

```bash
php artisan tenants:migrate --tenants=agrovisio
php artisan migrate  # central
```