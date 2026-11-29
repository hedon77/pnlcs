<?php

namespace Modules\Servers\Panelica;

use App\Models\Service;
use App\Models\ServiceAddon;

/**
 * Pure target-plan resolver. It never reads the current Panelica plan: the
 * target is always base product limits plus active add-on deltas.
 */
class PanelicaPlanResolver
{
    private const PARAMETERS = [
        'hosting.disk_quota' => ['field' => 'disk_quota_mb', 'section' => 'basic', 'unit' => 'MB'],
        'hosting.bandwidth' => ['field' => 'monthly_bandwidth_mb', 'section' => 'basic', 'unit' => 'MB'],
        'hosting.email_count' => ['field' => 'max_email_accounts', 'section' => 'basic', 'unit' => null],
        'hosting.database_count' => ['field' => 'max_databases', 'section' => 'basic', 'unit' => null],
        'hosting.ftp_count' => ['field' => 'max_ftp_accounts', 'section' => 'basic', 'unit' => null],
        'hosting.domain_count' => ['field' => 'max_domains', 'section' => 'basic', 'unit' => null],
        'hosting.subdomain_count' => ['field' => 'max_subdomains', 'section' => 'basic', 'unit' => null],
        'hosting.container_count' => ['field' => 'max_containers', 'section' => 'advanced', 'unit' => null],
        'hosting.memory' => ['field' => 'memory_limit_mb', 'section' => 'advanced', 'unit' => 'MB'],
        'hosting.cpu' => ['field' => 'cpu_limit_percent', 'section' => 'advanced', 'unit' => 'PERCENT'],
    ];

    /**
     * @param  array{basic: array<string, mixed>, advanced: array<string, mixed>}  $base
     * @return array{basic: array<string, mixed>, advanced: array<string, mixed>, applied: array<int, array<string, mixed>>, warnings: array<int, string>}
     */
    public function resolve(Service $service, array $base): array
    {
        $target = [
            'basic' => $base['basic'] ?? [],
            'advanced' => $base['advanced'] ?? [],
            'applied' => [],
            'warnings' => [],
        ];

        $addons = ServiceAddon::query()
            ->where('service_id', $service->id)
            ->where(function ($query): void {
                $query->whereIn('status', ['active', 'suspended'])
                    ->orWhere(fn ($cancelled) => $cancelled
                        ->where('status', 'cancelled')
                        ->where('fulfillment_status', 'completed'));
            })
            ->orderBy('id')
            ->get();

        foreach ($addons as $addon) {
            $config = $addon->fulfillment_config;

            if (! is_array($config)) {
                continue;
            }

            $parameter = (string) ($config['parameter'] ?? '');
            $operation = (string) ($config['operation'] ?? '');

            if (! isset(self::PARAMETERS[$parameter])) {
                $target['warnings'][] = 'addon '.$addon->id.': unsupported parameter '.$parameter;

                continue;
            }

            if ($operation !== 'increment') {
                $target['warnings'][] = 'addon '.$addon->id.': unsupported operation '.$operation;

                continue;
            }

            $value = $this->nativeValue($config['value'] ?? null, $config['unit'] ?? null, self::PARAMETERS[$parameter]['unit']);

            if ($value === null || $value < 0) {
                $target['warnings'][] = 'addon '.$addon->id.': invalid value/unit';

                continue;
            }

            $definition = self::PARAMETERS[$parameter];
            $section = $definition['section'];
            $field = $definition['field'];
            $current = $target[$section][$field] ?? 0;

            if (! is_numeric($current)) {
                $target['warnings'][] = 'addon '.$addon->id.': non-numeric base field '.$field;

                continue;
            }

            // -1 means unlimited in Panelica; an additive quota must not make
            // an unlimited base finite.
            if ((int) $current === -1) {
                $target['applied'][] = ['addon_id' => $addon->id, 'parameter' => $parameter, 'skipped' => 'unlimited'];

                continue;
            }

            if ((int) $current > 2_000_000_000 - (int) $value) {
                $target['warnings'][] = 'addon '.$addon->id.': target overflow';

                continue;
            }

            $target[$section][$field] = (int) $current + (int) $value;
            $target['applied'][] = [
                'addon_id' => $addon->id,
                'parameter' => $parameter,
                'value' => (int) $value,
            ];
        }

        return $target;
    }

    private function nativeValue(mixed $value, mixed $unit, ?string $expected): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $value = (float) $value;

        if (! is_finite($value) || $value > 2_000_000_000) {
            return null;
        }

        $unit = strtoupper(trim((string) ($unit ?? '')));

        if (! $expected) {
            return (int) round($value);
        }

        if ($expected === 'MB') {
            return match ($unit) {
                '', 'MB' => (int) round($value),
                'GB' => (int) round($value * 1024),
                default => null,
            };
        }

        if ($expected === 'PERCENT') {
            return in_array($unit, ['', '%', 'PERCENT'], true) ? (int) round($value) : null;
        }

        return null;
    }
}
