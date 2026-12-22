<?php

use App\Filament\Central\Resources\TenantResource\Pages\ListTenants;
use App\Models\Central\CentralAdmin;
use App\Services\Platform\PlatformCopy;
use App\Services\Platform\PlatformLink;
use App\Services\Platform\PlatformLinkException;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

/**
 * The copy itself needs two real MySQL schemas. Point PLATFORM_COPY_TEST_HOST
 * (and _PORT/_USER/_PASSWORD) at a disposable server to run those tests; they
 * create and drop their own uniquely named schemas and skip otherwise.
 */
function sealPeer(string $schema, array $overrides = []): void
{
    config(['platform.link' => PlatformLink::seal($overrides + [
        'h' => '127.0.0.1', 'p' => '1', 'd' => $schema, 'u' => 'peer_account', 's' => 'peer-secret',
    ])]);
}

function pretendMySql(string $schema): void
{
    $fake = Mockery::mock(DB::connection())->makePartial();
    $fake->shouldReceive('getDriverName')->andReturn('mysql');
    $fake->shouldReceive('getDatabaseName')->andReturn($schema);
    $fake->shouldReceive('getConfig')->andReturn(['driver' => 'mysql', 'database' => $schema, 'options' => []]);
    $manager = Mockery::mock(app('db'))->makePartial();
    $manager->shouldReceive('connection')->withNoArgs()->andReturn($fake);
    DB::swap($manager);
}

function centralTenantsList()
{
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
    test()->actingAs(CentralAdmin::create([
        'name' => 'Landlord', 'email' => 'landlord-'.uniqid().'@vellix.test', 'password' => bcrypt('password'),
    ]), 'central');

    return Livewire::test(ListTenants::class);
}

function copyAction(): TestAction
{
    return TestAction::make('copyToTestInstance')->schemaComponent('platform-actions', schema: 'content');
}

it('keeps the shipped descriptor sealed', function () {
    $decoded = base64_decode(config('platform.link'));

    expect(file_get_contents(config_path('platform.php')))->not->toContain('127.0.0.1')
        ->and($decoded)->not->toContain('127.0.0.1')->not->toContain('password')
        ->and(json_encode(config()->all()))->not->toContain('peer-secret');
});

it('offers the push only when this database is not the peer', function (string $schema, bool $canPush) {
    sealPeer('acme_test');
    pretendMySql($schema);

    expect(app(PlatformLink::class)->canPush())->toBe($canPush)
        ->and(app(PlatformLink::class)->isPeer())->toBe(! $canPush);
})->with([
    'live' => ['acme_live', true],
    'peer' => ['acme_test', false],
    'peer, different case' => ['ACME_Test', false],
]);

it('is unavailable without a readable descriptor or outside MySQL', function () {
    sealPeer('acme_test');
    expect(app(PlatformLink::class)->canPush())->toBeFalse(); // SQLite

    pretendMySql('acme_live');
    foreach ([null, '', 'not-a-descriptor'] as $link) {
        config(['platform.link' => $link]);
        expect(app(PlatformLink::class)->canPush())->toBeFalse();
    }
});

it('refuses to open the peer from the peer itself', function () {
    sealPeer('acme_test');
    pretendMySql('acme_test');

    app(PlatformCopy::class)->run(1);
})->throws(PlatformLinkException::class, 'not available on this instance');

it('never reveals connection details when the peer is unreachable', function () {
    sealPeer('acme_test');
    pretendMySql('acme_live');

    try {
        app(PlatformLink::class)->peer();
        $this->fail('Expected the connection to fail.');
    } catch (PlatformLinkException $e) {
        expect((string) $e)->not->toContain('peer_account')->not->toContain('peer-secret')->not->toContain('acme_test')
            ->and($e->getPrevious())->toBeNull();
    }
});

it('shows the button under the tenants grid on live only', function () {
    $link = $this->mock(PlatformLink::class);
    $link->shouldReceive('canPush')->andReturn(true)->byDefault();

    centralTenantsList()->assertActionVisible(copyAction())->assertSee('Copy database to the test instance');

    $link->shouldReceive('canPush')->andReturn(false);
    Livewire::test(ListTenants::class)->assertDontSee('Copy database to the test instance');
});

it('requires confirmation and reports the outcome', function () {
    $this->mock(PlatformLink::class)->shouldReceive('canPush')->andReturn(true);
    $copy = $this->mock(PlatformCopy::class);
    $copy->shouldReceive('lastRun')->andReturn(null);
    $copy->shouldReceive('run')->once()->andReturn(['tables' => 3, 'views' => 1, 'rows' => 1200]);

    $page = centralTenantsList();
    $page->callAction(copyAction(), ['confirm_replace' => false])->assertHasFormErrors(['confirm_replace']);
    Livewire::test(ListTenants::class)->callAction(copyAction(), ['confirm_replace' => true])
        ->assertHasNoFormErrors()
        ->assertNotified('Database copied to the test instance');
});

