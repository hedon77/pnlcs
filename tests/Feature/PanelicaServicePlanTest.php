<?php

use App\Models\Client;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceAddon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Modules\Servers\Panelica\PanelicaModule;

beforeEach(function () {
    config()->set('panelica.service_plans_enabled', true);
});

afterEach(function () {
    config()->set('panelica.service_plans_enabled', false);
});

function pspServer(): Server
{
    return Server::factory()->create([
        'type' => 'panelica',
        'hostname' => 'panel.test',
        'ip_address' => '',
        'port' => 8443,
        'password' => 'pk_test',
        'access_hash' => 'sk_test',
    ]);
}

function pspProduct(array $config = []): Product
{
    return Product::factory()->create([
        'group_id' => ProductGroup::factory()->create()->id,
        'server_type' => 'panelica',
        'config_options' => json_encode(array_merge([
            'res_managed' => 1,
            'res_disk_mb' => 5120,
            'res_max_email' => 10,
            'res_max_db' => 5,
            'res_max_ftp' => 5,
        ], $config)),
    ]);
}

function pspService(Server $server, Product $product, string $status = 'active', array $moduleData = []): Service
{
    $client = Client::factory()->create();

    return Service::factory()->create([
        'client_id' => $client->id,
        'product_id' => $product->id,
        'server_id' => $server->id,
        'order_id' => Order::factory()->create(['client_id' => $client->id])->id,
        'domain' => 'shop.test',
        'status' => $status,
        'module_data' => $moduleData,
    ]);
}

function pspAddon(Service $service, string $parameter, string $value, ?string $unit = 'GB', string $status = 'active'): ServiceAddon
{
    return ServiceAddon::create([
        'service_id' => $service->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => $status,
        'fulfillment_config' => [
            'operation' => 'increment',
            'parameter' => $parameter,
            'value' => $value,
            'unit' => $unit,
            'auto_fulfill' => true,
        ],
    ]);
}

it('creates distinct individual plans for two services of the same product', function () {
    $server = pspServer();
    $product = pspProduct();
    $first = pspService($server, $product);
    $second = pspService($server, $product);
    $created = [];

    Http::fake(function (Request $request) use (&$created) {
        if ($request->method() === 'GET' && str_ends_with($request->url(), '/v1/plans')) {
            return Http::response(['data' => []], 200);
        }
        if ($request->method() === 'POST' && str_ends_with($request->url(), '/v1/plans')) {
            $created[] = $request->data()['name'];

            return Http::response(['data' => ['id' => 'plan-'.count($created)]], 201);
        }
        if (str_contains($request->url(), '/v1/plans/')) {
            return Http::response(['data' => []], 200);
        }

        return Http::response(['data' => []], 200);
    });

    $module = app(PanelicaModule::class);
    $firstPlan = $module->ensureServicePlan($first);
    $secondPlan = $module->ensureServicePlan($second);

    expect($firstPlan)->toBe('plan-1')
        ->and($secondPlan)->toBe('plan-2')
        ->and($created)->toContain('pnlcs-s'.$first->id)
        ->and($created)->toContain('pnlcs-s'.$second->id)
        ->and($created)->not->toContain('pnlcs-p'.$product->id)
        ->and(data_get($first->fresh()->module_data, 'panelica_service_plan_id'))->toBe('plan-1')
        ->and(data_get($second->fresh()->module_data, 'panelica_service_plan_id'))->toBe('plan-2');
});

it('includes active add-ons in the service plan and ignores cancelled ones', function () {
    $server = pspServer();
    $product = pspProduct();
    $service = pspService($server, $product);
    pspAddon($service, 'hosting.disk_quota', '10');
    pspAddon($service, 'hosting.email_count', '20', null);
    pspAddon($service, 'hosting.disk_quota', '99', 'GB', 'cancelled');
    $basic = null;

    Http::fake(function (Request $request) use (&$basic) {
        if ($request->method() === 'GET' && str_ends_with($request->url(), '/v1/plans')) {
            return Http::response(['data' => []], 200);
        }
        if ($request->method() === 'POST' && str_ends_with($request->url(), '/v1/plans')) {
            $basic = $request->data();

            return Http::response(['data' => ['id' => 'plan-1']], 201);
        }

        return Http::response(['data' => []], 200);
    });

    app(PanelicaModule::class)->ensureServicePlan($service);

    expect($basic['disk_quota_mb'])->toBe(5120 + 10 * 1024)
        ->and($basic['max_email_accounts'])->toBe(30);
});

