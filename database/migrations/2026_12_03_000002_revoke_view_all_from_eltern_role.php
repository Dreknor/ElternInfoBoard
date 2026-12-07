<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * H-4: Die Rolle „Eltern“ erhielt über den RolesPermissionsDistributionSeeder „view all“.
 *
 * „view all“ ist ein Verwaltungsrecht: Es zeigt Beiträge und Termine ALLER Gruppen
 * (Web-Übersicht, Archiv, Dashboard, Mail-Zusammenfassung) und blendet die eigene
 * Lesebestätigung aus (nachrichten/footer/read_receipt.blade.php). Für Eltern ist das
 * falsch und legte zusätzlich Entwürfe offen. Entzogen wird das Recht nur der Rolle
 * „Eltern“; direkt an Personen vergebene Rechte und andere Rollen bleiben unverändert.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            $role = Role::where('name', 'Eltern')->where('guard_name', 'web')->first();
            $permission = Permission::where('name', 'view all')->where('guard_name', 'web')->first();

            if ($role && $permission && $role->hasPermissionTo($permission)) {
                $role->revokePermissionTo($permission);
                Log::info('Recht „view all“ der Rolle „Eltern“ entzogen (H-4).');
            }

            app(PermissionRegistrar::class)->forgetCachedPermissions();
        } catch (\Exception $e) {
            Log::error('„view all“ konnte der Rolle „Eltern“ nicht entzogen werden: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        // Bewusst kein Zurückgeben: das Recht würde Eltern wieder alle Gruppen zeigen.
    }
};
