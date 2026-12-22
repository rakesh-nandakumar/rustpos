<?php

use App\Filament\Pages\AiOrderRecommendations;
use App\Models\Central\Tenant;
use App\Models\Central\TenantSetting;
use App\Models\User;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;

beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

it('renders the AI Recommendations hub for a permitted user with a branch', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_ai_recommendations.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $this->get(AiOrderRecommendations::getUrl())->assertOk();
});

it('403s the AI Recommendations hub for a user without the permission', function (): void {
    $user = userWithPermissions();
    $this->actingAs($user);

    $this->get(AiOrderRecommendations::getUrl())->assertForbidden();
});

it('403s the AI Recommendations hub when Vellix AI is disabled for the tenant, even with the permission', function (): void {
    $branch = testBranch();
    $user = userWithPermissions('isms_ai_recommendations.access');
    $user->warehouses()->attach($branch->id);
    $this->actingAs($user);

    $tenant = Tenant::find(app(\App\Services\CurrentContext::class)->tenantId());
    TenantSetting::updateOrCreate(['tenant_id' => $tenant->id], ['ai_recommendations_enabled' => false]);

    $this->get(AiOrderRecommendations::getUrl())->assertForbidden();
});