it('refuses a lower target when current usage would exceed it', function () {
    $server = pspServer();
    $product = pspProduct();
    $service = pspService($server, $product, 'active', ['panelica_user_id' => 'acct-1']);
    $planPosted = false;

    Http::fake(function (Request $request) use (&$planPosted) {
        $url = $request->url();

        if (str_contains($url, '/v1/accounts/acct-1/disk-usage')) {
            return Http::response(['data' => ['used_mb' => 9000, 'quota_mb' => 9000]], 200);
        }
        if (str_contains($url, '/v1/accounts/acct-1/stats')) {
            return Http::response(['data' => ['domain_count' => 0, 'email_count' => 0, 'ftp_count' => 0, 'database_count' => 0]], 200);
        }
        if (str_contains($url, '/v1/accounts/acct-1/domains')) {
            return Http::response(['data' => []], 200);
        }
        if (str_contains($url, '/v1/accounts/acct-1/resource-usage')) {
            return Http::response(['data' => ['available' => true, 'cpu_usage_percent' => 0, 'memory_usage_mb' => 0, 'memory_limit_mb' => 1024]], 200);
        }
        if ($request->method() === 'GET' && str_ends_with($url, '/v1/plans')) {
            return Http::response(['data' => []], 200);
        }
        if ($request->method() === 'POST' && str_ends_with($url, '/v1/plans')) {
            $planPosted = true;

            return Http::response(['data' => ['id' => 'plan-1']], 201);
        }

        return Http::response(['data' => []], 200);
    });

    expect(app(PanelicaModule::class)->ensureServicePlan($service))->toBeNull()
        ->and($planPosted)->toBeFalse();
});

it('keeps add-ons when changing to a new managed package', function () {
    $server = pspServer();
    $oldProduct = pspProduct(['res_disk_mb' => 5120]);
    $newProduct = pspProduct(['res_disk_mb' => 10240]);
    $service = pspService($server, $oldProduct, 'active', ['panelica_user_id' => 'acct-1']);
    pspAddon($service, 'hosting.disk_quota', '5');
    $basic = null;
    $accountPlan = null;

    Http::fake(function (Request $request) use (&$basic, &$accountPlan) {
        $url = $request->url();

        if (str_contains($url, '/v1/accounts/acct-1/disk-usage')) {
            return Http::response(['data' => ['used_mb' => 100, 'quota_mb' => 5120]], 200);
        }
        if (str_contains($url, '/v1/accounts/acct-1/stats')) {
            return Http::response(['data' => ['domain_count' => 0, 'email_count' => 0, 'ftp_count' => 0, 'database_count' => 0]], 200);
        }
        if (str_contains($url, '/v1/accounts/acct-1/domains')) {
            return Http::response(['data' => []], 200);
        }
        if (str_contains($url, '/v1/accounts/acct-1/resource-usage')) {
            return Http::response(['data' => ['available' => true, 'cpu_usage_percent' => 0, 'memory_usage_mb' => 0, 'memory_limit_mb' => 1024]], 200);
        }
        if ($request->method() === 'GET' && str_ends_with($url, '/v1/plans')) {
            return Http::response(['data' => []], 200);
        }
        if ($request->method() === 'POST' && str_ends_with($url, '/v1/plans')) {
            $basic = $request->data();

            return Http::response(['data' => ['id' => 'plan-service']], 201);
        }
        if (str_contains($url, '/v1/plans/')) {
            return Http::response(['data' => []], 200);
        }
        if ($request->method() === 'PATCH' && str_ends_with($url, '/v1/accounts/acct-1')) {
            $accountPlan = $request->data()['plan_id'] ?? null;

            return Http::response(['data' => []], 200);
        }

        return Http::response(['data' => []], 200);
    });

    $result = app(PanelicaModule::class)->changePackage($service, [
        'id' => $newProduct->id,
        'config_options' => $newProduct->config_options,
    ]);

    expect($result['success'])->toBeTrue()
        ->and($basic['disk_quota_mb'])->toBe(10240 + 5 * 1024)
        ->and($accountPlan)->toBe('plan-service');
});

