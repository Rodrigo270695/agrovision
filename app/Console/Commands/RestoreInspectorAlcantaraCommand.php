<?php

namespace App\Console\Commands;

use App\Models\Induction;
use App\Models\ObservationRemediation;
use App\Models\Tenant;
use App\Models\UnitChecklist;
use App\Models\UnitChecklistPhoto;
use App\Models\User;
use App\Support\SystemRoles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RestoreInspectorAlcantaraCommand extends Command
{
    protected $signature = 'agrovision:restore-inspector
                            {--tenant=agrovisio : ID del tenant en central.tenants}
                            {--dry-run : Solo muestra conteos, no escribe}';

    protected $description = 'Recrea al inspector DANILO ALCANTARA y enlaza registros con usuario NULL (inspecciones, inducciones, etc.)';

    private const NAME = 'DANILO JOSE ALCANTARA HUAMAN';

    private const DNI = '71565989';

    private const EMAIL = 'danilo.alcantara@agrovision.grupoindelsi.com';

  public function handle(): int
    {
        $tenantId = (string) $this->option('tenant');
        $tenant = Tenant::on('central')->find($tenantId);

        if ($tenant === null) {
            $this->error("No existe el tenant «{$tenantId}» en la BD central.");

            return self::FAILURE;
        }

        tenancy()->initialize($tenant);
        $this->info("Tenant: {$tenant->name} ({$tenant->id})");

        $counts = [
            'Inspecciones (created_by)' => UnitChecklist::query()->whereNull('created_by')->count(),
            'Inducciones (created_by)' => Induction::query()->whereNull('created_by')->count(),
            'Fotos inspección (uploaded_by)' => UnitChecklistPhoto::query()->whereNull('uploaded_by')->count(),
            'Levantamientos (inspector_id)' => ObservationRemediation::query()->whereNull('inspector_id')->count(),
            'Levantamientos (submitted_by)' => ObservationRemediation::query()->whereNull('submitted_by')->count(),
            'Levantamientos (verified_by)' => ObservationRemediation::query()->whereNull('verified_by')->count(),
        ];

        $this->table(['Área', 'Registros sin usuario'], collect($counts)->map(
            fn ($n, $label) => [$label, $n],
        )->values()->all());

        if ($this->option('dry-run')) {
            $this->comment('Modo dry-run: no se creó ni actualizó nada.');
            tenancy()->end();

            return self::SUCCESS;
        }

        $plainPassword = 'Agro'.Str::upper(Str::random(4)).'!'.random_int(10, 99);

        $user = User::query()
            ->where('document_number', self::DNI)
            ->orWhere('email', self::EMAIL)
            ->first();

        if ($user === null) {
            $user = User::create([
                'name' => self::NAME,
                'email' => self::EMAIL,
                'document_type' => 'dni',
                'document_number' => self::DNI,
                'phone' => '999715659',
                'password' => Hash::make($plainPassword),
                'email_verified_at' => now(),
                'is_active' => true,
                'deactivated_at' => null,
            ]);
            $this->info("Usuario creado (id {$user->id}).");
        } else {
            $user->update([
                'name' => self::NAME,
                'email' => self::EMAIL,
                'document_type' => 'dni',
                'document_number' => self::DNI,
                'phone' => $user->phone ?: '999715659',
                'is_active' => true,
                'deactivated_at' => null,
            ]);
            if ($this->confirm('El usuario ya existía. ¿Generar nueva contraseña?', true)) {
                $user->update(['password' => Hash::make($plainPassword)]);
            } else {
                $plainPassword = '(sin cambio — usa la contraseña anterior)';
            }
            $this->info("Usuario actualizado (id {$user->id}).");
        }

        if (! $user->hasRole(SystemRoles::INSPECTOR)) {
            $user->assignRole(SystemRoles::INSPECTOR);
        }

        $userId = (int) $user->id;

        DB::transaction(function () use ($userId): void {
            UnitChecklist::query()->whereNull('created_by')->update(['created_by' => $userId]);
            Induction::query()->whereNull('created_by')->update(['created_by' => $userId]);
            UnitChecklistPhoto::query()->whereNull('uploaded_by')->update(['uploaded_by' => $userId]);
            ObservationRemediation::query()->whereNull('inspector_id')->update(['inspector_id' => $userId]);
            ObservationRemediation::query()->whereNull('submitted_by')->update(['submitted_by' => $userId]);
            ObservationRemediation::query()->whereNull('verified_by')->update(['verified_by' => $userId]);
        });

        $remaining = UnitChecklist::query()->whereNull('created_by')->count();

        $this->newLine();
        $this->table(['Campo', 'Valor'], [
            ['ID', (string) $userId],
            ['Nombre', self::NAME],
            ['Correo', self::EMAIL],
            ['DNI', self::DNI],
            ['Contraseña temporal', $plainPassword],
            ['Inspecciones aún sin inspector', (string) $remaining],
        ]);

        $this->warn('Entrega la contraseña al usuario y pídele cambiarla en Ajustes.');
        $this->comment('En producción: php artisan agrovision:restore-inspector --tenant=agrovisio');

        tenancy()->end();

        return self::SUCCESS;
    }
}