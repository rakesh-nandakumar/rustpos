<?php

use App\Filament\Central\Pages\DatabaseExportProgress;
use App\Filament\Central\Resources\TenantDatabaseBackupResource\Pages\ListTenantDatabaseBackups;
use App\Filament\Central\Resources\TenantResource\Pages\CreateTenant;
use App\Filament\Central\Resources\TenantResource\Pages\ManageTenantDatabase;
use App\Filament\Central\Support\DatabaseTransferActions;
use App\Jobs\ExportTenantDatabase;
use App\Models\Branch;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\Product;
use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Models\Central\TenantDatabaseBackup;
use App\Models\Central\TenantDatabaseExport;
use App\Models\Inventory\StockBatch;
use App\Models\Inventory\VisvamsImport;
use App\Models\Lookups\MovementType;
use App\Models\Lookups\Status;
use App\Models\Lookups\UnitOfMeasure;
use App\Models\Purchasing\Supplier;
use App\Models\Sales\QueuedSale;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use App\Services\InvoiceService;
use App\Services\StockMovementService;
use App\Services\Tenancy\DatabaseTransfer\ExportCancelled;
use App\Services\Tenancy\DatabaseTransfer\MySqlTransferMetadata;
use App\Services\Tenancy\DatabaseTransfer\SqlArchive;
use App\Services\Tenancy\DatabaseTransfer\TenantDatabaseExportService;
use App\Services\Tenancy\DatabaseTransfer\TenantDatabaseService;
use App\Services\Tenancy\DatabaseTransfer\TransferException;
use App\Services\Tenancy\DatabaseTransfer\TransferSchema;
use App\Services\Tenancy\TenantProvisioner;
use App\Services\VisvamsInventoryImport;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    $this->source = currentTestTenant();
    $this->owner = app(TenantProvisioner::class)->provision($this->source, ['name' => "Owner's café", 'email' => 'owner@example.test'])['owner'];
    $this->source->settingsRow()->updateOrCreate([], ['branding_app_name' => 'Portable shop', 'invoice_note' => "Line 1\nQuote ' and \\ SQL; --"]);
    $this->destination = Tenant::create(['name' => 'Destination', 'slug' => 'destination', 'status' => 'active']);
    app(TenantProvisioner::class)->provision($this->destination, ['name' => 'Old owner', 'email' => 'old@example.test']);
    $this->admin = CentralAdmin::create(['name' => 'Operator', 'email' => 'operator@example.test', 'password' => bcrypt('secret'), 'is_active' => true]);
    $this->service = app(TenantDatabaseService::class);
    asCentral();
});

function transferSql($test): string
{
    $backup = $test->service->export($test->source, $test->admin);

    return Storage::disk('local')->get($backup->path);
}

it('queues an export and immediately opens progress without building or downloading SQL in Livewire', function () {
    Queue::fake();
    $this->actingAs($this->admin, 'central');
    Filament::setCurrentPanel(Filament::getPanel('central'));
    $component = Livewire::test(ManageTenantDatabase::class, ['record' => $this->source->id])
        ->callAction('exportDatabase')->assertHasNoActionErrors();
    $operation = TenantDatabaseExport::sole();
    expect($operation->status)->toBe('queued');
    expect(TenantDatabaseBackup::count())->toBe(0);
    $component->assertRedirect(DatabaseExportProgress::getUrl(['export' => $operation->id]));
    Queue::assertPushed(ExportTenantDatabase::class, fn ($job) => $job->exportId === $operation->id && $job->connection === 'tenant-database-exports' && $job->queue === 'database-transfers');
    expect(app(TenantDatabaseExportService::class)->start($this->source, $this->admin)->id)->toBe($operation->id);
    Queue::assertPushed(ExportTenantDatabase::class, 1);
});

it('shows a quit confirmation and cancels a queued export before a worker can run it', function () {
    Queue::fake();
    $operation = app(TenantDatabaseExportService::class)->start($this->source, $this->admin);
    $this->actingAs($this->admin, 'central');
    Filament::setCurrentPanel(Filament::getPanel('central'));
    $component = Livewire::test(DatabaseExportProgress::class, ['export' => $operation->id])
        ->assertSuccessful()->assertSee('waiting to start')
        ->mountAction('cancelExport')->assertActionMounted('cancelExport');
    $action = $component->instance()->getMountedAction();
    expect($action->getModalHeading())->toBe('Quit this export?')
        ->and($action->getModalSubmitActionLabel())->toBe('Quit export')
        ->and($action->getModalCancelActionLabel())->toBe('Keep processing');
    $component->unmountAction();
    expect($operation->fresh()->status)->toBe('queued');
    $component->mountAction('cancelExport');
    $component->callMountedAction()->assertHasNoActionErrors()->assertSee('The export was cancelled');
    (new ExportTenantDatabase($operation->id))->handle(app(TenantDatabaseExportService::class));
    expect($operation->fresh()->status)->toBe('cancelled');
    expect(TenantDatabaseBackup::count())->toBe(0);
});

it('runs an export job once and provides a normal HTTP download of its verified backup', function () {
    Queue::fake();
    $exports = app(TenantDatabaseExportService::class);
    $operation = $exports->start($this->source, $this->admin);
    (new ExportTenantDatabase($operation->id))->handle($exports);
    $operation->refresh();
    expect($operation->status)->toBe('completed')->and($operation->processed_rows)->toBe($operation->total_rows);
    expect($operation->bytes)->toBeGreaterThan(0)->and($operation->backup_id)->not->toBeNull();
    $exports->run($operation->id);
    expect(TenantDatabaseBackup::count())->toBe(1);
    $this->actingAs($this->admin, 'central');
    Filament::setCurrentPanel(Filament::getPanel('central'));
    Livewire::test(DatabaseExportProgress::class, ['export' => $operation->id])
        ->assertSee('Your verified database backup is ready')->assertActionVisible('download')->assertActionHidden('cancelExport');
    $this->get(route('filament.central.database-backups.download', $operation->backup_id))->assertOk()->assertDownload();
});

