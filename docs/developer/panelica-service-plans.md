# Panelica per-service plans

Stage 3B prepares Panelica for future add-on fulfilment without changing the
current shared product plans by default.

## Activation

`config/panelica.php`:

```php
'service_plans_enabled' => env('PANELICA_SERVICE_PLANS_ENABLED', false),
```

The default is **off**. While off, managed products continue to use the shared
`pnlcs-p{product_id}` plan exactly as before.

When enabled, managed services use:

```text
pnlcs-s{service_id}
```

The shared product plan is never modified by the per-service path. The plan
id is stored in `module_data.panelica_service_plan_id`.

Non-managed products still use their existing panel plan: there is no verified
API operation to clone an arbitrary external plan, so they are not migrated by
this stage.

## Target resolver

`Modules\Servers\Panelica\PanelicaPlanResolver` computes:

```text
target_plan = product base plan + active add-ons
```

It reads `ServiceAddon` rows with status `active` or `suspended`, uses the
stored `fulfillment_config` snapshot and supports additive (`increment`)
operations for:

- `hosting.disk_quota` — MB
- `hosting.bandwidth` — MB
- `hosting.email_count`
- `hosting.database_count`
- `hosting.ftp_count`
- `hosting.domain_count`
- `hosting.subdomain_count`
- `hosting.container_count`
- `hosting.memory` — MB
- `hosting.cpu` — percent

Cancelled add-ons whose apply is still technically present remain in the target
until their removal completes. Other cancelled/terminated/pending/draft add-ons
are ignored. Add-ons without a technical snapshot are ignored. An unsupported
active add-on produces an error and blocks the plan write rather than silently
being left out.

## Safety

`ensureServicePlan()`:

- locks `panelica:service-plan:{service_id}`,
- recalculates the target from PNLCS data, never from the current remote plan,
- compares the target with live usage for existing accounts,
- refuses to lower a limit below current usage,
- refuses to proceed when required usage data cannot be verified,
- refuses to proceed when an active add-on cannot be resolved,
- creates or patches only the service plan,
- stores the plan id in `module_data.panelica_service_plan_id`.

`changePackage()` preserves active add-ons because the target is recalculated
from the new product base plus the service's active add-ons.

## Migration

```bash
php artisan pnlcs:panelica-service-plans:migrate --dry-run
php artisan pnlcs:panelica-service-plans:migrate --dry-run --service=123
php artisan pnlcs:panelica-service-plans:migrate --apply --service=123
```

The default is dry-run: it reports the current plan, target plan and active
add-on count without calling the Panelica API or changing an account. `--apply`
is explicit, per-run and idempotent; it creates/updates the service plan and
assigns the account. A failed service can be retried with `--service=<id>`.

## Not included

- `ServiceAddonModuleInterface` on Panelica,
- mailbox quota changes,
- FTP quota changes,
- database storage quotas,
- creating or deleting customer resources,
- aliases,
- automatic production migration.
