<?php

return [
    /*
     * Per-service plans are opt-in until the migration has been reviewed.
     * When off, Panelica keeps using the shared product plan as before.
     */
    'service_plans_enabled' => env('PANELICA_SERVICE_PLANS_ENABLED', false),
];