it('streams bounded chunks with monotonic row progress while leaving normal tenant traffic available', function () {
    config(['tenant-database.chunk_rows' => 7]);
    $progress = [];
    $backup = $this->service->export($this->source, $this->admin, function (array $state) use (&$progress): void {
        expect(Cache::has("tenant-database-maintenance:{$this->source->id}"))->toBeFalse();
        $progress[] = $state;
    });
    $written = array_column($progress, 'processed_rows');
    $sorted = $written;
    sort($sorted);
    expect($written)->toBe($sorted)->and(count(array_unique($written)))->toBeGreaterThan(5);
    $last = $progress[array_key_last($progress)];
    expect($last['processed_rows'])->toBe($last['total_rows'])->and($last['total_rows'])->toBe(array_sum($backup->summary));
    $this->service->import($this->destination, Storage::disk('local')->get($backup->path), $this->admin);
    expect(DB::table('users')->where('tenant_id', $this->destination->id)->value('email'))->toBe('owner@example.test');
});

it('removes a cancelled export even after its private file has been saved', function () {
    $before = DB::table('users')->where('tenant_id', $this->source->id)->get()->toArray();
    expect(fn () => $this->service->export($this->source, $this->admin, function (array $state): void {
        if ($state['stage'] === 'Verifying saved backup') {
            throw new ExportCancelled;
        }
    }))->toThrow(ExportCancelled::class);
    expect(TenantDatabaseBackup::count())->toBe(0);
    expect(Storage::disk('local')->allFiles('business-databases'))->toBe([]);
    expect(DB::table('users')->where('tenant_id', $this->source->id)->get()->toArray())->toEqual($before);
    expect(Cache::lock("tenant-data-operation:{$this->source->id}", 5)->get())->toBeTrue();
});

it('honors a cancellation request while exporting a chunk', function () {
    Queue::fake();
    config(['tenant-database.chunk_rows' => 2]);
    $exports = app(TenantDatabaseExportService::class);
    $operation = $exports->start($this->source, $this->admin);
    // Request cancellation as soon as the worker commits its first row-progress update.
    $listener = function ($query) use ($operation, $exports): void {
        if (str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'tenant_database_exports') && in_array('Exporting business_permissions', $query->bindings, true)) {
            $exports->cancel($operation);
        }
    };
    DB::listen($listener);
    $exports->run($operation->id);
    expect($operation->fresh()->status)->toBe('cancelled');
    expect(TenantDatabaseBackup::count())->toBe(0);
    expect(Storage::disk('local')->allFiles('business-databases'))->toBe([]);
});

it('reports export failures and worker timeouts without exposing partial downloads', function () {
    Queue::fake();
    $exports = app(TenantDatabaseExportService::class);
    $operation = $exports->start($this->source, $this->admin);
    config(['tenant-database.max_rows' => 1]);
    $exports->run($operation->id);
    expect($operation->fresh()->status)->toBe('failed')->and($operation->fresh()->error)->toContain('row limit');
    $next = $exports->start($this->source, $this->admin);
    Storage::disk('local')->put("business-databases/{$next->id}.sql", 'partial');
    Storage::disk('local')->put("business-databases/.{$next->id}.partial", 'staging');
    expect(Cache::lock("tenant-data-operation:{$this->source->id}", 7200, $next->id)->get())->toBeTrue();
    (new ExportTenantDatabase($next->id))->failed(new RuntimeException('worker stopped'));
    expect($next->fresh()->status)->toBe('failed');
    Storage::disk('local')->assertMissing("business-databases/{$next->id}.sql");
    Storage::disk('local')->assertMissing("business-databases/.{$next->id}.partial");
    expect(Cache::lock("tenant-data-operation:{$this->source->id}", 5)->get())->toBeTrue();
    expect(TenantDatabaseBackup::count())->toBe(0);
});

it('preserves archive compatibility when deploying the operational export migration', function () {
    $sql = transferSql($this);
    DB::table('migrations')->where('migration', '2026_11_19_100000_create_tenant_database_exports_table')->delete();
    expect($this->service->inspect($sql)['business'])->toBe($this->source->name);
});

it('streams exports through a remote-disk contract and verifies the uploaded bytes', function () {
    // Keep the fake storage adapter, but select the non-local streaming path.
    config(['filesystems.disks.local.driver' => 's3']);
    $backup = $this->service->export($this->source, $this->admin);
    $sql = Storage::disk('local')->get($backup->path);
    expect(hash('sha256', $sql))->toBe($backup->sha256);
    $this->service->import($this->destination, $sql, $this->admin);
    expect(DB::table('users')->where('tenant_id', $this->destination->id)->value('email'))->toBe('owner@example.test');
});

it('refuses a corrupted remote upload without publishing a backup', function () {
    config(['filesystems.disks.local.driver' => 's3']);
    $corrupt = tmpfile();
    fwrite($corrupt, 'corrupt');
    rewind($corrupt);
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->withArgs(fn ($path, $contents, $options) => is_resource($contents) && $options['visibility'] === 'private')->andReturnTrue();
    $disk->shouldReceive('readStream')->once()->andReturn($corrupt);
    $disk->shouldReceive('delete')->once()->with(Mockery::type('array'))->andReturnTrue();
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    expect(fn () => $this->service->export($this->source, $this->admin))->toThrow(TransferException::class, 'integrity check');
    expect(TenantDatabaseBackup::count())->toBe(0);
});

it('refuses ordinary cross-business relationships during streaming export', function () {
    $foreignUnit = DB::table('unit_of_measures')->where('tenant_id', $this->destination->id)->value('id');
    app(CurrentContext::class)->runForTenant($this->source, fn () => Product::create([
        'name' => 'Invalid unit link', 'sku' => 'INVALID-UNIT', 'base_unit_id' => $foreignUnit,
    ]));
    expect(fn () => transferSql($this))->toThrow(TransferException::class, 'products.base_unit_id -> unit_of_measures');
    expect(TenantDatabaseBackup::count())->toBe(0);
    expect(Storage::disk('local')->allFiles('business-databases'))->toBe([]);
});

