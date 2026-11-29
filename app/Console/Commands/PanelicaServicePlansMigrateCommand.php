<?php

namespace App\Console\Commands;

use App\Models\Service;
use Illuminate\Console\Command;
use Modules\Servers\Panelica\PanelicaModule;

class PanelicaServicePlansMigrateCommand extends Command
{
    protected $signature = 'pnlcs:panelica-service-plans:migrate {--dry-run : Report only; this is the default} {--apply : Create/assign per-service plans} {--service= : Limit to one service ID}';

    protected $description = 'Report or explicitly migrate Panelica services to per-service plans';

    public function handle(PanelicaModule $panelica): int
    {
        $query = Service::query()
            ->with('product', 'server', 'addons')
            ->whereHas('server', fn ($server) => $server->where('type', 'panelica'))
            ->where('status', 'active');

        if ($id = $this->option('service')) {
            $query->whereKey((int) $id);
        }

        $apply = (bool) $this->option('apply');

        if ($apply && ! $this->option('service')) {
            $this->error('--apply requires --service=<id>; a bulk migration is deliberately not available.');

            return self::FAILURE;
        }

        if ($apply && ! config('panelica.service_plans_enabled', false)) {
            $this->error('PANELICA_SERVICE_PLANS_ENABLED is off.');

            return self::FAILURE;
        }

        $services = $query->orderBy('id')->get();
        $rows = [];
        $errors = 0;

        foreach ($services as $service) {
            $target = $panelica->targetPlanSpec($service);

            if (! $target) {
                continue;
            }

            $current = data_get($service->module_data, 'panelica_service_plan_id') ?: '-';
            $targetName = 'pnlcs-s'.$service->id;
            $warnings = $target['warnings'] ?? [];
            $status = $warnings === [] ? 'ready' : 'warning';

            if ($apply) {
                $planId = $panelica->ensureServicePlan($service);

                if (! $planId) {
                    $status = 'failed: plan';
                    $errors++;
                } else {
                    $assigned = $panelica->assignServicePlan($service->fresh(), $planId);
                    if (! $assigned['success']) {
                        $status = 'failed: assign';
                        $errors++;
                    } else {
                        $status = 'migrated';
                        $current = $planId;
                    }
                }
            }

            $rows[] = [
                $service->id,
                $service->product?->name ?? '-',
                $current,
                $targetName,
                $service->addons->whereIn('status', ['active', 'suspended'])->count(),
                $target['basic']['disk_quota_mb'] ?? '-',
                $target['basic']['max_email_accounts'] ?? '-',
                $target['basic']['max_databases'] ?? '-',
                $target['basic']['max_ftp_accounts'] ?? '-',
                $status,
                implode('; ', $warnings),
            ];
        }

        if ($rows === []) {
            $this->info('No managed Panelica services need a per-service plan.');

            return self::SUCCESS;
        }

        $this->table(
            ['Service', 'Product', 'Current plan', 'Target plan', 'Active add-ons', 'Disk MB', 'Mailboxes', 'DB', 'FTP', 'Result', 'Warnings'],
            $rows
        );

        if ($apply) {
            $this->comment($errors === 0 ? 'Migration completed for all selected services.' : $errors.' service(s) failed; rerun --service=<id> to retry.');
        } else {
            $this->comment('Dry-run only: no Panelica plan or account was changed.');
        }

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }
}