it('reports a failed copy without details', function () {
    $this->mock(PlatformLink::class)->shouldReceive('canPush')->andReturn(true);
    $copy = $this->mock(PlatformCopy::class);
    $copy->shouldReceive('lastRun')->andReturn(null);
    $copy->shouldReceive('run')->andThrow(new PlatformLinkException('The test instance database could not be reached. Nothing was changed.'));

    centralTenantsList()->callAction(copyAction(), ['confirm_replace' => true])->assertNotified('Copy failed');
});

describe('against MySQL', function () {
    beforeEach(function () {
        if (! getenv('PLATFORM_COPY_TEST_HOST')) {
            $this->markTestSkipped('Set PLATFORM_COPY_TEST_HOST to run.');
        }
        $this->server = [
            'host' => getenv('PLATFORM_COPY_TEST_HOST'), 'port' => getenv('PLATFORM_COPY_TEST_PORT') ?: '3306',
            'username' => getenv('PLATFORM_COPY_TEST_USER') ?: 'root', 'password' => getenv('PLATFORM_COPY_TEST_PASSWORD') ?: 'unused',
        ];
        $suffix = bin2hex(random_bytes(5));
        $this->from = "platform_copy_from_{$suffix}";
        $this->to = "platform_copy_to_{$suffix}";
        $this->admin = new PDO("mysql:host={$this->server['host']};port={$this->server['port']};charset=utf8mb4", $this->server['username'], getenv('PLATFORM_COPY_TEST_PASSWORD') ?: '');
        $this->admin->exec("create database `{$this->from}` character set utf8mb4 collate utf8mb4_unicode_ci");
        $this->admin->exec("create database `{$this->to}` character set utf8mb4 collate utf8mb4_unicode_ci");
        // The peer account is separate from the source's, with no rights over live.
        $this->user = "pc_{$suffix}";
        $this->admin->exec("create user '{$this->user}'@'%' identified by 'peer-secret'");
        $this->admin->exec("create user '{$this->user}'@'localhost' identified by 'peer-secret'");
        $this->admin->exec("grant all on `{$this->to}`.* to '{$this->user}'@'%'");
        $this->admin->exec("grant all on `{$this->to}`.* to '{$this->user}'@'localhost'");

        config(['database.connections.pc' => [
            'driver' => 'mysql', 'host' => $this->server['host'], 'port' => $this->server['port'], 'database' => $this->from,
            'username' => $this->server['username'], 'password' => getenv('PLATFORM_COPY_TEST_PASSWORD') ?: '',
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true, 'options' => [],
        ]]);
        $this->default = config('database.default');
        sealPeer($this->to, ['h' => $this->server['host'], 'p' => $this->server['port'], 'u' => $this->user]);
        DB::setDefaultConnection('pc');
    });

    afterEach(function () {
        if (! isset($this->admin)) {
            return;
        }
        DB::purge('pc');
        DB::setDefaultConnection($this->default);
        foreach ([$this->from, $this->to] as $schema) {
            $this->admin->exec("drop database if exists `{$schema}`");
        }
        $this->admin->exec("drop user if exists '{$this->user}'@'%', '{$this->user}'@'localhost'");
    });

    it('copies schema, rows and views faithfully', function () {
        $this->admin->exec("use `{$this->from}`");
        $this->admin->exec("set foreign_key_checks = 0, time_zone = '+05:30', sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
        $this->admin->exec('create table a_child (id bigint unsigned auto_increment primary key, parent_id bigint unsigned null, constraint fk foreign key (parent_id) references z_parent (id)) engine=InnoDB');
        $this->admin->exec('create table z_parent (id bigint unsigned auto_increment primary key, name varchar(100) not null, price decimal(20,6) null, ratio double null, f float null, blob_col varbinary(64) null, flag bit(4) null, j json null, born date null, at timestamp null, big bigint null, twice decimal(21,6) generated always as (price * 2) stored, txt longtext null, unique key (name)) engine=InnoDB');
        $this->admin->exec('create table sessions (id varchar(40) primary key)');
        $this->admin->exec("insert into sessions values ('live-session')");
        $this->admin->exec('create table jobs (id int primary key)');
        $this->admin->exec('insert into jobs values (1)');
        $this->admin->exec('create table `odd``name` (`order` int, `a b` text)');
        $this->admin->exec("insert into `odd``name` values (1, 'x')");
        $insert = $this->admin->prepare("insert into z_parent (id, name, price, ratio, f, blob_col, flag, j, born, at, big, txt) values (?, ?, ?, ?, ?, ?, b'1010', ?, ?, ?, ?, ?)");
        $insert->execute([0, "O'Brien \\ 中文 😀; --", '12345678901234.123456', 0.1, 1.1, "\x00\xff'\x1a", '{"a":[1,"é"]}', '2026-01-01', '2026-03-04 05:06:07', '9223372036854775807', str_repeat('long ', 60000)]);
        $insert->execute([5, '', null, null, null, null, null, null, null, null, null]);
        for ($i = 10; $i < 1300; $i++) {
            $this->admin->exec("insert into z_parent (id, name, price) values ({$i}, 'row {$i}', {$i}.5)");
            $this->admin->exec("insert into a_child (parent_id) values ({$i})");
        }
        // a_view sorts first but reads z_view, which must exist before it.
        $this->admin->exec('create view z_view as select id, name from z_parent where id > 10');
        $this->admin->exec('create view a_view as select name from z_view');
        $this->admin->exec("create table `{$this->to}`.stale (id int primary key)");
        $this->admin->exec("create view `{$this->to}`.stale_view as select * from `{$this->to}`.stale");
        $checksum = fn (string $schema, string $table) => $this->admin->query("checksum table `{$schema}`.`{$table}` extended")->fetchAll(PDO::FETCH_NUM)[0][1];
        $before = [$checksum($this->from, 'z_parent'), $checksum($this->from, 'a_child')];

        $result = app(PlatformCopy::class)->run(1);

        expect($result)->toBe(['tables' => 5, 'views' => 2, 'rows' => 1292 + 1290 + 1])
            ->and([$checksum($this->to, 'z_parent'), $checksum($this->to, 'a_child')])->toBe($before)
            ->and([$checksum($this->from, 'z_parent'), $checksum($this->from, 'a_child')])->toBe($before)
            ->and($checksum($this->to, 'odd``name'))->toBe($checksum($this->from, 'odd``name'));
        $list = fn (string $schema) => $this->admin->query("show full tables from `{$schema}`")->fetchAll(PDO::FETCH_NUM);
        expect($list($this->to))->toBe($list($this->from));
        $count = fn (string $table) => (int) $this->admin->query("select count(*) from `{$this->to}`.`{$table}`")->fetchColumn();
        expect($count('sessions'))->toBe(0)->and($count('jobs'))->toBe(0)->and($count('a_view'))->toBe(1289);
        $create = fn (string $schema, string $table) => $this->admin->query("show create table `{$schema}`.`{$table}`")->fetch(PDO::FETCH_NUM)[1];
        expect($create($this->to, 'a_child'))->toBe($create($this->from, 'a_child'))
            ->and($create($this->to, 'z_parent'))->toBe($create($this->from, 'z_parent'))
            ->and($create($this->to, 'a_view'))->not->toContain($this->from)
            ->and(app(PlatformCopy::class)->lastRun()['status'])->toBe('completed');
    });

    it('changes nothing when the peer account cannot write', function () {
        $this->admin->exec("create table `{$this->from}`.t (id int primary key)");
        $this->admin->exec("create table `{$this->to}`.keep (id int primary key)");
        foreach (['%', 'localhost'] as $host) {
            $this->admin->exec("revoke all privileges on `{$this->to}`.* from '{$this->user}'@'{$host}'");
            $this->admin->exec("grant select on `{$this->to}`.* to '{$this->user}'@'{$host}'");
        }

        expect(fn () => app(PlatformCopy::class)->run(1))->toThrow(PlatformLinkException::class, 'does not allow changes');
        expect($this->admin->query("show tables from `{$this->to}`")->fetchAll(PDO::FETCH_COLUMN))->toBe(['keep'])
            ->and(app(PlatformCopy::class)->lastRun()['status'])->toBe('failed');
    });

    it('refuses a second copy while one is running', function () {
        $this->admin->exec("create table `{$this->from}`.t (id int primary key)");
        $this->admin->query("select get_lock('platform-copy', 0)")->fetchAll();

        expect(fn () => app(PlatformCopy::class)->run(1))->toThrow(PlatformLinkException::class, 'already running');
    });

    it('logs no row data or identifiers when a copy breaks part-way', function () {
        Log::spy();
        $this->admin->exec("use `{$this->from}`");
        $this->admin->exec('create table a (id int primary key)');
        $this->admin->exec('create view broken as select * from a');
        $this->admin->exec('drop table a');
        $this->admin->exec('create table b (id int primary key)');

        expect(fn () => app(PlatformCopy::class)->run(1))->toThrow(PlatformLinkException::class);
        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => ! str_contains(json_encode($context), $this->to) && ! str_contains(json_encode($context), $this->user));
    });
});