it('refuses missing embedded checkout references during streaming export', function () {
    app(CurrentContext::class)->runForTenant($this->source, fn () => QueuedSale::create([
        'uuid' => (string) Str::ulid(), 'sold_at' => now(), 'received_at' => now(),
        'payload' => ['items' => [['product_id' => 999999999]]],
    ]));
    expect(fn () => transferSql($this))->toThrow(TransferException::class, 'Missing embedded reference');
    expect(TenantDatabaseBackup::count())->toBe(0);
    expect(Storage::disk('local')->allFiles('business-databases'))->toBe([]);
});

it('does not release a different operation lock when an old export worker fails', function () {
    Queue::fake();
    $exports = app(TenantDatabaseExportService::class);
    $operation = $exports->start($this->source, $this->admin);
    $otherLock = Cache::lock("tenant-data-operation:{$this->source->id}", 7200, 'different-operation');
    $otherLock->get();
    $exports->failed($operation->id);
    expect(Cache::lock("tenant-data-operation:{$this->source->id}", 5)->get())->toBeFalse();
    $otherLock->release();
});

it('restricts export progress pages to active central administrators', function () {
    Queue::fake();
    $operation = app(TenantDatabaseExportService::class)->start($this->source, $this->admin);
    $url = DatabaseExportProgress::getUrl(['export' => $operation->id], panel: 'central');
    $this->get($url)->assertRedirect();
    $this->actingAs($this->owner, 'web')->get($url)->assertRedirect();
    $this->actingAs($this->admin, 'central')->get($url)->assertOk();
    $this->admin->update(['is_active' => false]);
    $this->get($url)->assertForbidden();
});

it('reads equivalent MySQL transfer metadata in three catalog queries', function () {
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Requires MySQL or MariaDB metadata catalogs.');
    }
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $metadata = new MySqlTransferMetadata;
        expect(DB::getQueryLog())->toHaveCount(3);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    foreach (Schema::getTables() as $table) {
        $name = $table['name'];
        foreach ([
            'columns' => ['getColumns', ['name', 'type', 'nullable']],
            'foreignKeys' => ['getForeignKeys', ['columns', 'foreign_table', 'foreign_columns']],
            'indexes' => ['getIndexes', ['columns', 'unique', 'primary']],
        ] as $kind => [$method, $fields]) {
            $legacy = array_map(fn ($row) => array_intersect_key($row, array_flip($fields)), Schema::$method($name));
            expect($metadata->{$kind}[$name] ?? [])->toEqual($legacy);
        }
    }
});

it('transfers legacy category attribution without exporting foreign users or changing the source', function () {
    $other = Tenant::create(['name' => 'Other', 'slug' => 'legacy-other', 'status' => 'active']);
    $foreignUser = DB::table('users')->insertGetId([
        'tenant_id' => $other->id, 'name' => 'Foreign actor', 'email' => 'foreign@example.test', 'password' => bcrypt('secret'),
    ]);
    $category = DB::table('main_categories')->insertGetId([
        'tenant_id' => $this->source->id, 'name' => 'Legacy category', 'sort_code' => 'LEG',
        'created_by' => $foreignUser, 'updated_by' => $this->owner->id, 'deleted_by' => $foreignUser,
    ]);
    $sql = transferSql($this);
    $archive = (new SqlArchive)->decode(new TransferSchema, $sql);
    $exported = collect($archive['rows']['main_categories'])->firstWhere('id', $category);
    expect($exported['created_by'])->toBeNull()->and($exported['deleted_by'])->toBeNull()
        ->and((int) $exported['updated_by'])->toBe($this->owner->id);
    expect(array_column($archive['rows']['users'], 'id'))->not->toContain((string) $foreignUser);
    $this->service->import($this->destination, $sql, $this->admin);
    $imported = DB::table('main_categories')->where('tenant_id', $this->destination->id)->where('sort_code', 'LEG')->sole();
    $newOwner = DB::table('users')->where('tenant_id', $this->destination->id)->value('id');
    expect($imported->created_by)->toBeNull()->and($imported->deleted_by)->toBeNull()->and($imported->updated_by)->toBe($newOwner);
    expect(DB::table('main_categories')->where('id', $category)->value('created_by'))->toBe($foreignUser);
});

it('stamps only a user from the category tenant on lifecycle events', function (bool $foreign) {
    $actor = $foreign ? User::query()->where('tenant_id', $this->destination->id)->firstOrFail() : $this->owner;
    $this->actingAs($actor, 'web');
    $expected = $foreign ? null : $actor->id;
    app(CurrentContext::class)->runForTenant($this->source, function () use ($expected) {
        $category = MainCategory::create(['name' => 'Category', 'sort_code' => 'AUD']);
        expect($category->created_by)->toBe($expected)->and($category->updated_by)->toBe($expected);
        $category->update(['name' => 'Updated category']);
        expect($category->fresh()->updated_by)->toBe($expected);
        $category->delete();
        expect($category->fresh()->deleted_by)->toBe($expected);
    });
})->with(['same tenant' => false, 'different tenant' => true]);

it('reads portable archives through the temporary upload disk rather than a local path', function () {
    $sql = transferSql($this);
    $upload = Mockery::mock(TemporaryUploadedFile::class);
    $upload->shouldReceive('isValid')->andReturnTrue();
    $upload->shouldReceive('getClientOriginalExtension')->andReturn('sql');
    $upload->shouldReceive('getSize')->andReturn(strlen($sql));
    $upload->shouldReceive('getRealPath')->never();
    $upload->shouldReceive('get')->once()->andReturn($sql);

    $this->service->import($this->destination, DatabaseTransferActions::readUpload([$upload]), $this->admin);

    expect(DB::table('users')->where('tenant_id', $this->destination->id)->value('email'))->toBe('owner@example.test');
});

