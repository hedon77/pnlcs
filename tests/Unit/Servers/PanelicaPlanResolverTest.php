<?php

use App\Models\Client;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceAddon;
use Modules\Servers\Panelica\PanelicaPlanResolver;

function panelicaResolverBase(): array
{
    return [
        'basic' => [
            'disk_quota_mb' => 5120,
            'monthly_bandwidth_mb' => 51200,
            'max_email_accounts' => 10,
            'max_databases' => 5,
            'max_ftp_accounts' => 5,
            'max_domains' => 1,
            'max_subdomains' => 10,
        ],
        'advanced' => [
            'max_containers' => 0,
            'memory_limit_mb' => 1024,
            'cpu_limit_percent' => 100,
        ],
    ];
}

function panelicaResolverService(): Service
{
    $client = Client::factory()->create();
    $product = Product::factory()->create(['server_type' => 'panelica']);

    return Service::factory()->create([
        'client_id' => $client->id,
        'product_id' => $product->id,
        'status' => 'active',
    ]);
}

function panelicaResolverAddon(Service $service, array $config, string $status = 'active'): ServiceAddon
{
    return ServiceAddon::create([
        'service_id' => $service->id,
        'client_id' => $service->client_id,
        'qty' => 1,
        'amount' => 10,
        'billing_cycle' => 'Monthly',
        'status' => $status,
        'fulfillment_config' => array_merge([
            'operation' => 'increment',
            'unit' => 'GB',
        ], $config),
    ]);
}

it('builds a target by adding active add-ons to the base plan', function () {
    $service = panelicaResolverService();

    panelicaResolverAddon($service, ['parameter' => 'hosting.disk_quota', 'value' => '5', 'unit' => 'GB']);
    panelicaResolverAddon($service, ['parameter' => 'hosting.disk_quota', 'value' => '10', 'unit' => 'GB']);
    panelicaResolverAddon($service, ['parameter' => 'hosting.email_count', 'value' => '20', 'unit' => null]);
    panelicaResolverAddon($service, ['parameter' => 'hosting.disk_quota', 'value' => '100', 'unit' => 'GB'], 'cancelled');

    $target = app(PanelicaPlanResolver::class)->resolve($service, panelicaResolverBase());

    expect($target['basic']['disk_quota_mb'])->toBe(5120 + 5 * 1024 + 10 * 1024)
        ->and($target['basic']['max_email_accounts'])->toBe(30)
        ->and($target['warnings'])->toBe([]);
});

it('skips add-ons without a usable technical operation', function () {
    $service = panelicaResolverService();

    panelicaResolverAddon($service, ['parameter' => 'hosting.unknown', 'value' => '5']);
    panelicaResolverAddon($service, ['parameter' => 'hosting.disk_quota', 'value' => '5', 'operation' => 'set']);
    panelicaResolverAddon($service, ['parameter' => 'hosting.disk_quota', 'value' => '5', 'unit' => 'BAD']);
    $noConfig = panelicaResolverAddon($service, ['parameter' => 'hosting.disk_quota', 'value' => '5']);
    $noConfig->update(['fulfillment_config' => null]);

    $target = app(PanelicaPlanResolver::class)->resolve($service, panelicaResolverBase());

    expect($target['warnings'])->not->toBeEmpty()
        ->and($target['basic']['disk_quota_mb'])->toBe(5120);
});

it('does not turn an unlimited base field into a finite one', function () {
    $service = panelicaResolverService();
    panelicaResolverAddon($service, ['parameter' => 'hosting.disk_quota', 'value' => '5', 'unit' => 'GB']);

    $base = panelicaResolverBase();
    $base['basic']['disk_quota_mb'] = -1;

    $target = app(PanelicaPlanResolver::class)->resolve($service, $base);

    expect($target['basic']['disk_quota_mb'])->toBe(-1)
        ->and($target['applied'][0]['skipped'])->toBe('unlimited');
});

it('keeps a cancelled add-on in the target until its technical removal completes', function () {
    $service = panelicaResolverService();
    $addon = panelicaResolverAddon($service, ['parameter' => 'hosting.disk_quota', 'value' => '5', 'unit' => 'GB']);
    $addon->update(['status' => 'cancelled', 'fulfillment_status' => 'completed']);

    $target = app(PanelicaPlanResolver::class)->resolve($service, panelicaResolverBase());

    expect($target['basic']['disk_quota_mb'])->toBe(5120 + 5 * 1024);

    $addon->update(['fulfillment_status' => 'cancelled']);

    expect(app(PanelicaPlanResolver::class)->resolve($service, panelicaResolverBase())['basic']['disk_quota_mb'])
        ->toBe(5120);
});

it('rejects an overflowed target', function () {
    $service = panelicaResolverService();
    panelicaResolverAddon($service, ['parameter' => 'hosting.disk_quota', 'value' => '2000000000', 'unit' => 'MB']);

    $base = panelicaResolverBase();
    $base['basic']['disk_quota_mb'] = 2_000_000_000;

    $target = app(PanelicaPlanResolver::class)->resolve($service, $base);

    expect($target['warnings'])->not->toBeEmpty()
        ->and($target['basic']['disk_quota_mb'])->toBe(2_000_000_000);
});