it('reports a dry-run without touching the panel', function () {
    $server = pspServer();
    $product = pspProduct();
    $service = pspService($server, $product);
    pspAddon($service, 'hosting.disk_quota', '5');
    Http::fake();

    Artisan::call('pnlcs:panelica-service-plans:migrate', ['--dry-run' => true]);
    $output = Artisan::output();

    expect($output)->toContain('pnlcs-s'.$service->id)
        ->and($output)->toContain('Dry-run only');
    Http::assertNothingSent();
});

it('provisions a new account on its own service plan when enabled', function () {
    $server = pspServer();
    $product = pspProduct();
    $service = pspService($server, $product, 'pending');
    $planName = null;
    $accountPlan = null;

    Http::fake(function (Request $request) use (&$planName, &$accountPlan) {
        $url = $request->url();

        if ($request->method() === 'GET' && str_ends_with($url, '/v1/plans')) {
            return Http::response(['data' => []], 200);
        }
        if ($request->method() === 'POST' && str_ends_with($url, '/v1/plans')) {
            $planName = $request->data()['name'];

            return Http::response(['data' => ['id' => 'plan-service']], 201);
        }
        if (str_contains($url, '/v1/plans/')) {
            return Http::response(['data' => []], 200);
        }
        if ($request->method() === 'POST' && str_ends_with($url, '/v1/accounts')) {
            $accountPlan = $request->data()['plan_id'] ?? null;

            return Http::response(['data' => ['id' => 'acct-1']], 201);
        }
        if ($request->method() === 'POST' && str_ends_with($url, '/v1/domains')) {
            return Http::response(['data' => ['id' => 'dom-1']], 201);
        }

        return Http::response(['data' => []], 200);
    });

    $result = app(PanelicaModule::class)->create($service);

    expect($result['success'])->toBeTrue()
        ->and($planName)->toBe('pnlcs-s'.$service->id)
        ->and($accountPlan)->toBe('plan-service')
        ->and(data_get($service->fresh()->module_data, 'panelica_service_plan_id'))->toBe('plan-service');
});

it('does not write a plan when an active add-on cannot be resolved', function () {
    $server = pspServer();
    $product = pspProduct();
    $service = pspService($server, $product);
    pspAddon($service, 'hosting.unknown_parameter', '5');
    Http::fake();

    expect(app(PanelicaModule::class)->ensureServicePlan($service))->toBeNull();
    Http::assertNothingSent();
});

it('refuses to change limits when usage data is missing', function () {
    $server = pspServer();
    $product = pspProduct();
    $service = pspService($server, $product, 'active', ['panelica_user_id' => 'acct-1']);
    $planPosted = false;

    Http::fake(function (Request $request) use (&$planPosted) {
        $url = $request->url();

        if (str_contains($url, '/v1/accounts/acct-1/disk-usage')) {
            return Http::response(['message' => 'down'], 500);
        }
        if (str_contains($url, '/v1/accounts/acct-1/stats')) {
            return Http::response(['data' => []], 200);
        }
        if ($request->method() === 'POST' && str_ends_with($url, '/v1/plans')) {
            $planPosted = true;
        }

        return Http::response(['data' => []], 200);
    });

    expect(app(PanelicaModule::class)->ensureServicePlan($service))->toBeNull()
        ->and($planPosted)->toBeFalse();
});

it('requires an explicit service for migration apply', function () {
    $this->artisan('pnlcs:panelica-service-plans:migrate', ['--apply' => true])
        ->assertFailed();
});