it('keeps a rejected import open with its error attached to the upload', function () {
    $this->actingAs($this->admin, 'central');
    Filament::setCurrentPanel(Filament::getPanel('central'));
    Livewire::test(ManageTenantDatabase::class, ['record' => $this->destination->id])
        ->callAction('importDatabase', [
            'database_file' => UploadedFile::fake()->createWithContent('broken.sql', 'invalid archive'),
            'confirm_name' => 'Destination', 'confirm_replace' => true,
        ])
        ->assertHasActionErrors(['database_file'])
        ->assertActionMounted('importDatabase');

    expect(DB::table('users')->where('tenant_id', $this->destination->id)->value('email'))->toBe('old@example.test');
    expect(TenantDatabaseBackup::where('reason', 'before_import')->exists())->toBeFalse();
});

it('preserves VISVAM source evidence and remaps its ledger references through backups and restore', function () {
    $source = $this->source;
    $sourceIds = app(CurrentContext::class)->runForTenant($source, function () use ($source): array {
        $branch = DB::table('warehouses')->where('tenant_id', $source->id)->value('id');
        $unit = UnitOfMeasure::findByCode('EACH');
        $status = Status::idOf('stock_batch', 'active');
        $product = Product::create(['name' => 'Preserved legacy code', 'sku' => '0001', 'barcode' => '0001', 'base_unit_id' => $unit->id]);
        $supplier = Supplier::create(['name' => 'Legacy supplier', 'status_id' => Status::idOf('supplier', 'active')]);
        $run = DB::table('visvams_imports')->insertGetId(['tenant_id' => $source->id,
            'import_key' => VisvamsInventoryImport::KEY, 'source_fingerprints' => '{}',
            'source_reports' => '{"original_report":"preserved"}', 'counts' => '{"source_rows":1,"balances":1}',
            'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $raw = '{"item_code":"0001","supplier":"Legacy supplier","quantity":-2}';
        DB::table('visvams_import_rows')->insert(['tenant_id' => $source->id, 'import_id' => $run,
            'product_id' => $product->id, 'supplier_id' => $supplier->id, 'source_file' => 'Zero_Stock_Report.json',
            'source_row' => 1, 'original_data' => $raw, 'review_flags' => '["quantity_conflict"]', 'needs_review' => true]);
        $lot = StockBatch::create(['branch_id' => $branch, 'product_id' => $product->id,
            'internal_batch_number' => 'VISVAM-ARCHIVE-TEST', 'received_quantity' => 0, 'available_quantity' => -2,
            'reserved_quantity' => 0, 'damaged_quantity' => 0, 'batch_cost' => 80, 'sale_price' => 100, 'status_id' => $status]);
        DB::table('branch_stock')->insert(['tenant_id' => $source->id, 'branch_id' => $branch, 'product_id' => $product->id,
            'quantity' => -2, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('stock_movements')->insert(['tenant_id' => $source->id, 'branch_id' => $branch, 'product_id' => $product->id,
            'stock_batch_id' => $lot->id, 'movement_type_id' => MovementType::idOf('adjustment'),
            'reference_type' => VisvamsImport::class, 'reference_id' => $run,
            'reference_number' => 'VISVAM-OPENING-ARCHIVE', 'quantity_before' => 0, 'quantity_change' => -2, 'quantity_after' => -2,
            'unit_id' => $unit->id, 'unit_cost' => 80, 'created_at' => now()]);

        return ['run' => $run, 'product' => $product->id, 'supplier' => $supplier->id, 'raw' => $raw];
    });

    $this->service->import($this->destination, transferSql($this), $this->admin);
    foreach ([$this->destination] as $destination) {
        $run = DB::table('visvams_imports')->where('tenant_id', $destination->id)->sole();
        $row = DB::table('visvams_import_rows')->where('tenant_id', $destination->id)->sole();
        $movement = DB::table('stock_movements')->where('tenant_id', $destination->id)->where('reference_type', VisvamsImport::class)->sole();
        expect((int) $run->id)->not->toBe($sourceIds['run'])
            ->and((int) $row->import_id)->toBe((int) $run->id)
            ->and((int) $row->product_id)->not->toBe($sourceIds['product'])
            ->and((int) $row->supplier_id)->not->toBe($sourceIds['supplier'])
            ->and((int) $movement->reference_id)->toBe((int) $run->id)
            ->and((int) $movement->product_id)->toBe((int) $row->product_id)
            ->and((float) $movement->quantity_after)->toBe(-2.0)
            ->and(json_decode($row->original_data, true))->toBe(json_decode($sourceIds['raw'], true))
            ->and(json_decode($run->source_reports, true))->toBe(['original_report' => 'preserved']);
    }
    expect(DB::table('visvams_import_rows')->where('tenant_id', $source->id)->count())->toBe(1);
});

it('exports historical audit events with an empty actor link when the actor belongs to another business', function () {
    $other = Tenant::create(['name' => 'Other business', 'slug' => 'other-business', 'status' => 'active']);
    $actor = app(CurrentContext::class)->runForTenant($other, fn () => User::create([
        'name' => 'Historical operator', 'email' => 'historical@example.test', 'password' => bcrypt('secret'),
    ]));
    $id = DB::table('audit_logs')->insertGetId([
        'tenant_id' => $this->source->id, 'actor_id' => $actor->id, 'action' => 'historical.action',
        'description' => 'Historical operator updated the business.', 'context' => '{"reference":"legacy"}', 'created_at' => now(),
    ]);

    $sql = transferSql($this);
    $archive = (new SqlArchive)->decode(new TransferSchema, $sql);
    $entry = collect($archive['rows']['audit_logs'])->firstWhere('id', $id);
    expect($entry['actor_id'])->toBeNull()
        ->and($entry['description'])->toBe('Historical operator updated the business.')
        ->and($entry['context'])->toBe('{"reference":"legacy"}')
        ->and(collect($archive['rows']['users'])->pluck('id')->all())->not->toContain((string) $actor->id)
        ->and(DB::table('audit_logs')->where('id', $id)->value('actor_id'))->toBe($actor->id);

    $this->service->import($this->destination, $sql, $this->admin);
    $imported = DB::table('audit_logs')->where('tenant_id', $this->destination->id)->where('action', 'historical.action')->first();
    expect($imported->actor_id)->toBeNull()->and($imported->description)->toBe($entry['description'])
        ->and(DB::table('users')->where('id', $actor->id)->exists())->toBeTrue();
});

it('keeps and remaps audit actors who belong to the exported business', function () {
    app(CurrentContext::class)->runForTenant($this->source, fn () => AuditLog::record('own.action', actorId: $this->owner->id));
    $sql = transferSql($this);
    $archive = (new SqlArchive)->decode(new TransferSchema, $sql);
    expect(collect($archive['rows']['audit_logs'])->firstWhere('action', 'own.action')['actor_id'])->toBe((string) $this->owner->id);

    $this->service->import($this->destination, $sql, $this->admin);
    $newOwner = DB::table('users')->where('tenant_id', $this->destination->id)->value('id');
    expect(DB::table('audit_logs')->where('tenant_id', $this->destination->id)->where('action', 'own.action')->value('actor_id'))->toBe($newOwner);
});

it('saves a recovery point when existing destination audit actors belong to another business', function () {
    DB::table('audit_logs')->insert([
        'tenant_id' => $this->destination->id, 'actor_id' => $this->owner->id, 'action' => 'old.destination.action',
        'description' => 'Existing destination history.', 'context' => '{}', 'created_at' => now(),
    ]);
    $backup = $this->service->import($this->destination, transferSql($this), $this->admin);
    $archive = (new SqlArchive)->decode(new TransferSchema, Storage::disk('local')->get($backup->path));
    $entry = collect($archive['rows']['audit_logs'])->firstWhere('action', 'old.destination.action');
    expect($backup->status)->toBe('import_completed')->and($entry['actor_id'])->toBeNull()
        ->and($entry['description'])->toBe('Existing destination history.');
});

it('records an empty audit actor when the resolved user belongs to another business', function (bool $explicit): void {
    $foreign = User::query()->where('tenant_id', $this->destination->id)->firstOrFail();
    $this->actingAs($foreign, 'web');
    $entry = app(CurrentContext::class)->runForTenant($this->source, fn () => AuditLog::record(
        'cross.context.action', actorId: $explicit ? $foreign->id : null,
    ));

    expect($entry->tenant_id)->toBe($this->source->id)->and($entry->actor_id)->toBeNull();
    expect(fn () => transferSql($this))->not->toThrow(TransferException::class);
})->with(['web guard' => false, 'explicit actor' => true]);

it('rejects an incoming archive containing an audit actor outside its user list', function () {
    app(CurrentContext::class)->runForTenant($this->source, fn () => AuditLog::record('incoming.action', actorId: $this->owner->id));
    $schema = new TransferSchema;
    $archive = (new SqlArchive)->decode($schema, transferSql($this));
    $archive['rows']['audit_logs'][0]['actor_id'] = '999999999';
    $sql = (new SqlArchive)->encode($schema, $archive['rows'], 'Invalid audit actor');

    expect(fn () => $this->service->import($this->destination, $sql, $this->admin))
        ->toThrow(TransferException::class, 'audit_logs.actor_id -> users');
    expect(TenantDatabaseBackup::where('reason', 'before_import')->exists())->toBeFalse();
});

it('round trips all owned tables and isolates data without tenant columns', function () {
    $sql = transferSql($this);
    expect($sql)->not->toContain('`tenant_id`')->toContain('CREATE TABLE `business_settings`');
    $before = DB::table('users')->where('tenant_id', $this->source->id)->first();
    $backup = $this->service->import($this->destination, $sql, $this->admin);
    expect($backup->status)->toBe('import_completed')->and($backup->reason)->toBe('before_import');
    $imported = DB::table('users')->where('tenant_id', $this->destination->id)->first();
    expect($imported->id)->not->toBe($before->id)->and($imported->email)->toBe('owner@example.test');
    expect(DB::table('users')->where('id', $before->id)->first())->toEqual($before);
    expect(DB::table('tenant_settings')->where('tenant_id', $this->destination->id)->value('invoice_note'))->toBe("Line 1\nQuote ' and \\ SQL; --");
    expect(DB::table('user_roles')->where('user_id', $imported->id)->pluck('role_id')->all())->toContain($imported->role_id);
    // Restoring the automatic recovery point brings back the old database.
    $this->service->import($this->destination, Storage::disk('local')->get($backup->path), $this->admin);
    expect(DB::table('users')->where('tenant_id', $this->destination->id)->value('email'))->toBe('old@example.test');
});

it('renders the database pages for central administrators', function () {
    $this->actingAs($this->admin, 'central');
    Filament::setCurrentPanel(Filament::getPanel('central'));
    Livewire::test(ManageTenantDatabase::class, ['record' => $this->source->id])->assertSuccessful()->assertActionExists('exportDatabase')->assertActionExists('importDatabase');
    transferSql($this);
    Livewire::test(ListTenantDatabaseBackups::class)->assertSuccessful()->assertCanSeeTableRecords(TenantDatabaseBackup::all());
    Livewire::test(CreateTenant::class)->assertSuccessful();
});

it('rejects malformed and modified files before making a recovery point or changing data', function () {
    $sql = transferSql($this);
    $old = DB::table('users')->where('tenant_id', $this->destination->id)->get()->toArray();
    foreach (['', 'DROP TABLE users;', substr($sql, 0, -10), $sql."DROP TABLE users;\n"] as $bad) {
        expect(fn () => $this->service->import($this->destination, $bad, $this->admin))->toThrow(TransferException::class);
    }
    expect(DB::table('users')->where('tenant_id', $this->destination->id)->get()->toArray())->toEqual($old);
    expect(TenantDatabaseBackup::where('reason', 'before_import')->count())->toBe(0);
});

it('rejects foreign references and incompatible schemas', function () {
    $schema = new TransferSchema;
    $archive = (new SqlArchive)->decode($schema, transferSql($this));
    $archive['rows']['users'][0]['role_id'] = '999999999';
    $sql = (new SqlArchive)->encode($schema, $archive['rows'], 'Bad');
    expect(fn () => $this->service->import($this->destination, $sql, $this->admin))->toThrow(TransferException::class, 'reference');
    $archive['rows']['users'][0]['role_id'] = null;
    $sql = (new SqlArchive)->encode($schema, $archive['rows'], 'Bad');
    DB::table('migrations')->insert(['migration' => 'future_schema', 'batch' => 999]);
    expect(fn () => $this->service->import($this->destination, $sql, $this->admin))->toThrow(TransferException::class, 'schemas differ');
});

it('re-encrypts MFA secrets for a destination with a different application key', function () {
    DB::table('users')->where('id', $this->owner->id)->update(['two_factor_secret' => Crypt::encryptString('MFA-SECRET')]);
    $sql = transferSql($this);
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
    $this->service->import($this->destination, $sql, $this->admin);
    $secret = DB::table('users')->where('tenant_id', $this->destination->id)->value('two_factor_secret');
    expect(Crypt::decryptString($secret))->toBe('MFA-SECRET');
});

it('refuses concurrent operations and tampered stored downloads', function () {
    $sql = transferSql($this);
    $lock = Cache::lock("tenant-data-operation:{$this->destination->id}", 60);
    $lock->get();
    try {
        expect(fn () => $this->service->import($this->destination, $sql, $this->admin))->toThrow(TransferException::class, 'Another database operation');
    } finally {
        $lock->release();
    }
    $backup = TenantDatabaseBackup::first();
    Storage::disk('local')->put($backup->path, 'corrupt');
    expect(fn () => $this->service->download($backup))->toThrow(TransferException::class, 'integrity');
});

it('creates a named business from an uploaded export with its original users', function () {
    $sql = transferSql($this);
    $this->actingAs($this->admin, 'central');
    Filament::setCurrentPanel(Filament::getPanel('central'));
    Livewire::test(CreateTenant::class)->fillForm([
        'name' => 'Imported company', 'slug' => 'imported-company', 'creation_mode' => 'import',
        'is_ta_enabled' => true, 'ta_percentage' => 9.75,
        'database_file' => UploadedFile::fake()->createWithContent('shop.sql', $sql),
    ])->call('create')->assertHasNoFormErrors();
    $tenant = Tenant::where('slug', 'imported-company')->firstOrFail();
    expect($tenant->name)->toBe('Imported company');
    expect($tenant->is_ta_enabled)->toBeTrue()->and($tenant->ta_percentage)->toBe('9.75');
    expect(DB::table('users')->where('tenant_id', $tenant->id)->value('email'))->toBe('owner@example.test');
});

it('does not create a tenant for an invalid upload', function () {
    $this->actingAs($this->admin, 'central');
    Filament::setCurrentPanel(Filament::getPanel('central'));
    Livewire::test(CreateTenant::class)->fillForm([
        'name' => 'Invalid company', 'slug' => 'invalid-company', 'creation_mode' => 'import',
        'database_file' => UploadedFile::fake()->createWithContent('shop.sql', 'DROP TABLE users;'),
    ])->call('create')->assertHasFormErrors(['database_file']);
    expect(Tenant::where('slug', 'invalid-company')->exists())->toBeFalse();
});

it('accepts a valid SQL export with a platform-specific MIME type', function () {
    $sql = transferSql($this);
    $this->actingAs($this->admin, 'central');
    Filament::setCurrentPanel(Filament::getPanel('central'));
    Livewire::test(CreateTenant::class)->fillForm([
        'name' => 'SQL MIME company', 'slug' => 'sql-mime-company', 'creation_mode' => 'import',
        'database_file' => UploadedFile::fake()->createWithContent('shop.sql', $sql)->mimeType('text/x-asm'),
    ])->call('create')->assertHasNoFormErrors();
    expect(Tenant::where('slug', 'sql-mime-company')->exists())->toBeTrue();
});

it('rejects a valid archive uploaded with a non-SQL extension', function () {
    $this->actingAs($this->admin, 'central');
    Filament::setCurrentPanel(Filament::getPanel('central'));
    Livewire::test(CreateTenant::class)->fillForm([
        'name' => 'Wrong extension company', 'slug' => 'wrong-extension-company', 'creation_mode' => 'import',
        'database_file' => UploadedFile::fake()->createWithContent('shop.txt', transferSql($this)),
    ])->call('create')->assertHasFormErrors(['database_file']);
    expect(Tenant::where('slug', 'wrong-extension-company')->exists())->toBeFalse();
});

it('rolls back a failure after deletion and retains the downloadable recovery point', function () {
    $schema = new TransferSchema;
    $archive = (new SqlArchive)->decode($schema, transferSql($this));
    $duplicate = $archive['rows']['users'][0];
    $duplicate['id'] = '9999999';
    $archive['rows']['users'][] = $duplicate; // Different key, same tenant-unique email.
    $sql = (new SqlArchive)->encode($schema, $archive['rows'], 'Invalid duplicate');
    $old = DB::table('users')->where('tenant_id', $this->destination->id)->first();
    expect(fn () => $this->service->import($this->destination, $sql, $this->admin))->toThrow(TransferException::class, 'rolled back');
    expect(DB::table('users')->where('id', $old->id)->first())->toEqual($old);
    $backup = TenantDatabaseBackup::where('reason', 'before_import')->firstOrFail();
    expect($backup->status)->toBe('import_failed');
    expect($this->service->inspect(Storage::disk('local')->get($backup->path))['business'])->toBe('Destination');
    expect(Cache::has("tenant-database-maintenance:{$this->destination->id}"))->toBeFalse();
});

it('refuses replacement if the backup cannot be persisted', function () {
    $sql = transferSql($this);
    $old = DB::table('users')->where('tenant_id', $this->destination->id)->first();
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->andReturnFalse();
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    expect(fn () => $this->service->import($this->destination, $sql, $this->admin))->toThrow(TransferException::class, 'could not be saved');
    expect(DB::table('users')->where('id', $old->id)->first())->toEqual($old);
});

it('remaps invoices, lots, audit subjects, nested queued payloads and notifications', function () {
    $source = app(CurrentContext::class)->runForTenant($this->source, function () {
        $branch = Branch::first();
        $product = Product::create(['name' => 'Widget', 'sku' => 'WIDGET']);
        app(StockMovementService::class)->record(branchId: $branch->id, productId: $product->id, movementTypeCode: 'purchase', quantityChange: 20, unitCost: 50);
        $batch = StockBatch::create([
            'branch_id' => $branch->id, 'product_id' => $product->id, 'internal_batch_number' => 'BATCH-1',
            'received_quantity' => 20, 'available_quantity' => 20, 'reserved_quantity' => 0, 'damaged_quantity' => 0,
            'sale_price' => 100, 'batch_cost' => 50, 'status_id' => Status::idOf(Status::CTX_STOCK_BATCH, Status::BATCH_ACTIVE),
        ]);
        $invoice = app(InvoiceService::class)->create(
            header: ['channel' => 'sales_order', 'branch_id' => $branch->id],
            lines: [['product_id' => $product->id, 'product_name' => 'Widget', 'quantity' => 1, 'unit_price' => 100]],
            splits: [['method' => 'cash', 'amount' => 100]],
        );
        DB::table('product_attributes')->insert(['product_id' => $product->id, 'key' => 'Colour', 'value' => 'Red']);
        DB::table('users')->where('id', $this->owner->id)->update(['dismissed_cheque_alert_ids' => json_encode([$invoice->id])]);
        QueuedSale::create([
            'uuid' => $invoice->uuid, 'branch_id' => $branch->id, 'user_id' => $this->owner->id,
            'sold_at' => now(), 'received_at' => now(), 'status' => 'posted', 'invoice_id' => $invoice->id,
            'payload' => ['items' => [['product_id' => $product->id, 'batch_id' => $batch->id, 'quantity' => 1]]],
        ]);
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(), 'type' => 'App\\Notifications\\Example', 'notifiable_type' => User::class,
            'notifiable_id' => $this->owner->id, 'data' => '{}',
        ]);

        return compact('invoice', 'product', 'batch');
    });
    $sql = transferSql($this);
    $this->service->import($this->destination, $sql, $this->admin);
    $product = DB::table('products')->where('tenant_id', $this->destination->id)->where('sku', 'WIDGET')->first();
    $invoice = DB::table('invoices')->where('tenant_id', $this->destination->id)->first();
    $batch = DB::table('stock_batches')->where('tenant_id', $this->destination->id)->first();
    expect($product->id)->not->toBe($source['product']->id);
    expect(DB::table('invoice_items')->where('invoice_id', $invoice->id)->value('product_id'))->toBe($product->id);
    expect(DB::table('product_attributes')->where('product_id', $product->id)->value('value'))->toBe('Red');
    $queued = DB::table('queued_sales')->where('tenant_id', $this->destination->id)->first();
    expect($queued->uuid)->toBe($invoice->uuid)->and($queued->invoice_id)->toBe($invoice->id);
    expect(json_decode($queued->payload, true)['items'][0])->toMatchArray(['product_id' => $product->id, 'batch_id' => $batch->id]);
    $owner = DB::table('users')->where('tenant_id', $this->destination->id)->first();
    expect(json_decode($owner->dismissed_cheque_alert_ids, true))->toBe([$invoice->id]);
    expect(DB::table('notifications')->where('notifiable_id', $owner->id)->count())->toBe(1);
    // Source remains independently usable.
    expect(DB::table('invoices')->where('id', $source['invoice']->id)->exists())->toBeTrue();
});

it('restricts downloads to active central administrators', function () {
    transferSql($this);
    $backup = TenantDatabaseBackup::firstOrFail();
    $url = route('filament.central.database-backups.download', $backup);
    $this->get($url)->assertRedirect();
    $this->actingAs($this->owner, 'web')->get($url)->assertRedirect();
    $this->actingAs($this->admin, 'central')->get($url)->assertOk()->assertDownload();
    $this->admin->update(['is_active' => false]);
    $this->get($url)->assertRedirect();
});

it('refuses a cross-business destination relationship without altering either business', function () {
    $sql = transferSql($this);
    $oldUser = DB::table('users')->where('tenant_id', $this->destination->id)->value('id');
    DB::table('users')->where('id', $this->owner->id)->update(['created_by' => $oldUser]);
    expect(fn () => $this->service->import($this->destination, $sql, $this->admin))->toThrow(TransferException::class, 'Cross-business');
    expect(DB::table('users')->where('id', $this->owner->id)->value('created_by'))->toBe($oldUser);
    expect(DB::table('users')->where('id', $oldUser)->exists())->toBeTrue();
});

it('classifies every relational column for portable remapping', function () {
    $schema = new TransferSchema;
    $unmapped = [];
    $morphs = config('tenant-database.polymorphic');
    foreach ($schema->tables as $table => $def) {
        foreach ($def['columns'] as $column => $meta) {
            if ((str_ends_with($column, '_id') || str_ends_with($column, '_by')) && $column !== 'tenant_id' && ! isset($def['fks'][$column]) && ($morphs[$table]['id'] ?? null) !== $column && ! in_array("{$table}.{$column}", config('tenant-database.natural_identifiers'), true)) {
                $unmapped[] = "{$table}.{$column}";
            }
        }
    }
    expect($unmapped)->toBe([]);
});

it('exports executable standalone SQL containing only the selected business', function () {
    $sql = transferSql($this);
    $standalone = new PDO('sqlite::memory:');
    $standalone->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $standalone->exec($sql);
    expect($standalone->query("SELECT email FROM users WHERE email = 'owner@example.test'")->fetchColumn())->toBe('owner@example.test');
    expect($standalone->query('SELECT count(*) FROM users')->fetchColumn())->toBe(1);
    expect($standalone->query("SELECT name FROM sqlite_master WHERE type='table' AND name='tenants'")->fetchColumn())->toBeFalse();
    expect($standalone->query('SELECT invoice_note FROM business_settings')->fetchColumn())->toBe("Line 1\nQuote ' and \\ SQL; --");
});

it('rejects extra SQL even when the attacker recomputes the checksum', function () {
    [$header, $body] = explode("\n", transferSql($this), 2);
    $manifest = json_decode(base64_decode(substr($header, 21)), true);
    $body .= "DROP TABLE users;\n";
    $manifest['sha256'] = hash('sha256', $body);
    $sql = '-- BUSINESS-DATABASE '.base64_encode(json_encode($manifest))."\n".$body;
    expect(fn () => $this->service->import($this->destination, $sql, $this->admin))->toThrow(TransferException::class, 'Unexpected SQL');
    expect(DB::table('users')->where('tenant_id', $this->destination->id)->value('email'))->toBe('old@example.test');
});

it('remaps shared permission IDs without changing the reference catalog', function () {
    $sql = transferSql($this);
    $id = DB::table('permissions')->value('id');
    foreach (['tenant_permissions', 'role_permissions', 'user_permission_overrides'] as $table) {
        DB::table($table)->where('permission_id', $id)->delete();
    }
    DB::table('permissions')->where('id', $id)->update(['id' => 999999]);
    $this->service->import($this->destination, $sql, $this->admin);
    expect(DB::table('tenant_permissions')->where('tenant_id', $this->destination->id)->where('permission_id', 999999)->exists())->toBeTrue();
    expect(DB::table('permissions')->where('id', $id)->exists())->toBeFalse();
});

it('rebases managed image paths into the destination storage namespace', function () {
    $product = app(CurrentContext::class)->runForTenant($this->source, fn () => Product::create([
        'name' => 'Photo item', 'sku' => 'PHOTO', 'image_url' => 'tenants/'.$this->source->id.'/products/image.png',
    ]));
    $sql = transferSql($this);
    $archive = (new SqlArchive)->decode(new TransferSchema, $sql);
    expect($archive['rows']['products'][0]['image_url'])->toBe('business-files/products/image.png');
    $this->service->import($this->destination, $sql, $this->admin);
    expect(DB::table('products')->where('tenant_id', $this->destination->id)->value('image_url'))->toBe('tenants/'.$this->destination->id.'/products/image.png');
    expect($product->fresh()->image_url)->toBe('tenants/'.$this->source->id.'/products/image.png');
});

it('runs the import action with destination confirmation and a file upload', function () {
    $sql = transferSql($this);
    $this->actingAs($this->admin, 'central');
    Filament::setCurrentPanel(Filament::getPanel('central'));
    Livewire::test(ManageTenantDatabase::class, ['record' => $this->destination->id])->callAction('importDatabase', [
        'database_file' => UploadedFile::fake()->createWithContent('shop.sql', $sql),
        'confirm_name' => 'Destination', 'confirm_replace' => true,
    ])->assertHasNoActionErrors();
    expect(DB::table('users')->where('tenant_id', $this->destination->id)->value('email'))->toBe('owner@example.test');
});

it('enforces configured transfer limits and pauses requests during transfer', function () {
    $sql = transferSql($this);
    config(['tenant-database.max_bytes' => 10]);
    expect(fn () => $this->service->import($this->destination, $sql, $this->admin))->toThrow(TransferException::class, 'size limit');
    Cache::put("tenant-database-maintenance:{$this->source->id}", true, 60);
    $this->get($this->source->url())->assertStatus(503);
    expect(DB::table('users')->where('tenant_id', $this->destination->id)->value('email'))->toBe('old@example.test');
});

it('includes permission overrides whose optional granting user is null', function () {
    DB::table('user_permission_overrides')->insert([
        'user_id' => $this->owner->id, 'permission_id' => DB::table('permissions')->value('id'), 'granted_by' => null, 'type' => 'allow',
    ]);
    $this->service->import($this->destination, transferSql($this), $this->admin);
    $user = DB::table('users')->where('tenant_id', $this->destination->id)->value('id');
    expect(DB::table('user_permission_overrides')->where('user_id', $user)->count())->toBe(1);
    expect(DB::table('user_permission_overrides')->where('user_id', $user)->value('granted_by'))->toBeNull();
});

it('preserves public identifiers when restoring into the original workspace', function () {
    $uuid = DB::table('unit_of_measures')->where('tenant_id', $this->source->id)->value('uuid');
    $sql = transferSql($this);
    $this->service->import($this->source, $sql, $this->admin);
    expect(DB::table('unit_of_measures')->where('tenant_id', $this->source->id)->where('uuid', $uuid)->exists())->toBeTrue();
    expect(DB::table('users')->where('id', $this->owner->id)->exists())->toBeFalse();
});

it('requires the correct destination name before running an import action', function () {
    $sql = transferSql($this);
    $this->actingAs($this->admin, 'central');
    Filament::setCurrentPanel(Filament::getPanel('central'));
    Livewire::test(ManageTenantDatabase::class, ['record' => $this->destination->id])->callAction('importDatabase', [
        'database_file' => UploadedFile::fake()->createWithContent('shop.sql', $sql),
        'confirm_name' => 'Wrong destination', 'confirm_replace' => true,
    ])->assertHasActionErrors(['confirm_name' => 'in']);
    expect(TenantDatabaseBackup::where('reason', 'before_import')->exists())->toBeFalse();
    expect(DB::table('users')->where('tenant_id', $this->destination->id)->value('email'))->toBe('old@example.test');
});
