<?php

namespace App\Filament\Central\Resources\TenantResource\Pages;

use App\Filament\Central\Resources\TenantResource;
use App\Filament\Central\Support\DatabaseTransferActions;
use App\Models\Central\Tenant;
use App\Models\User;
use App\Services\Tenancy\DatabaseTransfer\TenantDatabaseService;
use App\Services\Tenancy\DatabaseTransfer\TransferException;
use App\Services\Tenancy\TenantProvisioner;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Ported from TenantController::store(). Creates the tenant row then hands off
 * to TenantProvisioner, which grants the full entitlement set, seeds the
 * tenant-scoped lookups and system roles, creates the first branch and the
 * owner account, and returns that account's generated password.
 *
 * The source flashes those credentials into the session for the show page to
 * display once; here they are surfaced in a persistent notification, which is
 * the same "show it exactly once, never store it" behaviour.
 */
class CreateTenant extends CreateRecord
{
    protected static string $resource = TenantResource::class;

    /**
     * One primary action for the whole form: provision the tenant and its
     * owner account in a single step.
     */
    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Create & Provision');
    }

    public function getSubheading(): ?string
    {
        return 'Name the business and choose its workspace address. Start with default data and a new owner, or import an existing Master Control SQL export with its users and settings.';
    }

    protected function handleRecordCreation(array $data): Tenant
    {
        if (($data['creation_mode'] ?? 'normal') === 'import') {
            try {
                $sql = DatabaseTransferActions::readUpload($data['database_file'] ?? null);
                $service = app(TenantDatabaseService::class);
                $service->inspect($sql);
                $tenant = DB::transaction(function () use ($data, $sql, $service): Tenant {
                    $tenant = Tenant::create([
                        'name' => $data['name'],
                        'slug' => Str::lower($data['slug']),
                        'status' => Tenant::STATUS_ACTIVE,
                        'is_ta_enabled' => $data['is_ta_enabled'] ?? false,
                        'ta_percentage' => $data['ta_percentage'] ?? null,
                    ]);
                    $service->import($tenant, $sql, Auth::guard('central')->user(), backupExisting: false);

                    return $tenant;
                });
            } catch (TransferException $e) {
                throw ValidationException::withMessages(['data.database_file' => $e->getMessage()]);
            }
            Notification::make()->title('Business created from database')->body('Imported users and credentials now apply. The new business name and workspace address have been kept.')->success()->persistent()->send();
            return $tenant;
        }

        return DB::transaction(fn (): Tenant => $this->createNormally($data));
    }

    private function createNormally(array $data): Tenant
    {
        $tenant = Tenant::create([
            'name' => $data['name'],
            'slug' => Str::lower($data['slug']),
            'status' => Tenant::STATUS_ACTIVE,
            'is_ta_enabled' => $data['is_ta_enabled'] ?? false,
            'ta_percentage' => $data['ta_percentage'] ?? null,
        ]);

        $result = app(TenantProvisioner::class)->provision($tenant, [
            'name' => $data['admin_name'],
            'email' => $data['admin_email'],
        ]);

        TenantResource::audit($tenant, 'tenant.provisioned', ['admin_email' => $data['admin_email']]);

        $this->notifyProvisioned($result);

        return $tenant;
    }

    /**
     * @param  array{tenant: Tenant, owner: User, password: string}  $result
     */
    private function notifyProvisioned(array $result): void
    {
        Notification::make()
            ->title('Tenant provisioned')
            ->body(sprintf(
                'Administrator %s (%s) — temporary password: %s',
                $result['owner']->name,
                $result['owner']->email,
                $result['password'],
            ))
            ->success()
            ->persistent()
            ->send();
    }
    protected function getRedirectUrl(): string
    {
        return TenantResource::getUrl('index');
    }
}
