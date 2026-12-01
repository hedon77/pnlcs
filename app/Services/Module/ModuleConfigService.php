<?php

declare(strict_types=1);

namespace App\Services\Module;

use App\Models\Server;
use App\Support\Module\ModuleConfigSchema;
use App\Support\Module\ModuleCredentialStore;

/**
 * Connects a module's declarative configuration to the server form.
 *
 * Modules without a platform schema return no fields and no descriptor, so the
 * controller keeps the legacy path untouched.
 */
final class ModuleConfigService
{
    public function __construct(
        private readonly ModuleRegistry $registry,
        private readonly ModuleCredentialStore $store,
        private readonly ModuleConfigSchema $schema,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function serverFields(string $type): array
    {
        return $this->registry->serverConfigFields($type);
    }

    /**
     * @return array<string, mixed>
     */
    public function serverDescriptor(string $type): array
    {
        return $this->registry->serverCredentialDescriptor($type);
    }

    /**
     * Validate the server form for a module that declares a schema.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string> field => error
     */
    public function validateServer(string $type, array $input, ?Server $existing, bool $active): array
    {
        $errors = [];
        $fields = $this->serverFields($type);

        if ($fields !== []) {
            $existingSettings = is_array($existing?->settings) ? $existing->settings : [];
            $error = $this->schema->validate($fields, $input, 'settings', $existingSettings);
            if ($error !== null) {
                $errors['settings'] = $error;
            }
        }

        $descriptor = $this->serverDescriptor($type);
        if ($descriptor === [] || ! $active) {
            return $errors;
        }

        foreach ($descriptor['fields'] ?? [] as $field) {
            if (! ($field['required'] ?? false)) {
                continue;
            }
            if ($this->credentialPresent($field, $type, $input, $existing)) {
                continue;
            }

            $errors['credentials.'.$field['key']] = __('admin.servers.credentials_required', [
                'field' => $field['label'] !== '' ? $field['label'] : $field['key'],
            ]);
        }

        return $errors;
    }

    /**
     * Extract storable settings for a module that declares a schema.
     *
     * @param  array<string, mixed>  $input  The settings bag from the form.
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    public function extractServerSettings(string $type, array $input, array $existing): array
    {
        $fields = $this->serverFields($type);
        if ($fields === []) {
            return $existing;
        }

        return array_replace($existing, $this->schema->extract($fields, $input, $existing));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function saveStoreCredentials(Server $server, string $type, array $input): void
    {
        $descriptor = $this->serverDescriptor($type);
        if ($descriptor === []) {
            return;
        }

        $posted = is_array($input['credentials'] ?? null) ? $input['credentials'] : [];

        foreach ($descriptor['fields'] ?? [] as $field) {
            if (! ($field['store'] ?? false)) {
                continue;
            }

            $this->store->put(
                'server',
                (int) $server->getKey(),
                strtolower(trim($type)),
                (string) $field['key'],
                $posted[$field['key']] ?? null,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function credentialPresent(array $field, string $type, array $input, ?Server $existing): bool
    {
        $column = $field['column'] ?? null;
        if ($column !== null) {
            $posted = $input[$column] ?? null;
            if ($posted !== null && trim((string) $posted) !== '') {
                return true;
            }

            $stored = $existing?->getAttribute($column);

            return $stored !== null && trim((string) $stored) !== '';
        }

        $posted = is_array($input['credentials'] ?? null) ? ($input['credentials'][$field['key']] ?? null) : null;
        if ($posted !== null && trim((string) $posted) !== '') {
            return true;
        }

        return $existing !== null && $this->store->has(
            'server',
            (int) $existing->getKey(),
            strtolower(trim($type)),
            (string) $field['key'],
        );
    }
}
